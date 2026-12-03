-- Hub and dot 2026
-- Imad Jared Cabrera Trejo
-- Melissa Moreno Franca
--
-- Base de datos ProyectoIoT (MySQL/MariaDB de XAMPP). Se importa desde phpMyAdmin
-- (pestaña Importar) o con:  mysql -u root < esquema.sql
--
-- Normalizada a 3FN con llaves naturales: solo las personas (AdultoMayor, Cuidador) tienen
-- un id AUTO_INCREMENT, porque no hay un dato propio que las identifique. Lo demas se
-- identifica con lo que ya es unico:
--   Dispositivo  -> numSerie (la MAC que la placa manda en cada peticion)
--   Sensor       -> (numSerie, numSensor)
--   Lectura*     -> (numSerie, numSensor, fecha, hora): un sensor no da dos lecturas en el
--                   mismo segundo (SpO2 cada 15 s, temperatura cada 30 s, movimiento solo en caidas)
--   Alerta       -> (idAdulto, tipo, fecha, hora)
--   Cuida        -> (idCuidador, idAdulto)
--
-- Las placas no conocen ningun id: mandan su MAC (serie) y el numSensor de cada chip, que
-- son directamente la llave del sensor.

DROP DATABASE IF EXISTS ProyectoIoT;
CREATE DATABASE ProyectoIoT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE ProyectoIoT;

CREATE TABLE AdultoMayor (
    idAdulto   INT AUTO_INCREMENT PRIMARY KEY,
    nombre     VARCHAR(50) NOT NULL,
    apPaterno  VARCHAR(50) NOT NULL,
    apMaterno  VARCHAR(50),
    fechaNac   DATE NOT NULL
) ENGINE=InnoDB;

