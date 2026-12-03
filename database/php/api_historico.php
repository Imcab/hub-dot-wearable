<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Datos de la pestaña Historial del dashboard, en JSON. Trae las consultas del reporte
// (database/consultas.sql), cada una en su propia llave (c1 ... c10; la 8, picos de aceleracion,
// se quito del dashboard y solo esta en consultas.sql):
//   GET api_historico.php?adulto=2&desde=2026-11-25&hasta=2026-12-02
// Sin parametros: el primer adulto y los ultimos 7 dias. Solo lee, nunca escribe.

require __DIR__ . '/conexion.php';
require __DIR__ . '/umbrales.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$db = conectar();

function filas(mysqli $db, string $sql, array $params = []): array
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

function fechaValida(?string $f, string $porDefecto): string
{
    return ($f !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) ? $f : $porDefecto;
}

$num = fn($v) => $v === null ? null : (float)$v;

$adultos = filas($db, "SELECT idAdulto, CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre
                       FROM AdultoMayor ORDER BY nombre");
// Sin adulto en la URL: el que mas lecturas tiene en la ultima semana (si nadie, el primero)
$masDatos = $db->query("SELECT idAdulto FROM LecturaOxi WHERE fecha >= CURDATE() - INTERVAL 7 DAY AND idAdulto IS NOT NULL
                        GROUP BY idAdulto ORDER BY COUNT(*) DESC LIMIT 1")->fetch_row();
$idAdulto = (int)($_GET['adulto'] ?? ($masDatos[0] ?? ($adultos[0]['idAdulto'] ?? 0)));
// "Hoy" segun el reloj de MySQL, el mismo con el que se guardan las lecturas
[$hoy, $hace7, $ahora] = $db->query('SELECT CURDATE(), CURDATE() - INTERVAL 7 DAY, NOW()')->fetch_row();
$hasta = fechaValida($_GET['hasta'] ?? null, $hoy);
$desde = fechaValida($_GET['desde'] ?? null, $hace7);
if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
$dias = (strtotime($hasta) - strtotime($desde)) / 86400 + 1;

$adulto = filas($db, "SELECT idAdulto, CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre, fechaNac,
                             TIMESTAMPDIFF(YEAR, fechaNac, CURDATE()) AS edad
                      FROM AdultoMayor WHERE idAdulto = ?", [$idAdulto])[0] ?? null;

$dispositivos = filas($db, "SELECT d.numSerie, d.tipo, GROUP_CONCAT(s.tipo ORDER BY s.numSensor SEPARATOR ', ') AS sensores
                            FROM Dispositivo d LEFT JOIN Sensor s ON s.numSerie = d.numSerie
                            WHERE d.idAdulto = ? GROUP BY d.numSerie, d.tipo", [$idAdulto]);

// ---- Consulta 1: ultima lectura de cada sensor del adulto
$c1 = [
    'oxi' => filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, spo2, bpm FROM LecturaOxi
                         WHERE idAdulto = ? ORDER BY fecha DESC, hora DESC LIMIT 1", [$idAdulto])[0] ?? null,
    'temp' => filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, tempC FROM LecturaTemp
                          WHERE idAdulto = ? ORDER BY fecha DESC, hora DESC LIMIT 1", [$idAdulto])[0] ?? null,
    'mov' => filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, picoG FROM LecturaMov
                         WHERE idAdulto = ? ORDER BY fecha DESC, hora DESC LIMIT 1", [$idAdulto])[0] ?? null,
];

// ---- Consulta 2: historial en el rango. Mas de 2 dias: promedio cada 5 o 15 min
// para que la grafica no cargue decenas de miles de puntos. Las lecturas exactas fuera de rango
// estan en la consulta 5
$cubo = $dias <= 2 ? 0 : ($dias <= 8 ? 300 : 900);
$tiempo = $cubo ? "FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(TIMESTAMP(fecha, hora)) / $cubo) * $cubo)" : "TIMESTAMP(fecha, hora)";
$grupo = $cubo ? 'GROUP BY 1' : '';
$agg = fn($f, $col) => $cubo ? "$f($col)" : $col;
$serie = fn($tabla, $exprs) => filas($db, "SELECT DATE_FORMAT($tiempo, '%Y-%m-%dT%H:%i:%s') AS t, $exprs FROM $tabla
                                           WHERE idAdulto = ? AND fecha BETWEEN ? AND ? $grupo ORDER BY 1",
                                     [$idAdulto, $desde, $hasta]);
$oxi = $serie('LecturaOxi', $agg('AVG', 'spo2') . ' AS spo2, ' . $agg('AVG', 'bpm') . ' AS bpm');
$temp = $serie('LecturaTemp', $agg('AVG', 'tempC') . ' AS tempC');
$conteo = filas($db, "SELECT (SELECT COUNT(*) FROM LecturaOxi WHERE idAdulto = ? AND fecha BETWEEN ? AND ?) AS oxi,
                             (SELECT COUNT(*) FROM LecturaTemp WHERE idAdulto = ? AND fecha BETWEEN ? AND ?) AS temp,
                             (SELECT COUNT(*) FROM LecturaMov WHERE idAdulto = ? AND fecha BETWEEN ? AND ?) AS mov",
                  [$idAdulto, $desde, $hasta, $idAdulto, $desde, $hasta, $idAdulto, $desde, $hasta])[0];
$prom = filas($db, "SELECT (SELECT AVG(spo2) FROM LecturaOxi WHERE idAdulto = ? AND fecha BETWEEN ? AND ?) AS spo2,
                           (SELECT AVG(bpm) FROM LecturaOxi WHERE idAdulto = ? AND fecha BETWEEN ? AND ?) AS bpm,
                           (SELECT AVG(tempC) FROM LecturaTemp WHERE idAdulto = ? AND fecha BETWEEN ? AND ?) AS temp",
                [$idAdulto, $desde, $hasta, $idAdulto, $desde, $hasta, $idAdulto, $desde, $hasta])[0];

// ---- Consulta 3: promedio diario de SpO2 y temperatura, los 7 dias que terminan en "hasta"
$c3 = filas($db, "SELECT d.fecha,
                         (SELECT ROUND(AVG(spo2), 1) FROM LecturaOxi WHERE idAdulto = ? AND fecha = d.fecha) AS spo2,
                         (SELECT ROUND(AVG(tempC), 2) FROM LecturaTemp WHERE idAdulto = ? AND fecha = d.fecha) AS temp
                  FROM (WITH RECURSIVE n (i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 6)
                        SELECT ? - INTERVAL i DAY AS fecha FROM n) d
                  ORDER BY d.fecha", [$idAdulto, $idAdulto, $hasta]);

// ---- Consulta 4: SpO2 minima y temperatura maxima y minima del dia "hasta", con su hora
$extremo = fn($tabla, $col, $orden) => filas($db, "SELECT $col AS v, TIME_FORMAT(hora, '%H:%i') AS hora FROM $tabla
                                                   WHERE idAdulto = ? AND fecha = ? ORDER BY $col $orden, hora LIMIT 1",
                                             [$idAdulto, $hasta])[0] ?? null;
$c4 = ['fecha' => $hasta, 'spo2Min' => $extremo('LecturaOxi', 'spo2', 'ASC'),
       'tempMax' => $extremo('LecturaTemp', 'tempC', 'DESC'), 'tempMin' => $extremo('LecturaTemp', 'tempC', 'ASC')];

// ---- Consulta 5: lecturas fuera de rango en el periodo y la alerta que genero cada una. Una
// alerta cuenta si es del mismo tipo y se genero entre 10 min antes (el aviso se repite cada
// 10 min mientras siga fuera de rango) y 2 min despues de la lectura
$alertaDe = "(SELECT TIME_FORMAT(al.hora, '%H:%i:%s') FROM Alerta al
              WHERE al.idAdulto = x.idAdulto AND al.tipo = x.tipo
                AND TIMESTAMP(al.fecha, al.hora) BETWEEN TIMESTAMP(x.fecha, x.hora) - INTERVAL 10 MINUTE
                                                     AND TIMESTAMP(x.fecha, x.hora) + INTERVAL 2 MINUTE
              ORDER BY ABS(TIMESTAMPDIFF(SECOND, TIMESTAMP(al.fecha, al.hora), TIMESTAMP(x.fecha, x.hora))) LIMIT 1)";
$c5 = filas($db, "SELECT CONCAT(x.fecha, 'T', x.hora) AS t, x.tipo, x.valor, $alertaDe AS alerta
                  FROM (SELECT idAdulto, fecha, hora, 'spo2_baja' AS tipo, spo2 AS valor FROM LecturaOxi
                        WHERE idAdulto = ? AND fecha BETWEEN ? AND ? AND spo2 < ?
                        UNION ALL
                        SELECT idAdulto, fecha, hora, IF(bpm < ?, 'pulso_bajo', 'pulso_alto'), bpm FROM LecturaOxi
                        WHERE idAdulto = ? AND fecha BETWEEN ? AND ? AND (bpm < ? OR bpm > ?)
                        UNION ALL
                        SELECT idAdulto, fecha, hora, IF(tempC < ?, 'temp_baja', 'temp_alta'), tempC FROM LecturaTemp
                        WHERE idAdulto = ? AND fecha BETWEEN ? AND ? AND (tempC < ? OR tempC > ?)) x
                  ORDER BY x.fecha DESC, x.hora DESC
                  LIMIT 500",
            [$idAdulto, $desde, $hasta, U_SPO2_MIN,
             U_BPM_MIN, $idAdulto, $desde, $hasta, U_BPM_MIN, U_BPM_MAX,
             U_TEMP_MIN, $idAdulto, $desde, $hasta, U_TEMP_MIN, U_TEMP_MAX]);

// ---- Consulta 6: alertas mas recientes del adulto
$c6 = filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, tipo, valorDetectado AS valor FROM Alerta
                  WHERE idAdulto = ? ORDER BY fecha DESC, hora DESC LIMIT 15", [$idAdulto]);

// ---- Consulta 7: alertas por tipo en el ultimo mes
$c7 = filas($db, "SELECT tipo, COUNT(*) AS n FROM Alerta
                  WHERE idAdulto = ? AND fecha >= CURDATE() - INTERVAL 30 DAY
                  GROUP BY tipo ORDER BY n DESC", [$idAdulto]);

// Caidas del periodo (sus alertas; el pico es el valorDetectado)
$caidas = filas($db, "SELECT CONCAT(a.fecha, 'T', a.hora) AS t, a.valorDetectado AS pico
                      FROM Alerta a
                      WHERE a.idAdulto = ? AND a.tipo = 'caida' AND a.fecha BETWEEN ? AND ?
                      ORDER BY a.fecha DESC, a.hora DESC", [$idAdulto, $desde, $hasta]);

// ---- Consulta 9: sensores del adulto y hace cuanto mandaron su ultima lectura
$c9 = filas($db, "SELECT s.numSerie, s.numSensor, s.tipo, d.tipo AS placa, d.idAdulto,
                         CONCAT_WS(' ', a.nombre, a.apPaterno) AS adulto,
                         DATE_FORMAT(u.ultima, '%Y-%m-%dT%H:%i:%s') AS ultima,
                         TIMESTAMPDIFF(MINUTE, u.ultima, NOW()) AS minutos
                  FROM Sensor s
                  JOIN Dispositivo d ON d.numSerie = s.numSerie
                  LEFT JOIN AdultoMayor a ON a.idAdulto = d.idAdulto
                  LEFT JOIN (SELECT numSerie, numSensor, MAX(TIMESTAMP(fecha, hora)) AS ultima FROM LecturaOxi GROUP BY numSerie, numSensor
                             UNION ALL
                             SELECT numSerie, numSensor, MAX(TIMESTAMP(fecha, hora)) FROM LecturaTemp GROUP BY numSerie, numSensor
                             UNION ALL
                             SELECT numSerie, numSensor, MAX(TIMESTAMP(fecha, hora)) FROM LecturaMov GROUP BY numSerie, numSensor
                            ) u ON u.numSerie = s.numSerie AND u.numSensor = s.numSensor
                  WHERE d.idAdulto = ?
                  ORDER BY s.numSerie, s.numSensor", [$idAdulto]);

// ---- Consulta 10: cuidadores del adulto (los que reciben avisos, con sus telefonos)
$c10 = filas($db, "SELECT CONCAT_WS(' ', c.nombre, c.apPaterno, c.apMaterno) AS nombre, cu.rol, cu.parentesco,
                          c.recibeNotif, GROUP_CONCAT(t.telefono ORDER BY t.telefono SEPARATOR ', ') AS telefonos
                   FROM Cuida cu
                   JOIN Cuidador c ON c.idCuidador = cu.idCuidador
                   LEFT JOIN TelefonosCuidador t ON t.idCuidador = c.idCuidador
                   WHERE cu.idAdulto = ?
                   GROUP BY c.idCuidador, cu.rol, cu.parentesco
                   ORDER BY c.recibeNotif DESC, cu.rol, nombre", [$idAdulto]);

echo json_encode([
    'adultos' => array_map(fn($a) => ['id' => (int)$a['idAdulto'], 'nombre' => $a['nombre']], $adultos),
    'adulto' => $adulto === null ? null : [
        'id' => (int)$adulto['idAdulto'], 'nombre' => $adulto['nombre'],
        'fechaNac' => $adulto['fechaNac'], 'edad' => (int)$adulto['edad'],
    ],
    'rango' => ['desde' => $desde, 'hasta' => $hasta, 'hoy' => $hoy, 'ahora' => str_replace(' ', 'T', $ahora), 'cubo' => $cubo],
    'umbrales' => UMBRALES,
    'dispositivos' => $dispositivos,
    'c1' => [
        'oxi' => $c1['oxi'] ? ['t' => $c1['oxi']['t'], 'spo2' => (int)$c1['oxi']['spo2'], 'bpm' => $num($c1['oxi']['bpm'])] : null,
        'temp' => $c1['temp'] ? ['t' => $c1['temp']['t'], 'tempC' => (float)$c1['temp']['tempC']] : null,
        'mov' => $c1['mov'] ? ['t' => $c1['mov']['t'], 'picoG' => (float)$c1['mov']['picoG']] : null,
    ],
    // Series [t, valor]: t = 'YYYY-MM-DDTHH:MM:SS' en la hora local de MySQL
    'spo2' => array_map(fn($r) => [$r['t'], round((float)$r['spo2'], 1)], $oxi),
    'bpm' => array_values(array_map(fn($r) => [$r['t'], round((float)$r['bpm'])], array_filter($oxi, fn($r) => $r['bpm'] !== null))),
    'temp' => array_map(fn($r) => [$r['t'], round((float)$r['tempC'], 2)], $temp),
    'conteo' => array_map('intval', $conteo),
    'promedio' => ['spo2' => $num($prom['spo2']), 'bpm' => $num($prom['bpm']), 'temp' => $num($prom['temp'])],
    'c3' => array_map(fn($r) => ['fecha' => $r['fecha'], 'spo2' => $num($r['spo2']), 'temp' => $num($r['temp'])], $c3),
    'c4' => [
        'fecha' => $c4['fecha'],
        'spo2Min' => $c4['spo2Min'] ? ['v' => (int)$c4['spo2Min']['v'], 'hora' => $c4['spo2Min']['hora']] : null,
        'tempMax' => $c4['tempMax'] ? ['v' => (float)$c4['tempMax']['v'], 'hora' => $c4['tempMax']['hora']] : null,
        'tempMin' => $c4['tempMin'] ? ['v' => (float)$c4['tempMin']['v'], 'hora' => $c4['tempMin']['hora']] : null,
    ],
    'c5' => array_map(fn($r) => ['t' => $r['t'], 'tipo' => $r['tipo'], 'valor' => (float)$r['valor'], 'alerta' => $r['alerta']], $c5),
    'c6' => array_map(fn($r) => ['t' => $r['t'], 'tipo' => $r['tipo'], 'valor' => $num($r['valor'])], $c6),
    'c7' => array_map(fn($r) => ['tipo' => $r['tipo'], 'n' => (int)$r['n']], $c7),
    'caidas' => array_map(fn($c) => [
        't' => $c['t'], 'pico' => $num($c['pico']),
    ], $caidas),
    'c9' => array_map(fn($r) => [
        'serie' => $r['numSerie'], 'numSensor' => (int)$r['numSensor'], 'tipo' => $r['tipo'], 'placa' => $r['placa'],
        'idAdulto' => $r['idAdulto'] === null ? null : (int)$r['idAdulto'], 'adulto' => $r['adulto'],
        'ultima' => $r['ultima'], 'minutos' => $r['minutos'] === null ? null : (int)$r['minutos'],
    ], $c9),
    'c10' => array_map(fn($c) => $c + ['recibeNotif' => (bool)$c['recibeNotif']], $c10),
], JSON_UNESCAPED_UNICODE);
