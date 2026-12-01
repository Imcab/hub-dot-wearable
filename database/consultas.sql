-- Hub and dot 2026
-- Imad Jared Cabrera Trejo
-- Melissa Moreno Franca
--
-- Consultas a la base de datos ProyectoIoT (reporte, inciso iv). Se pueden correr una por una
-- en phpMyAdmin (pestaña SQL). Rangos normales = components/net/include/vital_ranges.hpp:
-- SpO2 >= 95 %, pulso 60-100 lpm, temperatura axilar 35.5-37.5 C.

USE ProyectoIoT;

-- 1. Ficha de cada adulto: edad, placas que trae puestas y cuantos cuidadores tiene
SELECT a.idAdulto,
       CONCAT_WS(' ', a.nombre, a.apPaterno, a.apMaterno) AS adulto,
       TIMESTAMPDIFF(YEAR, a.fechaNac, CURDATE()) AS edad,
       (SELECT GROUP_CONCAT(CONCAT(d.tipo, ' ', d.numSerie) SEPARATOR ', ')
          FROM Dispositivo d WHERE d.idAdulto = a.idAdulto) AS placas,
       (SELECT COUNT(*) FROM Cuida c WHERE c.idAdulto = a.idAdulto) AS cuidadores
FROM AdultoMayor a
ORDER BY a.idAdulto;

-- 2. Cuidadores de un adulto con su rol, parentesco y telefonos (a quien avisar)
SELECT CONCAT_WS(' ', cu.nombre, cu.apPaterno, cu.apMaterno) AS cuidador,
       c.rol, c.parentesco, cu.recibeNotif,
       GROUP_CONCAT(t.telefono SEPARATOR ', ') AS telefonos
FROM Cuida c
JOIN Cuidador cu ON cu.idCuidador = c.idCuidador
LEFT JOIN TelefonosCuidador t ON t.idCuidador = cu.idCuidador
WHERE c.idAdulto = 1
GROUP BY cu.idCuidador, c.rol, c.parentesco, cu.recibeNotif;

-- 3. Cuidadores que tienen mas de un adulto a su cargo
SELECT CONCAT_WS(' ', cu.nombre, cu.apPaterno) AS cuidador,
       COUNT(*) AS adultos,
       GROUP_CONCAT(CONCAT(a.nombre, ' (', c.rol, ')') SEPARATOR ', ') AS a_cargo
FROM Cuida c
JOIN Cuidador cu ON cu.idCuidador = c.idCuidador
JOIN AdultoMayor a ON a.idAdulto = c.idAdulto
GROUP BY cu.idCuidador
HAVING COUNT(*) > 1;

-- 4. Inventario: placas sin asignar y adultos sin placa
SELECT 'Placa sin asignar' AS situacion, CONCAT(d.tipo, ' ', d.numSerie) AS detalle
FROM Dispositivo d WHERE d.idAdulto IS NULL
UNION ALL
SELECT 'Adulto sin placa', CONCAT_WS(' ', a.nombre, a.apPaterno)
FROM AdultoMayor a
WHERE NOT EXISTS (SELECT 1 FROM Dispositivo d WHERE d.idAdulto = a.idAdulto);

-- 5. Historial de oxigenacion y pulso de un adulto en un rango de fechas
SELECT fecha, hora, spo2, bpm
FROM LecturaOxi
WHERE idAdulto = 1 AND fecha BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE()
ORDER BY fecha, hora;

-- 6. Promedio, minimo y maximo por dia de cada signo vital (un adulto)
SELECT o.fecha,
       ROUND(AVG(o.spo2), 1) AS spo2_prom, MIN(o.spo2) AS spo2_min,
       ROUND(AVG(o.bpm)) AS bpm_prom, MIN(o.bpm) AS bpm_min, MAX(o.bpm) AS bpm_max,
       t.temp_prom, t.temp_max
FROM LecturaOxi o
LEFT JOIN (SELECT fecha, ROUND(AVG(tempC), 2) AS temp_prom, MAX(tempC) AS temp_max
           FROM LecturaTemp WHERE idAdulto = 1 GROUP BY fecha) t ON t.fecha = o.fecha
