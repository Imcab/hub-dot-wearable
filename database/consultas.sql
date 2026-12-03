-- Hub and dot 2026
-- Imad Jared Cabrera Trejo
-- Melissa Moreno Franca
--
-- Consultas a la base de datos ProyectoIoT. Se corren una por una en phpMyAdmin (pestaña SQL).
-- Son las mismas que usa el dashboard (database/php/api_historico.php, tarjetas C1 ... C10).
-- Cambia @adulto para ver a la otra persona: 1 = Maria (placas reales), 2 = Jose (semana de datos).
-- Limites urgentes = database/php/umbrales.php: SpO2 < 90 %, temperatura fuera de 35-38 C
-- (pulso fuera de 50-120 lpm). Son los mismos con los que tools/servicio_alertas.py avisa.

USE ProyectoIoT;
SET @adulto = 2;

-- 1. Ultima lectura de cada sensor de un adulto (SpO2, temperatura y aceleracion)
--    Justificacion: muestra en tiempo real como esta la persona en el dashboard.
(SELECT 'SpO2 (%)' AS sensor, spo2 AS valor, bpm AS pulso, fecha, hora FROM LecturaOxi
 WHERE idAdulto = @adulto ORDER BY fecha DESC, hora DESC LIMIT 1)
UNION ALL
(SELECT 'Temperatura (C)', tempC, NULL, fecha, hora FROM LecturaTemp
 WHERE idAdulto = @adulto ORDER BY fecha DESC, hora DESC LIMIT 1)
UNION ALL
(SELECT 'Aceleracion pico (g)', picoG, NULL, fecha, hora FROM LecturaMov
 WHERE idAdulto = @adulto ORDER BY fecha DESC, hora DESC LIMIT 1);

-- 2. Historial de SpO2, temperatura o aceleracion de un adulto en un rango de fechas
--    Justificacion: alimenta las graficas de evolucion que se ven desde la terminal remota.
SELECT fecha, hora, spo2, bpm FROM LecturaOxi
WHERE idAdulto = @adulto AND fecha BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE()
ORDER BY fecha, hora;

SELECT fecha, hora, tempC FROM LecturaTemp
WHERE idAdulto = @adulto AND fecha BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE()
ORDER BY fecha, hora;

SELECT fecha, hora, picoG FROM LecturaMov
WHERE idAdulto = @adulto AND fecha BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE()
ORDER BY fecha, hora;

-- 3. Promedio diario de SpO2 y de temperatura durante la ultima semana
--    Justificacion: muestra la tendencia y permite detectar un deterioro gradual.
SELECT d.fecha,
       (SELECT ROUND(AVG(spo2), 1) FROM LecturaOxi WHERE idAdulto = @adulto AND fecha = d.fecha) AS spo2_promedio,
       (SELECT ROUND(AVG(tempC), 2) FROM LecturaTemp WHERE idAdulto = @adulto AND fecha = d.fecha) AS temp_promedio
FROM (WITH RECURSIVE n (i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 6)
      SELECT CURDATE() - INTERVAL i DAY AS fecha FROM n) d
ORDER BY d.fecha;

-- 4. SpO2 minima y temperatura maxima y minima del dia, con la hora en que ocurrieron
--    Justificacion: identifica el peor momento del dia y da un dato concreto para el medico.
(SELECT 'SpO2 minima' AS dato, spo2 AS valor, hora FROM LecturaOxi
 WHERE idAdulto = @adulto AND fecha = CURDATE() ORDER BY spo2, hora LIMIT 1)
UNION ALL
(SELECT 'Temperatura maxima', tempC, hora FROM LecturaTemp
 WHERE idAdulto = @adulto AND fecha = CURDATE() ORDER BY tempC DESC, hora LIMIT 1)
UNION ALL
(SELECT 'Temperatura minima', tempC, hora FROM LecturaTemp
 WHERE idAdulto = @adulto AND fecha = CURDATE() ORDER BY tempC, hora LIMIT 1);

-- 5. Lecturas fuera de rango en un periodo (SpO2 < 90 % o temperatura fuera de 35 a 38 C)
--    y la alerta que genero cada una (del mismo tipo, entre 10 min antes y 2 min despues:
--    el aviso sale a los 15 s y se repite cada 10 min mientras siga fuera de rango)
--    Justificacion: permite revisar cuantas veces salio de lo normal y comprobar que cada
--    episodio genero su alerta.
SELECT x.fecha, x.hora, x.tipo, x.valor,
       (SELECT al.hora FROM Alerta al
        WHERE al.idAdulto = x.idAdulto AND al.tipo = x.tipo
          AND TIMESTAMP(al.fecha, al.hora) BETWEEN TIMESTAMP(x.fecha, x.hora) - INTERVAL 10 MINUTE
                                               AND TIMESTAMP(x.fecha, x.hora) + INTERVAL 2 MINUTE
        LIMIT 1) AS alerta_generada
