#!/usr/bin/env python3
# Hub and dot 2026
# Imad Jared Cabrera Trejo
# Melissa Moreno Franca
#
# Servicio de la laptop servidor. Escucha el payload de las placas en MQTT (reto2026/<equipo>/data,
# llegue por WiFi o por el puente USB) y:
#
#   1. GUARDA las lecturas en MySQL con los mismos PHP que usan las placas por WiFi, al mismo
#      ritmo que el firmware: SpO2/pulso cada 15 s, temperatura estable cada 30 s, cada caida.
#      Hace falta cuando las placas no llegan a Apache (red del Tec + puente USB). Si las placas
#      SI suben por WiFi, correlo con --sin-bd para no guardar cada lectura dos veces.
#      El pico de aceleracion de cada minuto (LecturaMov) lo guarda siempre: el firmware no lo sube.
#
#   2. AVISA al celular (Telegram, WhatsApp o correo) a los cuidadores del adulto que trae la
#      placa (Cuida + Cuidador con recibeNotif + TelefonosCuidador, via contactos.php):
#        - caida: de inmediato.
#        - signos vitales URGENTES (limites de database/php/umbrales.php: SpO2 < 90, pulso < 50
#          o > 120, temperatura estable < 35 o > 38): solo si siguen asi 15 s seguidos, para no
#          avisar por un dedo que se movio. Se mide en tiempo, no en payloads.
#      Cada tipo de alerta se repite como maximo cada 10 min por placa. Las de signos vitales
#      tambien se guardan en la tabla Alerta (registrarAlerta.php).
#
# Uso (con Mosquitto y XAMPP corriendo):
#   python tools/servicio_alertas.py                    # canales segun tools/alertas_config.json
#   python tools/servicio_alertas.py --canal consola    # sin mandar nada: imprime los mensajes
#   python tools/servicio_alertas.py --probar 5512345678 # manda un aviso de prueba y sale
#   python tools/servicio_alertas.py --telegram-ids     # quien le ha escrito al bot (chat_id)
# Solo usa la biblioteca estandar de Python.

import argparse, base64, collections, json, os, queue, re, smtplib, socket, ssl, struct, sys, threading, time
import urllib.error, urllib.parse, urllib.request
from datetime import datetime
from email.message import EmailMessage

AQUI = os.path.dirname(os.path.abspath(__file__))

# Limites URGENTES = database/php/umbrales.php (los mismos de las consultas "fuera de rango").
# Se pueden cambiar en alertas_config.json -> "umbrales"
UMBRALES = {'spo2Min': 90, 'bpmMin': 50, 'bpmMax': 120, 'tempMin': 35.0, 'tempMax': 38.0}

# Lo que se guarda en Alerta.tipo y como se le explica al cuidador
RAZONES = {
    'fall':      ('caida',      'posible CAÍDA',              None),
    'spo2_low':  ('spo2_baja',  'oxigenación (SpO2) baja',    ('spo2', '%', 'urgente si < {spo2Min} %')),
    'hr_low':    ('pulso_bajo', 'pulso bajo',                 ('hr', 'lpm', 'urgente si < {bpmMin} lpm')),
    'hr_high':   ('pulso_alto', 'pulso alto',                 ('hr', 'lpm', 'urgente si > {bpmMax} lpm')),
    'temp_low':  ('temp_baja',  'temperatura baja',           ('temp_c', '°C', 'urgente si < {tempMin} °C axilar')),
    'temp_high': ('temp_alta',  'temperatura alta',           ('temp_c', '°C', 'urgente si > {tempMax} °C axilar')),
}


def urgentes(p, u):
    """Razones urgentes de un payload, calculadas con los valores (no con alarm_reasons del firmware,
    que avisa desde que sale del rango normal)."""
    r = set()
    if p.get('fall') and (p.get('peak_g') or 0) >= u.get('caidaMinG', CAIDA_MIN_G):
        r.add('fall')
    spo2, hr, temp = p.get('spo2'), p.get('hr'), p.get('temp_c')
    if p.get('finger') and spo2 is not None and spo2 < u['spo2Min']:
        r.add('spo2_low')
    if p.get('finger') and hr is not None:
        if hr < u['bpmMin']:
            r.add('hr_low')
        elif hr > u['bpmMax']:
            r.add('hr_high')
    if p.get('temp_stable') and temp is not None:
        if temp < u['tempMin'] and not p.get('_temp_rapida'):
            r.add('temp_low')   # baja solo con la estabilizacion completa: la axila aun se esta calentando
        elif temp > u['tempMax']:
            r.add('temp_high')
    return r


