#!/usr/bin/env python3
# Hub and dot 2026
# Imad Jared Cabrera Trejo
# Melissa Moreno Franca
#
# Puente USB -> MQTT: para usar el dashboard sin WiFi en las placas (por ejemplo en una red
# que no deja que las placas hablen con la laptop). Lee el serial de las placas conectadas por
# USB y publica en el broker local lo mismo que publicarian ellas por WiFi:
#
#   reto2026/<equipo>/data            cada linea JSON del payload (la placa la imprime cada 5 s)
#   reto2026/<equipo>/imu             lineas "IMU {...}" del dot (las imprime cuando no tiene broker)
#   reto2026/<equipo>/status/<placa>  {"online","worn"} retenido: puesta/quitada segun el log
#
# Uso (con Mosquitto corriendo en esta compu):
#   python tools/puente_usb.py                 # encuentra solas las placas (USB de Espressif)
#   python tools/puente_usb.py COM5 COM7       # o los puertos a mano
#   python tools/puente_usb.py --broker 127.0.0.1 --eq eq04
# Requiere pyserial (viene con ESP-IDF). No usar al mismo tiempo que `idf.py monitor`.

import argparse, json, re, socket, struct, sys, threading, time

import serial
from serial.tools import list_ports

ANSI = re.compile(r'\x1b\[[0-9;]*m')


class Mqtt:
    """Cliente MQTT 3.1.1 minimo: solo CONNECT, PUBLISH QoS 0 y PING. Se reconecta solo."""

    def __init__(self, host, port):
        self.host, self.port = host, port
        self.sock = None
        self.lock = threading.Lock()
        threading.Thread(target=self._ping, daemon=True).start()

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

    def _connect(self):
        s = socket.create_connection((self.host, self.port), timeout=5)
        cid = 'puente-usb-%d' % (int(time.time()) % 100000)
        body = self._str('MQTT') + bytes([4, 0x02]) + struct.pack('!H', 60) + self._str(cid)
        s.sendall(bytes([0x10]) + self._len(len(body)) + body)
        ack = s.recv(4)
        if len(ack) < 4 or ack[0] != 0x20 or ack[3] != 0:
            raise ConnectionError('el broker rechazo la conexion')
        s.settimeout(None)
        self.sock = s
        print(f'[mqtt] conectado a {self.host}:{self.port}')

    def publish(self, topic, payload, retain=False):
        body = self._str(topic) + (payload.encode() if isinstance(payload, str) else payload)
        pkt = bytes([0x30 | (1 if retain else 0)]) + self._len(len(body)) + body
        with self.lock:
            for _ in range(2):
                try:
                    if self.sock is None:
                        self._connect()
                    self.sock.sendall(pkt)
                    return True
                except OSError as e:
                    print(f'[mqtt] sin broker ({e}), reintentando')
                    self.sock = None
                    time.sleep(1)
        return False

    def _ping(self):
        while True:
            time.sleep(20)
            with self.lock:
                try:
                    if self.sock:
                        self.sock.sendall(b'\xc0\x00')
                except OSError:
                    self.sock = None


class Placa(threading.Thread):
    def __init__(self, port, mqtt, equipo):
        super().__init__(daemon=True)
        self.port, self.mqtt, self.equipo = port, mqtt, equipo
        self.board = None       # 'hub' o 'dot'
        self.worn = False

    def base(self):
        return f'reto2026/{self.equipo}'

    def status(self, online=True):
        if not self.board:
            return
        msg = {'device_id': f'{self.equipo}-{self.board}', 'online': online}
        if online:
            msg['worn'] = self.worn
        self.mqtt.publish(f'{self.base()}/status/{self.board}', json.dumps(msg), retain=True)

    def identify(self, line):
        if self.board:
            return
        if line.startswith('IR:') or 'MAX30102' in line:
            self.board = 'hub'
        elif line.startswith('Temp:') or 'TMP117' in line or 'MPU6050' in line:
            self.board = 'dot'
        if self.board:
            print(f'[{self.port}] es el {self.board}')
            self.status()

    def handle(self, line):
        self.identify(line)
        # Reinicios de la placa (falta de corriente, panic): a la consola, para saber por que se cayo
        if re.search(r'rst:0x|[Bb]rownout|Guru Meditation|abort\(\)|Backtrace:|Rebooting', line):
            print(f'[{self.board or self.port}] REINICIO: {line}', flush=True)
        # Errores y advertencias de la placa: a la consola, para diagnosticar sin cerrar el puente
        if re.match(r'^[EW] \(\d+\)', line) and 'wifi' not in line and 'mqtt' not in line and 'esp-tls' not in line \
                and 'transport_base' not in line and 'mqtt_client' not in line:
            print(f'[{self.board or self.port}] {line}')
        if line.startswith('{') and line.endswith('}'):
            try:
                p = json.loads(line)
            except ValueError:
                return
            dev = str(p.get('device_id', ''))
            if '-' in dev:
                self.equipo, b = dev.rsplit('-', 1)
                if self.board != b:
                    self.board = b
                    print(f'[{self.port}] es el {b} ({self.equipo})')
            # La placa solo manda datos mientras esta puesta
            if not self.worn:
                self.worn = True
                self.status()
            self.mqtt.publish(f'{self.base()}/data', line)
        elif line.startswith('IMU {'):
            self.mqtt.publish(f'{self.base()}/imu', line[4:])
        elif ' is on: sending data' in line:
            self.worn = True
            self.status()
        elif ' is off: nothing is sent' in line:
            self.worn = False
            self.status()

    def run(self):
        while True:
            try:
                s = serial.Serial()
                s.port, s.baudrate, s.timeout = self.port, 115200, 0.02   # sin esperar: cada linea sale en cuanto llega
                s.dtr = False   # abrir el puerto sin reiniciar la placa
                s.rts = False
                s.open()
                print(f'[{self.port}] abierto')
                buf = b''
                while True:
                    buf += s.read(s.in_waiting or 1)
                    while b'\n' in buf:
                        raw, buf = buf.split(b'\n', 1)
                        line = ANSI.sub('', raw.decode('utf-8', 'replace')).strip()
                        if line:
                            self.handle(line)
            except (serial.SerialException, OSError) as e:
                print(f'[{self.port}] desconectado ({e}), reintentando en 2 s')
                self.status(online=False)
                time.sleep(2)


def main():
    ap = argparse.ArgumentParser(description='Puente USB (serial) -> MQTT para hub-dot')
    ap.add_argument('ports', nargs='*', help='puertos serie; por defecto, todos los USB de Espressif')
    ap.add_argument('--broker', default='127.0.0.1')
    ap.add_argument('--port', type=int, default=1883)
    ap.add_argument('--eq', default='eq04', help='equipo si la placa todavia no imprime su device_id')
    a = ap.parse_args()

    ports = a.ports or [p.device for p in list_ports.comports() if p.vid == 0x303A]
    if not ports:
        sys.exit('No encontre placas por USB. Conectalas o pasa los puertos (por ejemplo COM5).')
    mqtt = Mqtt(a.broker, a.port)
    placas = [Placa(p, mqtt, a.eq) for p in ports]
    for p in placas:
        p.start()
    print(f'Puente activo con {len(ports)} placa(s). Ctrl+C para salir.')
    try:
        while True:
            time.sleep(1)
    except KeyboardInterrupt:
        for p in placas:
            p.status(online=False)


if __name__ == '__main__':
    main()
