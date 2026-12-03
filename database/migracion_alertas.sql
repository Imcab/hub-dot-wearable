-- Hub and dot 2026
-- Pone al dia una base ProyectoIoT ya creada, SIN borrar datos (esquema.sql ya trae todo esto).
-- Correr una vez en phpMyAdmin o con:  mysql -u root < migracion_alertas.sql
--   1. Tipos de alerta de signos vitales (spo2_baja, pulso_bajo, ...)
--   2. LecturaMov guarda el pico de aceleracion de cada minuto (picoG); se quitan acelX, acelY, acelZ
--      (el dot no manda los ejes, siempre quedaban en NULL)

USE ProyectoIoT;

ALTER TABLE Alerta DROP CONSTRAINT chk_alerta_tipo;
ALTER TABLE Alerta ADD CONSTRAINT chk_alerta_tipo CHECK (tipo IN ('caida', 'spo2_baja', 'pulso_bajo',
                                                                  'pulso_alto', 'temp_baja', 'temp_alta'));

ALTER TABLE LecturaMov
    ADD COLUMN IF NOT EXISTS picoG DECIMAL(5,2) NOT NULL DEFAULT 1.00 AFTER idAdulto,
    DROP COLUMN IF EXISTS acelX,
    DROP COLUMN IF EXISTS acelY,
    DROP COLUMN IF EXISTS acelZ;
-- Las caidas viejas: su pico esta en la Alerta de la misma fecha y hora
UPDATE LecturaMov m JOIN Alerta a ON a.idAdulto = m.idAdulto AND a.fecha = m.fecha AND a.hora = m.hora
                                   AND a.tipo = 'caida'
SET m.picoG = a.valorDetectado;
ALTER TABLE LecturaMov ALTER COLUMN picoG DROP DEFAULT;