OXI_CADA_S = 15    # = UPLOAD_PERIOD del hub
TEMP_CADA_S = 30   # = una de cada 3 lecturas del dot (cada 10 s)
MOV_CADA_S = 60    # una fila de LecturaMov por minuto con el pico de ese minuto
MOV_PIEL_C = 30    # el pico solo se guarda con el dot en el cuerpo (o si fue un golpe)

# Estabilizacion rapida de la temperatura. El firmware pide 5 min parejos (AxillaryTemp); el
# servicio la da por estable antes si los ultimos TEMP_RAPIDA_S segundos variaron menos de 0.3 C
# y esta en rango corporal. "temp_estable_s" en alertas_config.json (0 = solo la del firmware)
TEMP_RAPIDA_S = 30
TEMP_RAPIDA_VAR = 0.3
TEMP_RAPIDA_RANGO = (33.5, 42.0)   # la axila tarda en pasar de 35: la de 33.5 ya es piel tapada
# Se lo quito (o abrio el brazo): la temperatura cae rapido. Si bajo TEMP_CAIDA_C o mas respecto
# al maximo del ultimo TEMP_CAIDA_S, la lectura ya no se toma (ni se guarda ni alerta) hasta que
# vuelva a estar pareja
TEMP_CAIDA_C = 0.4
TEMP_CAIDA_S = 60

# El firmware cuenta como caida un golpe > 2.5 g con cambio de postura; un giro rapido del brazo
# ya pasa de 4 g. Solo se avisa (y se guarda la Alerta) desde este pico. "caida_min_g" en la config
CAIDA_MIN_G = 6.0


def log(*a):
    print(datetime.now().strftime('%H:%M:%S'), *a, flush=True)


# ---------------------------------------------------------------- MQTT (suscriptor minimo)

class Suscriptor:
    """Cliente MQTT 3.1.1 minimo para leer: CONNECT, SUBSCRIBE (QoS 0) y PINGREQ. Se reconecta solo."""

    def __init__(self, host, port, topicos, al_recibir):
        self.host, self.port, self.topicos, self.al_recibir = host, port, topicos, al_recibir

    @staticmethod
    def _str(s):
        b = s.encode()
        return struct.pack('!H', len(b)) + b

    @staticmethod
    def _len(n):
        out = b''
        while True:
            d, n = n % 128, n // 128
            out += bytes([d | (0x80 if n else 0)])
            if not n:
                return out

    def _leer(self, s, n, inicio=False):
        b = b''
        while len(b) < n:
            try:
                c = s.recv(n - len(b))
            except socket.timeout:
                if inicio and not b:
                    raise   # no habia nada a medias: el que llama aprovecha para el ping
                continue    # a la mitad de un paquete: seguir esperando el resto

            if not c:
                raise ConnectionError('el broker cerro la conexion')
            b += c
        return b

    def _paquete(self, s):
        tipo = self._leer(s, 1, inicio=True)[0]
        mult, largo = 1, 0
        while True:
            d = self._leer(s, 1)[0]
            largo += (d & 127) * mult
            if not d & 128:
                break
            mult *= 128
        return tipo, self._leer(s, largo) if largo else b''

    def _sesion(self):
        s = socket.create_connection((self.host, self.port), timeout=10)
        cid = 'servicio-alertas-%d' % (int(time.time()) % 100000)
        body = self._str('MQTT') + bytes([4, 0x02]) + struct.pack('!H', 60) + self._str(cid)
        s.sendall(bytes([0x10]) + self._len(len(body)) + body)
        tipo, cuerpo = self._paquete(s)
        if tipo != 0x20 or len(cuerpo) < 2 or cuerpo[1] != 0:
            raise ConnectionError('el broker rechazo la conexion')
        body = struct.pack('!H', 1) + b''.join(self._str(t) + b'\x00' for t in self.topicos)
        s.sendall(bytes([0x82]) + self._len(len(body)) + body)
        log(f'[mqtt] conectado a {self.host}:{self.port}, escuchando {", ".join(self.topicos)}')
        s.settimeout(5)
        ult_ping = time.time()
        while True:
            # PINGREQ cada 30 s aunque lleguen mensajes: el keepalive (60 s) cuenta lo que
            # MANDA el cliente, y si no manda nada el broker lo desconecta a los 90 s
            if time.time() - ult_ping >= 30:
                s.sendall(b'\xc0\x00')
                ult_ping = time.time()
            try:
                tipo, cuerpo = self._paquete(s)
            except socket.timeout:
                continue
            if tipo >> 4 == 3:          # PUBLISH (QoS 0: sin packet id)
                n = struct.unpack('!H', cuerpo[:2])[0]
                qos = (tipo >> 1) & 3
                topico = cuerpo[2:2 + n].decode('utf-8', 'replace')
                datos = cuerpo[2 + n + (2 if qos else 0):]
                try:
                    self.al_recibir(topico, datos)
                except Exception as e:  # un payload raro no debe tumbar el servicio
                    log(f'[error] procesando {topico}: {e!r}')

    def correr(self):
        while True:
            try:
                self._sesion()
            except (OSError, ConnectionError) as e:
                log(f'[mqtt] sin broker ({e}), reintentando en 3 s')
                time.sleep(3)