FROM (SELECT idAdulto, fecha, hora, 'spo2_baja' AS tipo, spo2 AS valor FROM LecturaOxi
      WHERE idAdulto = @adulto AND spo2 < 90
      UNION ALL
      SELECT idAdulto, fecha, hora, IF(tempC < 35, 'temp_baja', 'temp_alta'), tempC FROM LecturaTemp
      WHERE idAdulto = @adulto AND (tempC < 35 OR tempC > 38)) x
WHERE x.fecha BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE()
ORDER BY x.fecha DESC, x.hora DESC;

-- 6. Alertas mas recientes de un adulto, con tipo, valor y hora
--    Justificacion: es el panel de alarmas del dashboard, indica que paso y cuando.
SELECT tipo, valorDetectado, fecha, hora FROM Alerta
WHERE idAdulto = @adulto
ORDER BY fecha DESC, hora DESC
LIMIT 15;

-- 7. Numero de alertas por tipo en el ultimo mes
--    Justificacion: muestra que problema se repite mas.
SELECT tipo, COUNT(*) AS alertas FROM Alerta
WHERE idAdulto = @adulto AND fecha >= CURDATE() - INTERVAL 30 DAY
GROUP BY tipo
ORDER BY alertas DESC;

-- 8. Picos de aceleracion de las ultimas 24 horas (mayores a 2 g) y si fueron caida
--    Justificacion: ayuda a confirmar posibles caidas.
--    (Ya no se muestra en el dashboard: alli solo queda la lista de caidas. Se puede correr aqui.)
SELECT m.fecha, m.hora, m.picoG,
       IF(a.tipo IS NULL, 'golpe sin caida', 'CAIDA') AS resultado
FROM LecturaMov m
LEFT JOIN Alerta a ON a.idAdulto = m.idAdulto AND a.tipo = 'caida' AND a.fecha = m.fecha AND a.hora = m.hora
WHERE m.idAdulto = @adulto AND TIMESTAMP(m.fecha, m.hora) >= NOW() - INTERVAL 24 HOUR AND m.picoG >= 2
ORDER BY m.picoG DESC;

-- 9. Sensores de un adulto que no han enviado datos en los ultimos 5 minutos (NULL = nunca han enviado)
--    Justificacion: detecta si el dispositivo dejo de transmitir, se apago o se desconecto.
SELECT s.numSerie, s.numSensor, s.tipo, CONCAT_WS(' ', a.nombre, a.apPaterno) AS adulto, u.ultima,
       TIMESTAMPDIFF(MINUTE, u.ultima, NOW()) AS minutos_sin_datos
FROM Sensor s
JOIN Dispositivo d ON d.numSerie = s.numSerie
LEFT JOIN AdultoMayor a ON a.idAdulto = d.idAdulto
LEFT JOIN (SELECT numSerie, numSensor, MAX(TIMESTAMP(fecha, hora)) AS ultima FROM LecturaOxi GROUP BY numSerie, numSensor
           UNION ALL
           SELECT numSerie, numSensor, MAX(TIMESTAMP(fecha, hora)) FROM LecturaTemp GROUP BY numSerie, numSensor
           UNION ALL
           SELECT numSerie, numSensor, MAX(TIMESTAMP(fecha, hora)) FROM LecturaMov GROUP BY numSerie, numSensor
          ) u ON u.numSerie = s.numSerie AND u.numSensor = s.numSensor
WHERE d.idAdulto = @adulto AND (u.ultima IS NULL OR u.ultima < NOW() - INTERVAL 5 MINUTE)
ORDER BY u.ultima;

-- 10. Cuidadores de un adulto que reciben notificaciones, con sus telefonos
--     Justificacion: indica a quien enviar el aviso cuando se genera una alerta.
SELECT CONCAT_WS(' ', c.nombre, c.apPaterno, c.apMaterno) AS cuidador, cu.rol, cu.parentesco,
       GROUP_CONCAT(t.telefono SEPARATOR ', ') AS telefonos
FROM Cuida cu
JOIN Cuidador c ON c.idCuidador = cu.idCuidador
JOIN TelefonosCuidador t ON t.idCuidador = c.idCuidador
WHERE cu.idAdulto = @adulto AND c.recibeNotif = TRUE
GROUP BY c.idCuidador, cu.rol, cu.parentesco;
