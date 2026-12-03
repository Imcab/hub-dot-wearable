# Base de datos `ProyectoIoT`

MariaDB 10.11 de XAMPP. El esquema está en [`database/esquema.sql`](../database/esquema.sql), las consultas del reporte en [`database/consultas.sql`](../database/consultas.sql) y el programa de consulta de históricos es la pestaña **Historial** del dashboard (datos de [`database/php/api_historico.php`](../database/php/api_historico.php)).

## i. Diagrama Entidad-Relación

GitHub y VS Code dibujan este diagrama solos. Para tenerlo como imagen en el reporte, pega el bloque en <https://mermaid.live> y descárgalo como PNG o SVG.

```mermaid
erDiagram
    AdultoMayor ||--o{ Cuida : "es cuidado por"
    Cuidador    ||--o{ Cuida : "cuida a"
    Cuidador    ||--o{ TelefonosCuidador : tiene
    AdultoMayor |o--o{ Dispositivo : "trae puesto"
    Dispositivo ||--|{ Sensor : contiene
    Sensor      ||--o{ LecturaOxi : mide
    Sensor      ||--o{ LecturaTemp : mide
    Sensor      ||--o{ LecturaMov : mide
    AdultoMayor |o--o{ LecturaOxi : "de quien es"
    AdultoMayor |o--o{ LecturaTemp : "de quien es"
    AdultoMayor |o--o{ LecturaMov : "de quien es"
    AdultoMayor ||--o{ Alerta : genera

    AdultoMayor {
        int idAdulto PK
        varchar nombre
        varchar apPaterno
        varchar apMaterno
        date fechaNac
    }
    Cuidador {
        int idCuidador PK
        varchar nombre
        varchar apPaterno
        varchar apMaterno
        boolean recibeNotif
    }
    TelefonosCuidador {
        int idCuidador PK, FK
        varchar telefono PK
    }
    Cuida {
        int idCuidador PK, FK
        int idAdulto PK, FK
        varchar rol "familiar, enfermero, medico, cuidador"
        varchar parentesco "solo si rol = familiar"
    }
    Dispositivo {
        char numSerie PK "MAC de la placa"
        varchar tipo "hub o dot"
        int idAdulto FK "NULL = sin asignar"
    }
    Sensor {
        char numSerie PK, FK
        tinyint numSensor PK
        varchar tipo "MAX30102, TMP117, MPU6050"
    }
    LecturaOxi {
        char numSerie PK, FK
        tinyint numSensor PK, FK
        date fecha PK
        time hora PK
        int idAdulto FK
        tinyint spo2
        smallint bpm
    }
    LecturaTemp {
        char numSerie PK, FK
        tinyint numSensor PK, FK
        date fecha PK
        time hora PK
        int idAdulto FK
        decimal tempC
    }
    LecturaMov {
        char numSerie PK, FK
        tinyint numSensor PK, FK
        date fecha PK
        time hora PK
        int idAdulto FK
        decimal picoG "pico del minuto, g"
    }
    Alerta {
        int idAdulto PK, FK
        varchar tipo PK "caida, spo2_baja, pulso_*, temp_*"
        date fecha PK
        time hora PK
        decimal valorDetectado
    }
```

### Cardinalidades

| Relación | Cardinalidad | Por qué |
| --- | --- | --- |
| Cuidador – AdultoMayor (`Cuida`) | N : M | Un adulto tiene varios cuidadores y un enfermero cuida a varios adultos |
| Cuidador – TelefonosCuidador | 1 : 0..N | Un cuidador puede no tener teléfono o tener varios |
| AdultoMayor – Dispositivo | 0..1 : 0..N | Una placa puede estar sin asignar (en bodega) y un adulto puede no tener placa |
| Dispositivo – Sensor | 1 : 1..N | El hub tiene el MAX30102 y el dot tiene el TMP117 y el MPU6050 |
| Sensor – Lectura* | 1 : 0..N | Cada lectura la toma exactamente un sensor |
| AdultoMayor – Lectura* | 0..1 : 0..N | De quién era la placa cuando se tomó la lectura (NULL si no estaba asignada) |
| AdultoMayor – Alerta | 1 : 0..N | Cada caída o signo vital fuera de rango es de un adulto |

## ii. Modelo relacional

<u>Subrayado</u> = llave primaria, *cursiva* = llave foránea.

- **AdultoMayor** (<u>idAdulto</u>, nombre, apPaterno, apMaterno, fechaNac)
- **Cuidador** (<u>idCuidador</u>, nombre, apPaterno, apMaterno, recibeNotif)
- **TelefonosCuidador** (<u>*idCuidador*</u>, <u>telefono</u>)
- **Cuida** (<u>*idCuidador*</u>, <u>*idAdulto*</u>, rol, parentesco)
- **Dispositivo** (<u>numSerie</u>, tipo, *idAdulto*)
- **Sensor** (<u>*numSerie*</u>, <u>numSensor</u>, tipo)
- **LecturaOxi** (<u>*numSerie*</u>, <u>*numSensor*</u>, <u>fecha</u>, <u>hora</u>, *idAdulto*, spo2, bpm)
- **LecturaTemp** (<u>*numSerie*</u>, <u>*numSensor*</u>, <u>fecha</u>, <u>hora</u>, *idAdulto*, tempC)
- **LecturaMov** (<u>*numSerie*</u>, <u>*numSensor*</u>, <u>fecha</u>, <u>hora</u>, *idAdulto*, picoG)
- **Alerta** (<u>*idAdulto*</u>, <u>tipo</u>, <u>fecha</u>, <u>hora</u>, valorDetectado)