# ---------------------------------------------------------------- PHP / MySQL

class Php:
    def __init__(self, base):
        self.base = base.rstrip('/')

    def get(self, script, **params):
        url = f'{self.base}/{script}?{urllib.parse.urlencode(params)}'
        try:
            with urllib.request.urlopen(url, timeout=10) as r:
                return r.status, r.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode('utf-8', 'replace')
        except (urllib.error.URLError, OSError) as e:
            return 0, str(e)


class Contactos:
    """Cache de contactos.php por placa (60 s), para no consultar MySQL en cada alerta."""

    def __init__(self, php):
        self.php, self.cache = php, {}

    def de(self, serie):
        t, dato = self.cache.get(serie, (0, None))
        if time.time() - t > 60:
            codigo, texto = self.php.get('contactos.php', serie=serie)
            if codigo != 200:
                log(f'[bd] contactos.php HTTP {codigo}: {texto[:200]}')
                return dato or {'adulto': None, 'contactos': []}
            dato = json.loads(texto)
            self.cache[serie] = (time.time(), dato)
        return dato


# ---------------------------------------------------------------- Avisos al celular

def telefono_internacional(tel, lada_pais):
    """'8112345678' -> '+528112345678'. Uno que ya trae '+' se deja igual."""
    t = tel.strip()
    digitos = re.sub(r'\D', '', t)
    if t.startswith('+'):
        return '+' + digitos
    if len(digitos) == 10:
        return f'+{lada_pais}{digitos}'
    return '+' + digitos


def _get_json(url, timeout=30):
    with urllib.request.urlopen(url, timeout=timeout) as r:
        return json.loads(r.read().decode('utf-8', 'replace'))