WHERE o.idAdulto = 1
GROUP BY o.fecha
ORDER BY o.fecha;

-- 7. Lecturas fuera de rango (todas las variables juntas), de la mas reciente a la mas vieja
SELECT a.nombre AS adulto, x.fecha, x.hora, x.variable, x.valor
FROM (
    SELECT idAdulto, fecha, hora, 'SpO2 (%)' AS variable, spo2 AS valor
    FROM LecturaOxi WHERE spo2 < 95
    UNION ALL
    SELECT idAdulto, fecha, hora, 'Pulso (lpm)', bpm
    FROM LecturaOxi WHERE bpm < 60 OR bpm > 100
    UNION ALL
    SELECT idAdulto, fecha, hora, 'Temperatura (C)', tempC
    FROM LecturaTemp WHERE tempC < 35.5 OR tempC > 37.5
) x
JOIN AdultoMayor a ON a.idAdulto = x.idAdulto
ORDER BY x.fecha DESC, x.hora DESC;

-- 8. Caidas con la postura despues del impacto (Alerta + LecturaMov, misma fecha y hora)
SELECT CONCAT_WS(' ', a.nombre, a.apPaterno) AS adulto, al.fecha, al.hora,
       al.valorDetectado AS pico_g, m.acelX, m.acelY, m.acelZ, m.numSerie AS placa
FROM Alerta al
JOIN AdultoMayor a ON a.idAdulto = al.idAdulto
LEFT JOIN LecturaMov m ON m.idAdulto = al.idAdulto AND m.fecha = al.fecha AND m.hora = al.hora
WHERE al.tipo = 'caida'
ORDER BY al.fecha DESC, al.hora DESC;

-- 9. Ante una caida: telefonos de los cuidadores que reciben notificaciones
SELECT al.fecha, al.hora, a.nombre AS adulto,
       CONCAT_WS(' ', cu.nombre, cu.apPaterno) AS avisar_a, c.rol, t.telefono
FROM Alerta al
JOIN AdultoMayor a ON a.idAdulto = al.idAdulto
JOIN Cuida c ON c.idAdulto = al.idAdulto
JOIN Cuidador cu ON cu.idCuidador = c.idCuidador AND cu.recibeNotif = TRUE
JOIN TelefonosCuidador t ON t.idCuidador = cu.idCuidador
WHERE al.tipo = 'caida'
ORDER BY al.fecha DESC, al.hora DESC, c.rol;

-- 10. Ultima lectura de cada placa (para saber si sigue mandando datos)
-- (NULL = nunca ha mandado una lectura)
SELECT d.numSerie, d.tipo, a.nombre AS adulto, MAX(u.momento) AS ultima_lectura
FROM Dispositivo d
LEFT JOIN AdultoMayor a ON a.idAdulto = d.idAdulto
LEFT JOIN (SELECT numSerie, TIMESTAMP(fecha, hora) AS momento FROM LecturaOxi
           UNION ALL
           SELECT numSerie, TIMESTAMP(fecha, hora) FROM LecturaTemp
           UNION ALL
           SELECT numSerie, TIMESTAMP(fecha, hora) FROM LecturaMov) u ON u.numSerie = d.numSerie
GROUP BY d.numSerie, d.tipo, a.nombre
ORDER BY ultima_lectura DESC;

-- 11. Cuantas lecturas guarda cada sensor por dia (comprueba la frecuencia de envio)
SELECT 'LecturaOxi' AS tabla, numSerie, numSensor, fecha, COUNT(*) AS lecturas FROM LecturaOxi GROUP BY numSerie, numSensor, fecha
UNION ALL
SELECT 'LecturaTemp', numSerie, numSensor, fecha, COUNT(*) FROM LecturaTemp GROUP BY numSerie, numSensor, fecha
UNION ALL
SELECT 'LecturaMov', numSerie, numSensor, fecha, COUNT(*) FROM LecturaMov GROUP BY numSerie, numSensor, fecha
ORDER BY fecha DESC, tabla;
