# hub-dot

Wearable para monitorear a adultos mayores sin que tengan que hacer nada: mide signos vitales por tandas y detecta caídas. Son dos placas Seeed XIAO ESP32-C3 colocadas en partes distintas del cuerpo.

| Placa | Ubicación | Sensores | Función |
| --- | --- | --- | --- |
| **hub** | Muñeca | MAX30102 | Frecuencia cardiaca y SpO2, salida por WiFi |
| **dot** | Axila | MPU6050, TMP117 | Detección de caídas y temperatura axilar |

## Cómo está organizado

Cada placa tiene su propio programa en `firmware/`. Los dos usan piezas de `components/`, que son de tres tipos:

```
SENSOR (driver)        →  ALGORITMO                          →  RED
lee el chip por I2C       interpreta las lecturas                sube a la base de datos

HUB (muñeca)
  max30102  ─────────→  pulse_ox       pulso y SpO2  ────────┐
                                                              │
DOT (axila)                                                   ├─→ net → scripts PHP → MySQL
  mpu6050   ─────────→  fall_detect    ¿se cayó?  ───────────┤
  tmp117    ─────────→  axillary_temp  ¿ya es estable?  ─────┘
```

| Carpeta | Qué hay |
| --- | --- |
| `firmware/hub/main/main.cpp` | Programa de la muñeca: lee el MAX30102 y sube el SpO2 y el pulso cada 15 s |
| `firmware/dot/main/main.cpp` | Programa de la axila: detecta caídas y sube la temperatura cuando es estable |
| `components/sensors/` | Drivers: `max30102`, `mpu6050`, `tmp117`. Solo hablan con el chip y entregan números crudos |
| `components/algorithms/` | `pulse_ox` (pulso y SpO2), `fall_detect` (caídas), `axillary_temp` (temperatura confiable), `wear_detect` (¿la traen puesta?) |
| `components/net/` | `wifi` (conexión), `db_upload` (manda las lecturas a los PHP en segundo plano), `mqtt_pub` (publica el payload JSON) y `vital_ranges.hpp` (rangos normales) |
| `database/esquema.sql` | Esquema de la base de datos `ProyectoIoT` (MySQL de XAMPP) en 3FN, con las placas ya registradas |
| `database/php/` | Scripts que llaman las placas (`insertarOximetria.php`, `insertarTemperatura.php`, `insertarMovimiento.php`, `registrarCaida.php`, `registrarAlerta.php`) y las APIs del dashboard (`api_vivo.php`, `api_historico.php`). Se copian a `C:\xampp\htdocs\proyecto` |
| `database/consultas.sql` | Las 10 consultas del reporte (las mismas del Historial del dashboard) |
| `docs/base_de_datos.md` | Diagrama E-R, modelo relacional, normalización y cómo sacar el diagrama de phpMyAdmin |
| `datasheets/` | Hojas de datos de los sensores |

### Configuración

El WiFi, la URL del servidor y el broker MQTT se configuran con `idf.py menuconfig` → *hub-dot WiFi*. Al arrancar, cada placa imprime su `numSerie` (su MAC), que es el que hay que registrar en la tabla `Dispositivo`; cada chip va en `Sensor` con el `numSensor` que usa el firmware (`NUM_SENSOR_*` en cada `main.cpp`). Las lecturas no tienen id propio: su llave es `(numSerie, numSensor, fecha, hora)`.

## Esquema de datos (payload JSON)

Mientras la placa está puesta, publica un JSON plano cada 5 s en el tópico `reto2026/<equipo>/data` con **QoS 1** (ver *Detección de uso*: quitada no publica nada). El dot además lo publica en el momento en que detecta una caída. Los dos comparten el tópico y se distinguen por `device_id`. El JSON se arma con ArduinoJson 7 en `build_payload()` de cada `main.cpp`, y se imprime en el monitor serial antes de publicarse.

Un valor que todavía no es válido (sin dedo, o la temperatura sin estabilizar) va como `null`, nunca como `0`, para que no se grafique como lectura real.

### Campos comunes

| Campo | Unidad | Tipo | Valores | Descripción |
| --- | --- | --- | --- | --- |
| `device_id` | — | texto | `eq01-hub`, `eq01-dot` | Quién publica (`<equipo>-<placa>`) |
| `serie` | — | texto | 12 hex | MAC de la placa = `Dispositivo.numSerie` en la BD |
| `ts` | s | entero | Unix UTC | Hora de la lectura (SNTP) |
| `ts_sync` | — | booleano | | `false`: el reloj no se ha sincronizado y `ts` son segundos desde el arranque |
| `alarm` | — | booleano | | `true` si algún valor está fuera de rango o hubo caída |
| `alarm_reasons` | — | arreglo de texto | `spo2_low`, `hr_low`, `hr_high`, `temp_low`, `temp_high`, `fall` | Por qué hay alarma |

### Variables (rango normal = límite de las alarmas, `components/net/include/vital_ranges.hpp`)