class Telegram:
    """Bot de Telegram (gratis, casi instantaneo). Un bot no puede escribirle a un NUMERO: le escribe
    a un chat. Para ligarlos, el familiar abre el bot, manda /start y toca "Compartir mi numero";
    el servicio guarda numero -> chat_id en tools/telegram_chats.json y desde ahi le llegan los
    avisos de cualquier adulto que cuide (los telefonos salen de la BD, como siempre)."""

    def __init__(self, cfg, escuchar):
        c = cfg.get('telegram', {})
        self.token = c.get('token', '')
        self.lada = cfg.get('lada_pais', '52')
        self.ruta = os.path.join(AQUI, 'telegram_chats.json')
        self.chats = {telefono_internacional(k, self.lada): v for k, v in c.get('chats', {}).items()}
        if os.path.exists(self.ruta):
            with open(self.ruta, encoding='utf-8') as f:
                self.chats.update(json.load(f))
        if not self.token or 'PEGA' in self.token:
            log('[telegram] falta "telegram.token" en alertas_config.json (ver README)')
            self.token = ''
        elif escuchar:
            threading.Thread(target=self._escuchar, daemon=True).start()

    def _api(self, metodo, **datos):
        url = f'https://api.telegram.org/bot{self.token}/{metodo}'
        req = urllib.request.Request(url, data=json.dumps(datos).encode(), method='POST',
                                     headers={'Content-Type': 'application/json'})
        try:
            with urllib.request.urlopen(req, timeout=40) as r:
                return json.loads(r.read().decode('utf-8', 'replace'))
        except urllib.error.HTTPError as e:
            return json.loads(e.read().decode('utf-8', 'replace') or '{}')

    def mandar(self, tel, texto):
        if not self.token:
            return True
        chat = self.chats.get(tel)
        if chat is None:
            log(f'[telegram→{tel}] ese numero no se ha ligado al bot (debe mandarle /start y compartir su numero)')
            return True  # no tiene caso reintentar
        r = self._api('sendMessage', chat_id=chat, text=texto)
        ok = bool(r.get('ok'))
        log(f'[telegram→{tel}] {"enviado" if ok else "falló: " + str(r.get("description"))}')
        return ok

    def _escuchar(self):
        """Long polling: responde /start y guarda el numero que comparta cada quien."""
        offset = None
        while True:
            try:
                datos = {'timeout': 30, 'allowed_updates': ['message']}
                if offset is not None:
                    datos['offset'] = offset
                r = self._api('getUpdates', **datos)
                for u in r.get('result', []):
                    offset = u['update_id'] + 1
                    m = u.get('message') or {}
                    chat = (m.get('chat') or {}).get('id')
                    if chat is None:
                        continue
                    contacto = m.get('contact')
                    if contacto and contacto.get('user_id') == (m.get('from') or {}).get('id'):
                        digitos = re.sub(r'\D', '', contacto['phone_number'])
                        if digitos.startswith('521') and len(digitos) == 13:
                            digitos = '52' + digitos[3:]   # celulares de Mexico con el "1" viejo
                        tel = '+' + digitos
                        self.chats[tel] = chat
                        with open(self.ruta, 'w', encoding='utf-8') as f:
                            json.dump(self.chats, f, indent=2)
                        log(f'[telegram] {tel} quedó ligado al chat {chat}')
                        self._api('sendMessage', chat_id=chat, reply_markup={'remove_keyboard': True},
                                  text=f'✅ Listo. Si {tel} está registrado como cuidador en hub-dot, '
                                       'aquí te llegarán las alertas de caídas y signos vitales.')
                    elif m.get('text', '').startswith('/start'):
                        self._api('sendMessage', chat_id=chat,
                                  text='Hola, soy el bot de alertas de hub-dot. Toca el botón para '
                                       'compartir tu número y recibir aquí los avisos.',
                                  reply_markup={'keyboard': [[{'text': '📱 Compartir mi número', 'request_contact': True}]],
                                                'resize_keyboard': True, 'one_time_keyboard': True})
                if not r.get('ok', True):
                    log(f'[telegram] getUpdates: {r.get("description")}')
                    time.sleep(10)
            except (urllib.error.URLError, OSError, ValueError) as e:
                log(f'[telegram] sin conexión ({e}), reintentando en 10 s')
                time.sleep(10)


