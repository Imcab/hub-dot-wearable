-- Hub and dot 2026
-- Datos de DEMOSTRACION (opcional) para probar historico.php y tomar capturas del reporte.
-- Importar DESPUES de esquema.sql. Para quitarlos, vuelve a importar esquema.sql.
--
-- Genera los ultimos 3 dias, una lectura cada 10 min, para Maria (1) y Jose (2), con algunas
-- lecturas fuera de rango y dos caidas. Las lecturas reales llegan cada 15 s (SpO2) y 30 s (temp).

USE ProyectoIoT;

-- Una fila por cada 10 min de los ultimos 3 dias (432 instantes)
CREATE TEMPORARY TABLE Instantes (t DATETIME PRIMARY KEY, i INT);
INSERT INTO Instantes (t, i)
WITH RECURSIVE n (i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 431)
SELECT DATE_FORMAT(NOW() - INTERVAL 3 DAY, '%Y-%m-%d %H:%i:00') + INTERVAL (i * 10) MINUTE, i FROM n;

-- Maria: SpO2 ~97 con una baja a ~92 el dia de ayer por la tarde; pulso ~74, se acelera en la baja
INSERT INTO LecturaOxi (numSerie, numSensor, fecha, hora, idAdulto, spo2, bpm)
SELECT 'B81F3F2C9240', 1, DATE(t), TIME(t), 1,
       ROUND(97 + 1.2 * SIN(i / 7) - IF(i BETWEEN 230 AND 245, 5, 0)),
       IF(i % 9 = 0, NULL, ROUND(74 + 6 * SIN(i / 11) + IF(i BETWEEN 230 AND 245, 32, 0)))
FROM Instantes;

-- Maria: temperatura axilar ~36.4, con un pico de fiebre (37.9) la noche anterior
INSERT INTO LecturaTemp (numSerie, numSensor, fecha, hora, idAdulto, tempC)
SELECT 'B81F3F2CA220', 1, DATE(t), TIME(t) + INTERVAL 30 SECOND, 1,
       ROUND(36.4 + 0.25 * SIN(i / 18) + IF(i BETWEEN 300 AND 330, 1.5 * SIN((i - 300) / 30 * PI()), 0), 2)
FROM Instantes;

-- Jose: valores normales, un poco mas bajos
INSERT INTO LecturaOxi (numSerie, numSensor, fecha, hora, idAdulto, spo2, bpm)
SELECT 'AAAAAAAA0001', 1, DATE(t), TIME(t), 2, ROUND(96 + SIN(i / 5)), ROUND(68 + 5 * SIN(i / 13))
FROM Instantes;

INSERT INTO LecturaTemp (numSerie, numSensor, fecha, hora, idAdulto, tempC)
SELECT 'AAAAAAAA0002', 1, DATE(t), TIME(t) + INTERVAL 30 SECOND, 2, ROUND(36.1 + 0.2 * SIN(i / 15), 2)
FROM Instantes;

-- Dos caidas de Maria: la Alerta y la postura despues del impacto con la misma fecha y hora
INSERT INTO LecturaMov (numSerie, numSensor, fecha, hora, idAdulto, acelX, acelY, acelZ)
SELECT 'B81F3F2CA220', 2, DATE(t), TIME(t) + INTERVAL 17 SECOND, 1, ax, ay, az
FROM (SELECT t, 0.120 AS ax, -0.980 AS ay, 0.040 AS az FROM Instantes WHERE i = 238
      UNION ALL
      SELECT t, 0.910, 0.150, -0.310 FROM Instantes WHERE i = 402) c;

INSERT INTO Alerta (idAdulto, tipo, fecha, hora, valorDetectado)
SELECT 1, 'caida', DATE(t), TIME(t) + INTERVAL 17 SECOND, pico
FROM (SELECT t, 3.45 AS pico FROM Instantes WHERE i = 238
      UNION ALL
      SELECT t, 2.87 FROM Instantes WHERE i = 402) c;

DROP TEMPORARY TABLE Instantes;