| Variable | Placa | Campo | Unidad | Tipo | Rango normal |
| --- | --- | --- | --- | --- | --- |
| Oximetría | hub | `spo2` | % | decimal (1) | 95 – 100 |
| Frecuencia cardiaca | hub | `hr` | lpm | entero | 60 – 100 |
| Dedo en el sensor | hub | `finger` | — | booleano | `true` |
| Temperatura axilar (cruda, cada 10 s) | dot | `temp_c` | °C | decimal (1) | 35.5 – 37.5 * |
| Temperatura estable | dot | `temp_stable` | — | booleano | `true` ** |
| Pico de aceleración (últimos 5 s) | dot | `peak_g` | g | decimal (2) | 0 – 2.5 |
| Caída | dot | `fall` | — | booleano | `false` |

\* La axila marca unos 0.5 °C menos que la temperatura oral (36.1 – 37.2), por eso el rango baja.

\*\* `temp_c` se manda desde la primera lectura del TMP117 (solo es `null` antes de esa lectura). `temp_stable` pasa a `true` cuando las últimas 30 lecturas (5 min) varían menos de 0.2 °C y están entre 34 y 42 °C; hasta entonces es la piel calentándose. Las alarmas `temp_low`/`temp_high` y la fila en `LecturaTemp` (una cada 30 s) solo se generan con `temp_stable` en `true`.

### Detección de uso (sin botón de encendido)

Ninguna placa manda datos mientras no la traen puesta: ni a MySQL, ni al tópico de datos. Cada una lo decide con un sensor que ya tiene (`components/algorithms/wear_detect`):

| Placa | Se considera puesta cuando… | Se considera quitada cuando… |
| --- | --- | --- |
| hub | el MAX30102 recibe la luz infrarroja reflejada por la piel (IR ≥ 15000) durante **3 s** seguidos | deja de recibirla durante **5 s** seguidos |
| dot | el TMP117 marca **≥ 32 °C** (piel) en 2 lecturas seguidas (10 s) | marca **< 31 °C** en 3 lecturas seguidas (20 s) |

- **Por qué esperar unos segundos.** Mover la correa o abrir el brazo un momento no corta los datos.
- **Por qué dos umbrales en el dot.** Así no parpadea cuando la temperatura queda justo en el límite.
- **Al encender, la placa arranca como "no puesta"** hasta que su sensor lo confirme.
- **Caídas con el dot quitado.** El patrón se ignora: es la placa cayéndose de la mesa, no la persona. En el monitor serial aparece `Fall pattern ignored`.
- **Limitación.** En un lugar a más de ~32 °C, el dot no puede distinguir por temperatura si lo traen puesto.

El dashboard sabe si una placa está encendida pero sin usar por el campo `worn` del tópico de estado (ver abajo).

### Ejemplos

```json
{"device_id":"eq01-hub","serie":"B81F3F2C9240","ts":1795537800,"ts_sync":true,"finger":true,"spo2":97.4,"hr":72,"alarm":false,"alarm_reasons":[]}
{"device_id":"eq01-dot","serie":"B81F3F2CA220","ts":1795537802,"ts_sync":true,"temp_c":36.6,"temp_stable":true,"peak_g":1.04,"fall":false,"alarm":false,"alarm_reasons":[]}
{"device_id":"eq01-dot","serie":"B81F3F2CA220","ts":1795537840,"ts_sync":true,"temp_c":36.6,"temp_stable":true,"peak_g":3.45,"fall":true,"alarm":true,"alarm_reasons":["fall"]}
```

### MQTT

| Tópico | Contenido | QoS | Retain |
| --- | --- | --- | --- |
| `reto2026/<equipo>/data` | El payload de arriba, solo mientras la placa está puesta | 1 | no |
| `reto2026/<equipo>/imu` | `{"roll":-4,"pitch":12}`: inclinación del dot en grados respecto a la postura de cuando se lo pusieron, 5 veces por segundo, solo puesto. La usa el nivel del dashboard | 0 | no |
| `reto2026/<equipo>/status/<placa>` | `{"device_id":"eq01-dot","online":true,"worn":true}` al conectar y cada vez que se la ponen o se la quitan (`"worn":false` = encendida pero sin usar). `{"device_id":"eq01-dot","online":false}` lo publica el broker (Last Will) si la placa se apaga o pierde el WiFi | 1 | sí |

**¿Por qué QoS 1?** Garantiza que el broker recibe cada mensaje al menos una vez: si el WiFi parpadea después de mandarlo, el ESP32 lo reenvía hasta recibir el PUBACK. Para un adulto mayor no queremos perder una caída ni una lectura fuera de rango. QoS 0 sí podría perderlas, y QoS 2 agrega un saludo de 4 pasos que no hace falta, porque un duplicado se detecta por `device_id` + `ts`. Si la placa no está conectada al broker cuando toca publicar, ese payload se descarta (ya viene otro en 5 s); las caídas, además, se guardan en MySQL por HTTP con reintentos de hasta 10 min.