class Avisos:
    """Manda los avisos por los canales configurados ("canales" en alertas_config.json: telegram,
    callmebot, twilio, correo o consola), cada uno en su propio hilo: una API lenta no retrasa la
    lectura de MQTT ni a los otros canales."""

    def __init__(self, cfg, canales, escuchar=True):
        self.cfg, self.canales = cfg, canales
        self.telegram = Telegram(cfg, escuchar) if 'telegram' in canales else None
        self.colas = {}
        for c in canales:
            self.colas[c] = queue.Queue()
            threading.Thread(target=self._trabajar, args=(c,), daemon=True).start()

    def enviar(self, telefono, texto, asunto='hub-dot'):
        for c in self.canales:
            if c == 'correo':
                continue   # el correo va a direcciones, no a telefonos: ver enviar_correo
            self.colas[c].put((telefono, texto, asunto))

    def enviar_correo(self, texto, asunto):
        if 'correo' in self.canales:
            self.colas['correo'].put((None, texto, asunto))

    def enviar_ya(self, telefono, texto):
        return all(self._mandar(c, telefono, texto, 'hub-dot: prueba de alertas') for c in self.canales)

    def _trabajar(self, canal):
        cola = self.colas[canal]
        while True:
            tel, texto, asunto = cola.get()
            for intento in range(3):
                if self._mandar(canal, tel, texto, asunto):
                    break
                time.sleep(5 * (intento + 1))
            else:
                log(f'[{canal}] NO se pudo avisar a {tel or "los correos"}')

    def _mandar(self, canal, tel, texto, asunto):
        try:
            if canal == 'consola':
                log(f'[aviso→{tel or "correo"}] (modo consola, no se envia)\n    ' + texto.replace('\n', '\n    '))
                return True
            if canal == 'telegram':
                return self.telegram.mandar(tel, texto)
            if canal == 'callmebot':
                return self._callmebot(tel, texto)
            if canal == 'twilio':
                return self._twilio(tel, texto)
            if canal == 'correo':
                return self._correo(texto, asunto)
        except (urllib.error.URLError, OSError, smtplib.SMTPException) as e:
            log(f'[{canal}→{tel or "correo"}] error: {e}')
            return False
        log(f'[aviso] canal desconocido: {canal}')
        return True

    def _callmebot(self, tel, texto):
        # WhatsApp por CallMeBot: gratis, pero cada celular saca su propia apikey (ver README),
        # tiene limite de mensajes y a veces tarda minutos. Sirve de canal extra, no de principal.
        claves = self.cfg.get('callmebot', {}).get('apikeys', {})
        clave = claves.get(tel) or claves.get(tel.lstrip('+'))
        if not clave:
            log(f'[whatsapp→{tel}] sin apikey de CallMeBot para este numero en alertas_config.json')
            return True  # no tiene caso reintentar
        url = 'https://api.callmebot.com/whatsapp.php?' + urllib.parse.urlencode(
            {'phone': tel, 'text': texto, 'apikey': clave})
        with urllib.request.urlopen(url, timeout=30) as r:
            cuerpo = r.read().decode('utf-8', 'replace')
        ok = r.status == 200 and not any(w in cuerpo.lower() for w in ('error', 'invalid'))
        log(f'[whatsapp→{tel}] {"enviado" if ok else "falló: " + re.sub("<[^>]+>", " ", cuerpo)[:200]}')
        return ok

    def _twilio(self, tel, texto):
        # Twilio WhatsApp (sandbox o numero aprobado). En el sandbox cada celular debe mandar
        # antes "join <palabra>" al numero del sandbox, y la union caduca a los 3 dias.
        c = self.cfg.get('twilio', {})
        url = f'https://api.twilio.com/2010-04-01/Accounts/{c["account_sid"]}/Messages.json'
        datos = urllib.parse.urlencode({'From': 'whatsapp:' + c['desde'], 'To': 'whatsapp:' + tel,
                                        'Body': texto}).encode()
        req = urllib.request.Request(url, data=datos, method='POST')
        auth = base64.b64encode(f'{c["account_sid"]}:{c["auth_token"]}'.encode()).decode()
        req.add_header('Authorization', 'Basic ' + auth)
        try:
            with urllib.request.urlopen(req, timeout=30) as r:
                log(f'[whatsapp→{tel}] enviado (Twilio {r.status})')
                return True
        except urllib.error.HTTPError as e:
            log(f'[whatsapp→{tel}] Twilio HTTP {e.code}: {e.read().decode("utf-8", "replace")[:200]}')
            return e.code < 500  # 4xx = numero/credenciales mal: no reintentar

    def _correo(self, texto, asunto):
        # SMTP (por ejemplo Gmail con una "contraseña de aplicación"). Va a las direcciones de
        # "correo.para" (personal medico), no a los telefonos de la BD
        c = self.cfg.get('correo', {})
        if not c.get('usuario') or not c.get('para'):
            log('[correo] falta "correo" (usuario, contrasena, para) en alertas_config.json')
            return True
        msg = EmailMessage()
        msg['Subject'], msg['From'], msg['To'] = asunto, c['usuario'], ', '.join(c['para'])
        msg.set_content(texto)
        with smtplib.SMTP(c.get('servidor', 'smtp.gmail.com'), int(c.get('puerto', 587)), timeout=30) as smtp:
            smtp.starttls(context=ssl.create_default_context())
            smtp.login(c['usuario'], c['contrasena'])
            smtp.send_message(msg)
        log(f'[correo→{", ".join(c["para"])}] enviado')
        return True


# ---------------------------------------------------------------- Logica