-- Solo datos de la persona. Su rol (familiar, enfermero...) depende de a quien cuida: va en Cuida
CREATE TABLE Cuidador (
    idCuidador   INT AUTO_INCREMENT PRIMARY KEY,
    nombre       VARCHAR(50) NOT NULL,
    apPaterno    VARCHAR(50) NOT NULL,
    apMaterno    VARCHAR(50),
    recibeNotif  BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

-- Atributo multivaluado (un cuidador, varios telefonos): tabla aparte (1FN)
CREATE TABLE TelefonosCuidador (
    idCuidador  INT NOT NULL,
    telefono    VARCHAR(15) NOT NULL,
    PRIMARY KEY (idCuidador, telefono),
    FOREIGN KEY (idCuidador) REFERENCES Cuidador (idCuidador) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Relacion muchos a muchos. rol y parentesco dependen de la pareja completa (2FN): la misma
-- persona puede ser enfermera de un adulto e hija de otro
CREATE TABLE Cuida (
    idCuidador  INT NOT NULL,
    idAdulto    INT NOT NULL,
    rol         VARCHAR(20) NOT NULL,
    parentesco  VARCHAR(30),                     -- solo si rol = familiar: hija, nieto, esposa...
    PRIMARY KEY (idCuidador, idAdulto),
    CONSTRAINT chk_cuida_rol CHECK (rol IN ('familiar', 'enfermero', 'medico', 'cuidador')),
    CONSTRAINT chk_cuida_parentesco CHECK (rol = 'familiar' OR parentesco IS NULL),
    FOREIGN KEY (idCuidador) REFERENCES Cuidador (idCuidador) ON DELETE CASCADE,
    FOREIGN KEY (idAdulto) REFERENCES AdultoMayor (idAdulto) ON DELETE CASCADE
) ENGINE=InnoDB;

-- idAdulto = quien trae puesta la placa HOY (NULL = sin asignar). Un adulto puede no tener placa
CREATE TABLE Dispositivo (
    numSerie  CHAR(12) PRIMARY KEY,              -- MAC del WiFi en hex, la imprime la placa al arrancar
    tipo      VARCHAR(3) NOT NULL,
    idAdulto  INT,
    CONSTRAINT chk_dispositivo_tipo CHECK (tipo IN ('hub', 'dot')),
    FOREIGN KEY (idAdulto) REFERENCES AdultoMayor (idAdulto) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE Sensor (
    numSerie   CHAR(12) NOT NULL,
    numSensor  TINYINT UNSIGNED NOT NULL,        -- el que esta en el firmware (NUM_SENSOR_*)
    tipo       VARCHAR(10) NOT NULL,
    PRIMARY KEY (numSerie, numSensor),
    CONSTRAINT chk_sensor_tipo CHECK (tipo IN ('MAX30102', 'TMP117', 'MPU6050')),
    FOREIGN KEY (numSerie) REFERENCES Dispositivo (numSerie) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Lecturas: sin id propio. La llave es el sensor + fecha + hora.
-- idAdulto = quien traia la placa CUANDO se tomo la lectura (lo llena el PHP). No es lo mismo
-- que Dispositivo.idAdulto (el de hoy): si la placa se reasigna, el historial no cambia de
-- dueño. Por eso no es una dependencia transitiva. NULL = la placa no estaba asignada.

CREATE TABLE LecturaOxi (
    numSerie   CHAR(12) NOT NULL,
    numSensor  TINYINT UNSIGNED NOT NULL,
    fecha      DATE NOT NULL DEFAULT (CURDATE()),
    hora       TIME NOT NULL DEFAULT (CURTIME()),
    idAdulto   INT,
    spo2       TINYINT UNSIGNED NOT NULL,        -- %
    bpm        SMALLINT UNSIGNED,                -- lpm, NULL si el pulso aun no era confiable
    PRIMARY KEY (numSerie, numSensor, fecha, hora),
    INDEX (idAdulto, fecha, hora),
    CONSTRAINT chk_oxi_spo2 CHECK (spo2 BETWEEN 0 AND 100),
    CONSTRAINT chk_oxi_bpm CHECK (bpm BETWEEN 20 AND 250),
    FOREIGN KEY (numSerie, numSensor) REFERENCES Sensor (numSerie, numSensor)
        ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (idAdulto) REFERENCES AdultoMayor (idAdulto) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE LecturaTemp (
    numSerie   CHAR(12) NOT NULL,
    numSensor  TINYINT UNSIGNED NOT NULL,
    fecha      DATE NOT NULL DEFAULT (CURDATE()),
    hora       TIME NOT NULL DEFAULT (CURTIME()),
    idAdulto   INT,
    tempC      DECIMAL(4,2) NOT NULL,
    PRIMARY KEY (numSerie, numSensor, fecha, hora),
    INDEX (idAdulto, fecha, hora),
    CONSTRAINT chk_temp_tempc CHECK (tempC BETWEEN 25 AND 45),
    FOREIGN KEY (numSerie, numSensor) REFERENCES Sensor (numSerie, numSensor)
        ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (idAdulto) REFERENCES AdultoMayor (idAdulto) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Movimiento: una fila por minuto con el pico de aceleracion de ese minuto (lo guarda
-- tools/servicio_alertas.py con insertarMovimiento.php) y una por cada caida (registrarCaida.php):
-- el pico del impacto. El dot solo publica la magnitud (peak_g), no los ejes
CREATE TABLE LecturaMov (
    numSerie   CHAR(12) NOT NULL,
    numSensor  TINYINT UNSIGNED NOT NULL,
    fecha      DATE NOT NULL DEFAULT (CURDATE()),
    hora       TIME NOT NULL DEFAULT (CURTIME()),
    idAdulto   INT,
    picoG      DECIMAL(5,2) NOT NULL,            -- g, magnitud maxima (1 g = en reposo)
    PRIMARY KEY (numSerie, numSensor, fecha, hora),
    INDEX (idAdulto, fecha, hora),
    CONSTRAINT chk_mov_pico CHECK (picoG BETWEEN 0 AND 999.99),
    FOREIGN KEY (numSerie, numSensor) REFERENCES Sensor (numSerie, numSensor)
        ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (idAdulto) REFERENCES AdultoMayor (idAdulto) ON DELETE CASCADE
) ENGINE=InnoDB;

-- La alerta es del adulto (no del sensor): si la placa se reasigna, sus caidas no se mueven.
-- Las caidas las guarda registrarCaida.php; las de signos vitales, registrarAlerta.php (las
-- manda tools/servicio_alertas.py cuando un valor sigue fuera de rango ~15 s)
CREATE TABLE Alerta (
    idAdulto        INT NOT NULL,
    tipo            VARCHAR(20) NOT NULL,
    fecha           DATE NOT NULL DEFAULT (CURDATE()),
    hora            TIME NOT NULL DEFAULT (CURTIME()),
    valorDetectado  DECIMAL(6,2),                -- caida: pico en g; spo2 en %; pulso en lpm; temp en C
    PRIMARY KEY (idAdulto, tipo, fecha, hora),   -- tambien sirve para buscar caidas repetidas rapido
    CONSTRAINT chk_alerta_tipo CHECK (tipo IN ('caida', 'spo2_baja', 'pulso_bajo', 'pulso_alto',
                                               'temp_baja', 'temp_alta')),
    FOREIGN KEY (idAdulto) REFERENCES AdultoMayor (idAdulto) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Datos para probar (sin lecturas: esas las llenan las placas)
-- Maria (1) trae puestas las dos placas reales. Jose (2) es de ejemplo: sus placas (AA...) no
-- existen fisicamente; su semana de lecturas la genera tools/semana_demo.py.

INSERT INTO AdultoMayor (idAdulto, nombre, apPaterno, apMaterno, fechaNac) VALUES
    (1, 'Maria',  'Lopez',     'Garcia',  '1945-03-12'),
    (2, 'Jose',   'Hernandez', 'Ruiz',    '1940-07-28');

INSERT INTO Cuidador (idCuidador, nombre, apPaterno, apMaterno, recibeNotif) VALUES
    (1, 'Laura',     'Lopez',   'Martinez', TRUE),
    (2, 'Ricardo',   'Sanchez', 'Torres',   TRUE),
    (3, 'Ana',       'Gomez',   'Perez',    FALSE);

-- Laura tiene dos telefonos, Ana ninguno (la tabla aparte permite 0, 1 o varios)
INSERT INTO TelefonosCuidador (idCuidador, telefono) VALUES
    (1, '8112345678'),
    (1, '8187654321'),
    (2, '8111122233');

-- Muchos a muchos: Maria tiene tres cuidadores y Ricardo cuida a dos adultos.
-- Laura es hija de Maria y enfermera de Jose: mismo cuidador, rol distinto segun el adulto
INSERT INTO Cuida (idCuidador, idAdulto, rol, parentesco) VALUES
    (1, 1, 'familiar',  'hija'),
    (1, 2, 'enfermero', NULL),
    (2, 1, 'enfermero', NULL),
    (2, 2, 'enfermero', NULL),
    (3, 1, 'medico',    NULL),
    (3, 2, 'medico',    NULL);

INSERT INTO Dispositivo (numSerie, tipo, idAdulto) VALUES
    ('B81F3F2CA220', 'dot', 1),
    ('B81F3F2C9240', 'hub', 1),
    ('AAAAAAAA0001', 'hub', 2),
    ('AAAAAAAA0002', 'dot', 2);

INSERT INTO Sensor (numSerie, numSensor, tipo) VALUES
    ('B81F3F2CA220', 1, 'TMP117'),
    ('B81F3F2CA220', 2, 'MPU6050'),
    ('B81F3F2C9240', 1, 'MAX30102'),
    ('AAAAAAAA0001', 1, 'MAX30102'),
    ('AAAAAAAA0002', 1, 'TMP117'),
    ('AAAAAAAA0002', 2, 'MPU6050');