Llaves foráneas:

- `TelefonosCuidador.idCuidador` → `Cuidador`
- `Cuida.idCuidador` → `Cuidador`
- `Cuida.idAdulto` → `AdultoMayor`
- `Dispositivo.idAdulto` → `AdultoMayor`
- `Sensor.numSerie` → `Dispositivo`
- `Lectura*.(numSerie, numSensor)` → `Sensor`
- `Lectura*.idAdulto` → `AdultoMayor`
- `Alerta.idAdulto` → `AdultoMayor`

### Normalización (3FN)

- **1FN.** Todos los valores son atómicos. Los teléfonos, que tienen varios valores, van en su propia tabla, `TelefonosCuidador`.
- **2FN.** En las tablas con llave compuesta, cada atributo depende de la llave completa:
  - En `Cuida`, `rol` y `parentesco` son de la pareja cuidador-adulto, no del cuidador solo. Laura es *hija* de María y *enfermera* de José, por eso el rol no está en `Cuidador`.
  - En `Sensor`, `tipo` depende de qué chip es dentro de qué placa.
- **3FN.** No hay dependencias transitivas:
  - `Lectura*.idAdulto` **no** se deduce de `Dispositivo.idAdulto`. Ese campo dice quién trae la placa *hoy*; el de la lectura dice quién la traía *cuando se midió*. Si la placa se reasigna, el historial no cambia de dueño.
- **Llaves naturales en vez de ids de más.** Solo las personas tienen un id `AUTO_INCREMENT`, porque no hay un dato propio que las identifique. Lo demás se identifica con lo que ya es único:
  - Una placa, por su MAC (`numSerie`).
  - Un sensor, por su placa y su número (`numSerie`, `numSensor`).
  - Una lectura, por su sensor y el momento en que se tomó (`numSerie`, `numSensor`, `fecha`, `hora`). Un sensor no manda dos lecturas en el mismo segundo.

### Restricciones de integridad

- **Reglas `CHECK`:**
  - `Dispositivo.tipo` solo acepta `hub` o `dot`.
  - `Sensor.tipo` solo acepta `MAX30102`, `TMP117` o `MPU6050`.
  - `Cuida.rol` tiene una lista cerrada de valores, y `parentesco` solo se permite cuando el rol es `familiar`.
  - Rangos físicos posibles: `spo2` entre 0 y 100, `bpm` entre 20 y 250, `tempC` entre 25 y 45.
- **Llave primaria de las lecturas:** si la placa reintenta mandar la misma lectura, no se guarda dos veces. El PHP responde 200 y avisa que ya estaba guardada.
- **`ON DELETE CASCADE`:** al borrar un adulto se borran sus lecturas y alertas.
- **`ON DELETE SET NULL`:** sus placas quedan sin asignar, no se borran.

## iii. Diagrama físico en phpMyAdmin

1. Abre <http://localhost/phpmyadmin> y elige la base **proyectoiot** en la columna izquierda.
2. Arriba, entra a **Más → Diseñador**.
3. Acomoda las tablas arrastrándolas. Las líneas son las llaves foráneas.
4. Para guardar el diagrama:
   - Como imagen: toma una captura de pantalla.
   - Como PDF o SVG: en la barra lateral del Diseñador usa **Exportar esquema**.

Si el Diseñador no aparece, en la pestaña **Operaciones** de la base hay un enlace para configurar el *almacenamiento de configuración de phpMyAdmin*. Dale clic una vez y vuelve a entrar.

## iv. Consultas

Están en [`database/consultas.sql`](../database/consultas.sql), cada una con un comentario de qué pregunta responde:

1. Última lectura de cada sensor de un adulto.
2. Historial de SpO₂, temperatura o aceleración en un rango de fechas.
3. Promedio diario de SpO₂ y temperatura de la última semana.
4. SpO₂ mínima y temperatura máxima y mínima del día, con su hora.
5. Lecturas fuera de rango y la alerta que generó cada una.
6. Alertas más recientes.
7. Alertas por tipo en el último mes.
8. Picos de aceleración de las últimas 24 h y si fueron caída (no se muestra en el dashboard).
9. Sensores del adulto sin datos en los últimos 5 minutos.
10. Cuidadores que reciben notificaciones, con sus teléfonos.

Se corren en phpMyAdmin, en la pestaña **SQL** (arriba se cambia `SET @adulto = ...`).

## v. Programa de consulta de datos históricos

Es la pestaña **Historial** del dashboard (<http://localhost/proyecto/dashboard/#historial>). Arriba se elige a la persona y el rango (hoy, 7 días, 30 días o fechas), y muestra las consultas del punto iv; cada tarjeta lleva su número (C1 ... C10). Los datos salen de [`database/php/api_historico.php`](../database/php/api_historico.php), con las mismas consultas que `consultas.sql`.

Para tener una semana de lecturas sin esperar días, `python tools\semana_demo.py` genera la de José (adulto 2) y no toca a nadie más.