class Placa:
    """Lo que se recuerda de cada placa (por numSerie) entre payloads."""

    def __init__(self):
        self.ult_oxi = 0.0
        self.ult_temp = 0.0
        self.ult_mov = time.time()
        self.mov_max = None  # pico de aceleracion del minuto en curso
        self.mov_piel = False  # en ese minuto el dot estuvo en el cuerpo (temp >= MOV_PIEL_C)
        self.temps = collections.deque()  # (time, temp_c) del ultimo minuto
        self.cayendo = False  # la temperatura esta bajando rapido (se lo quito)
        self.desde = {}      # razon -> time() desde el que esta fuera de rango sin interrupcion
        self.avisada = {}    # razon -> time() del ultimo aviso


class Servicio:
    def __init__(self, a, cfg):
        self.a, self.cfg = a, cfg
        self.umbrales = {**UMBRALES, 'caidaMinG': cfg.get('caida_min_g', CAIDA_MIN_G), **cfg.get('umbrales', {})}
        self.php = Php(a.php)
        self.contactos = Contactos(self.php)
        self.avisos = Avisos(cfg, a.canales)
        self.placas = {}
        self.cola_bd = queue.Queue()
        threading.Thread(target=self._bd, daemon=True).start()

    # Las peticiones a los PHP van en orden en su propio hilo
    def _bd(self):
        while True:
            script, params = self.cola_bd.get()
            codigo, texto = self.php.get(script, **params)
            if codigo != 200:
                log(f'[bd] {script} HTTP {codigo or "sin conexion"}: {texto.strip()[:200]}')
            elif self.a.verboso or script not in ('insertarOximetria.php', 'insertarTemperatura.php', 'insertarMovimiento.php'):
                log(f'[bd] {script} {params.get("serie")}: {texto.strip()[:80]}')

    def guardar(self, script, **params):
        self.cola_bd.put((script, params))

    def al_recibir(self, topico, datos):
        if not topico.endswith('/data'):
            return
        p = json.loads(datos)
        serie = str(p.get('serie', '')).upper()
        if not re.fullmatch(r'[0-9A-F]{12}', serie):
            return
        placa = self.placas.setdefault(serie, Placa())
        ahora = time.time()
        self._temp_rapida(p, placa, ahora)
        # Segundos que tardo en llegar (la placa ya tenia hora por SNTP). Sin hora real: 0
        retraso = 0
        if p.get('ts_sync') and isinstance(p.get('ts'), (int, float)):
            retraso = int(ahora - p['ts']) if 0 <= ahora - p['ts'] <= 3600 else 0

        if not self.a.sin_bd:
            self._guardar_lecturas(p, placa, serie, retraso, ahora)
        self._guardar_movimiento(p, placa, serie, ahora)
        self._revisar_alarmas(p, placa, serie, retraso, ahora)

    def _temp_rapida(self, p, placa, ahora):
        """Marca temp_stable = True si la temperatura lleva pareja los ultimos segundos."""
        ventana = self.cfg.get('temp_estable_s', TEMP_RAPIDA_S)
        temp = p.get('temp_c')
        if temp is None:
            placa.temps.clear()
            return
        placa.temps.append((ahora, temp))
        while placa.temps and ahora - placa.temps[0][0] > max(ventana, TEMP_CAIDA_S) + 2:
            placa.temps.popleft()
        if max(t for _, t in placa.temps) - temp >= TEMP_CAIDA_C:
            if p.get('temp_stable') or not placa.cayendo:
                log(f'[temp] {temp} °C, bajó rápido: se quitó el dot o abrió el brazo, no se toma')
            placa.cayendo = True
            p['temp_stable'] = False   # tambien gana sobre la estabilizacion del firmware
            return
        placa.cayendo = False
        if p.get('temp_stable') or not ventana:
            return
        valores = [t for h, t in placa.temps if ahora - h <= ventana + 2]
        cubre = ahora - placa.temps[0][0] >= ventana
        if cubre and max(valores) - min(valores) < TEMP_RAPIDA_VAR and TEMP_RAPIDA_RANGO[0] <= temp <= TEMP_RAPIDA_RANGO[1]:
            p['temp_stable'] = True
            p['_temp_rapida'] = True

    def _guardar_lecturas(self, p, placa, serie, retraso, ahora):
        if p.get('finger') and p.get('spo2') is not None and ahora - placa.ult_oxi >= OXI_CADA_S:
            placa.ult_oxi = ahora
            self.guardar('insertarOximetria.php', spo2=round(p['spo2']), bpm='' if p.get('hr') is None else p['hr'],
                         numSensor=1, serie=serie, retraso=retraso)
        if p.get('temp_stable') and p.get('temp_c') is not None and ahora - placa.ult_temp >= TEMP_CADA_S:
            placa.ult_temp = ahora
            self.guardar('insertarTemperatura.php', tempC=p['temp_c'], numSensor=1, serie=serie, retraso=retraso)
        if p.get('fall') and (p.get('peak_g') or 0) >= self.umbrales.get('caidaMinG', CAIDA_MIN_G):
            # Por MQTT no viaja la postura: se guarda el pico y la Alerta (ver registrarCaida.php)
            self.guardar('registrarCaida.php', pico=p.get('peak_g') or 0, numSensor=2, serie=serie, retraso=retraso)

    def _guardar_movimiento(self, p, placa, serie, ahora):
        """Una LecturaMov por minuto con el pico de aceleracion de ese minuto (consultas 2 y 8).
        Solo si el dot estuvo en el cuerpo, o si hubo un golpe: el dot en la mesa toda la noche
        no aporta nada."""
        pico = p.get('peak_g')
        if isinstance(pico, (int, float)):
            placa.mov_max = pico if placa.mov_max is None else max(placa.mov_max, pico)
            temp = p.get('temp_c')
            if temp is not None and temp >= MOV_PIEL_C:
                placa.mov_piel = True
        if ahora - placa.ult_mov < MOV_CADA_S:
            return
        if placa.mov_max is not None and (placa.mov_piel or placa.mov_max >= 2):
            self.guardar('insertarMovimiento.php', pico=round(placa.mov_max, 2), numSensor=2, serie=serie)
        placa.ult_mov, placa.mov_max, placa.mov_piel = ahora, None, False

    def _revisar_alarmas(self, p, placa, serie, retraso, ahora):
        razones = urgentes(p, self.umbrales)
        for r in list(placa.desde):
            if r not in razones:
                del placa.desde[r]   # volvio a la normalidad: el tiempo empieza de cero
        for r in razones:
            placa.desde.setdefault(r, ahora)
            necesarios = 0 if r == 'fall' else self.a.segundos
            # Caidas: el firmware ya espera 30 s entre una y otra; aqui solo se evita un duplicado
            espera = 5 if r == 'fall' else self.a.repetir_min * 60
            if ahora - placa.desde[r] < necesarios or ahora - placa.avisada.get(r, 0) < espera:
                continue
            placa.avisada[r] = ahora
            self._alertar(r, p, serie, retraso)

    def _alertar(self, razon, p, serie, retraso):
        tipo, que, campo = RAZONES[razon]
        valor = p.get(campo[0]) if campo else p.get('peak_g')
        if razon != 'fall' and valor is not None:
            self.guardar('registrarAlerta.php', tipo=tipo, valor=valor, serie=serie, retraso=retraso)

        info = self.contactos.de(serie)
        adulto = info.get('adulto')
        if adulto is None:
            log(f'[alerta] {que} en la placa {serie}, pero no esta asignada a ningun adulto: no se avisa')
            return
        hora = datetime.now().strftime('%H:%M:%S')
        if razon == 'fall':
            texto = (f'🚨 hub-dot: {que} de {adulto["nombre"]}.\n'
                     f'Impacto de {valor} g y cambio de postura a las {hora}. Revise a la persona de inmediato.')
        else:
            texto = (f'⚠️ hub-dot: {que} de {adulto["nombre"]}: {valor} {campo[1]} '
                     f'({campo[2].format(**self.umbrales)}).\n'
                     f'Lleva más de {self.a.segundos:g} s así ({hora}).')
        lada = self.cfg.get('lada_pais', '52')
        telefonos = sorted({telefono_internacional(c['telefono'], lada) for c in info['contactos']})
        # "permitidos" en alertas_config.json: solo esos numeros reciben (los de los datos de
        # ejemplo son inventados y podrian ser de alguien real)
        permitidos = self.cfg.get('permitidos')
        if permitidos is not None:
            permitidos = {telefono_internacional(t, lada) for t in permitidos}
            omitidos = [t for t in telefonos if t not in permitidos]
            telefonos = [t for t in telefonos if t in permitidos]
            if omitidos:
                log(f'[alerta] no se avisa a {", ".join(omitidos)}: no estan en "permitidos"')
        log(f'[alerta] {que} de {adulto["nombre"]} ({serie}) → {", ".join(telefonos) or "sin cuidadores con telefono y recibeNotif"}')
        for tel in telefonos:
            self.avisos.enviar(tel, texto)
        self.avisos.enviar_correo(texto, f'hub-dot: {que} de {adulto["nombre"]}')