El broker, el usuario y el equipo se configuran en `idf.py menuconfig` → *hub-dot WiFi*. Por defecto apuntan a Mosquitto en la laptop servidor (`mqtt://192.168.1.71:1883`, sin usuario). Para que las placas lleguen a Apache y a Mosquitto, en esa laptop hay que correr una vez, como administrador, `database/configurar_laptop.ps1` (abre el listener de Mosquitto y los puertos 80 y 1883 en el firewall).

## Dashboard

Página web en `dashboard/` (HTML, CSS y JS, sin compilar nada): pestañas **Resumen**, **Signos**, **Enfoque** (para proyectar) e **Historial**. Funciona en computadora y en celular.

- **En vivo:** se conecta a Mosquitto por WebSocket con MQTT.js y escucha `data`, `status/+` e `imu` del equipo.
- **Historial:** lee MySQL con `database/php/api_historico.php` (las mismas consultas que `historico.php`, en JSON).
- Las librerías (ECharts, MQTT.js) y la letra están dentro de la carpeta: funciona sin internet.

Para usarlo en la laptop servidor (XAMPP):

1. Corre `database/configurar_laptop.ps1` (agrega el listener WebSocket 9001 a Mosquitto y abre el puerto).
2. Copia `database/php/api_historico.php` junto a los demás PHP (`C:\xampp\htdocs\proyecto\`).
3. Copia la carpeta `dashboard` a `C:\xampp\htdocs\proyecto\dashboard`.
4. Abre `http://localhost/proyecto/dashboard/`, o desde el celular en la misma red `http://<IP de la laptop>/proyecto/dashboard/`.

Parámetros opcionales en la URL: `?eq=eq04` (equipo), `?broker=ws://IP:9001` (otro broker), `?demo` (datos simulados, sin placas).

## Servicio de alertas (Telegram, WhatsApp, correo) y guardado en MySQL

`tools/servicio_alertas.py` corre en la laptop servidor, escucha `reto2026/+/data` en Mosquitto (llegue por WiFi o por `tools/puente_usb.py`) y:

1. **Guarda las lecturas en MySQL** con los mismos PHP que las placas, al mismo ritmo que el firmware (SpO2/pulso cada 15 s, temperatura estable cada 30 s, cada caída). Además guarda **el pico de aceleración de cada minuto** en `LecturaMov` (`insertarMovimiento.php`), con el dot en el cuerpo o si hubo un golpe. Si las placas sí suben por WiFi, córrelo con `--sin-bd` para no duplicar.
2. **Avisa al celular** a los cuidadores del adulto que trae la placa: los de `Cuida` con `Cuidador.recibeNotif` y sus `TelefonosCuidador` (`contactos.php`).
   - **Caída:** de inmediato, cada una.
   - **Signos vitales urgentes** (`database/php/umbrales.php`: SpO2 < 90 %, pulso < 50 o > 120 lpm, temperatura estable < 35 o > 38 °C): si siguen así 15 s seguidos. Se guardan en `Alerta` (`registrarAlerta.php`). El dashboard marca en amarillo desde el rango normal; al celular solo va lo urgente.
   - El mismo aviso no se repite antes de 10 min (`--repetir-min`).

Canales (`"canales"` en `tools/alertas_config.json`, copia de `alertas_config.ejemplo.json`; no se sube a git):

| Canal | Para qué | Qué necesita |
| --- | --- | --- |
| `telegram` (recomendado) | Casi instantáneo, gratis, sin límite | Un bot de @BotFather (`/newbot`) y su token en `telegram.token`. Cada familiar abre el bot, manda `/start` y toca **Compartir mi número**: queda ligado solo (`tools/telegram_chats.json`) |
| `callmebot` | WhatsApp gratis | Cada celular saca su apikey (<https://www.callmebot.com/blog/free-api-whatsapp-messages/>). Tiene límite y a veces tarda |
| `correo` | Personal médico | SMTP (Gmail con contraseña de aplicación) y `correo.para` |
| `consola` | Pruebas | Nada: imprime los mensajes |

`"permitidos"`: solo esos números reciben (los teléfonos de ejemplo de la BD son inventados). Una base creada antes de estos cambios necesita `database/migracion_alertas.sql`.

```
python tools/servicio_alertas.py                       # el servicio (Ctrl+C para salir)
python tools/servicio_alertas.py --probar 5512345678   # un aviso de prueba
python tools/servicio_alertas.py --canal consola       # sin mandar nada
python tools/servicio_alertas.py --telegram-ids        # quién le ha escrito al bot
```

## Datos de demostración: dos adultos

- **María (1)** trae las placas reales: sus lecturas son las que se van guardando.
- **José (2)** tiene una semana de datos generada por `python tools/semana_demo.py` (mismo ritmo que el firmware, con bajadas de SpO2, fiebre, una bradicardia y dos caídas; las alertas siguen la regla del servicio). Solo borra y regenera lo de José. Termina hace 30 min: córrelo otra vez antes de presentar para que "últimas 24 horas" tenga datos.

La pestaña **Historial** del dashboard tiene una tarjeta por cada consulta de `database/consultas.sql` (etiquetas C1 a C10) y se actualiza sola cada 30 s.

## Autores

- Imad Jared Cabrera Trejo
- Melissa Moreno Franca