def cargar_config(ruta):
    if not os.path.exists(ruta):
        return {}
    with open(ruta, encoding='utf-8') as f:
        return json.load(f)


CANALES = ('telegram', 'callmebot', 'twilio', 'correo', 'consola')


def main():
    for flujo in (sys.stdout, sys.stderr):
        flujo.reconfigure(encoding='utf-8', errors='replace')   # emojis en la consola de Windows

    ap = argparse.ArgumentParser(description='Guarda en MySQL y avisa al celular lo que mandan las placas hub-dot')
    ap.add_argument('--broker', default='127.0.0.1')
    ap.add_argument('--port', type=int, default=1883)
    ap.add_argument('--eq', default='+', help='equipo (reto2026/<eq>/data); por defecto, todos')
    ap.add_argument('--php', default='http://localhost/proyecto', help='carpeta con los PHP en XAMPP')
    ap.add_argument('--config', default=os.path.join(AQUI, 'alertas_config.json'))
    ap.add_argument('--canal', action='append', choices=CANALES,
                    help='canal de aviso (se puede repetir); por defecto, "canales" de alertas_config.json')
    ap.add_argument('--sin-bd', action='store_true', help='no guardar lecturas (las placas ya suben por WiFi)')
    ap.add_argument('--segundos', type=float, default=15, help='segundos seguidos fuera de rango para avisar')
    ap.add_argument('--repetir-min', type=float, default=10, help='minutos antes de repetir el mismo aviso')
    ap.add_argument('--probar', metavar='TELEFONO', help='manda un aviso de prueba a ese numero y sale')
    ap.add_argument('--telegram-ids', action='store_true', help='muestra quien le ha escrito al bot y sale')
    ap.add_argument('--verboso', action='store_true', help='muestra cada lectura que se guarda')
    a = ap.parse_args()

    cfg = cargar_config(a.config)
    # "proveedor" (un solo canal) es el nombre viejo de "canales"
    a.canales = a.canal or cfg.get('canales') or [cfg.get('proveedor', 'consola')]
    for c in a.canales:
        if c not in CANALES:
            sys.exit(f'Canal desconocido en alertas_config.json: {c} (validos: {", ".join(CANALES)})')

    if a.telegram_ids:
        t = Telegram(cfg, escuchar=False)
        if not t.token:
            sys.exit(1)
        for u in t._api('getUpdates').get('result', []):
            m = u.get('message') or {}
            quien = m.get('from') or {}
            print(m.get('chat', {}).get('id'), quien.get('first_name', ''), quien.get('username', ''),
                  (m.get('contact') or {}).get('phone_number', ''), m.get('text', ''))
        print('Ligados (telegram_chats.json + config):', json.dumps(t.chats))
        return

    if a.probar:
        tel = telefono_internacional(a.probar, cfg.get('lada_pais', '52'))
        ok = Avisos(cfg, a.canales, escuchar=False).enviar_ya(tel, '✅ hub-dot: prueba de alertas. Si te llegó, ya quedó listo.')
        sys.exit(0 if ok else 1)

    log(f'Avisos por: {", ".join(a.canales)} · BD: {"no guarda lecturas (--sin-bd)" if a.sin_bd else a.php} · '
        f'aviso tras {a.segundos:g} s fuera de rango, repite cada {a.repetir_min:g} min')
    servicio = Servicio(a, cfg)
    log('Limites urgentes: ' + ', '.join(f'{k}={v}' for k, v in servicio.umbrales.items()))
    sus = Suscriptor(a.broker, a.port, [f'reto2026/{a.eq}/data'], servicio.al_recibir)
    try:
        sus.correr()
    except KeyboardInterrupt:
        pass


if __name__ == '__main__':
    main()
