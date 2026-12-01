<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Los mismos datos de historico.php, pero en JSON para la pestaña Historial del dashboard.
//   GET api_historico.php?adulto=1&desde=2026-11-24&hasta=2026-12-01
// Sin parametros: el primer adulto y los ultimos 7 dias. Solo lee, nunca escribe.

require __DIR__ . '/conexion.php';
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

$adultos = filas($db, "SELECT idAdulto, CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre
                       FROM AdultoMayor ORDER BY nombre");
$idAdulto = (int)($_GET['adulto'] ?? ($adultos[0]['idAdulto'] ?? 0));
// "Hoy" segun el reloj de MySQL, el mismo con el que se guardan las lecturas
[$hoy, $hace7] = $db->query('SELECT CURDATE(), CURDATE() - INTERVAL 7 DAY')->fetch_row();
$hasta = fechaValida($_GET['hasta'] ?? null, $hoy);
$desde = fechaValida($_GET['desde'] ?? null, $hace7);
if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];

$adulto = filas($db, "SELECT idAdulto, CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre, fechaNac,
                             TIMESTAMPDIFF(YEAR, fechaNac, CURDATE()) AS edad
                      FROM AdultoMayor WHERE idAdulto = ?", [$idAdulto])[0] ?? null;

$dispositivos = filas($db, "SELECT d.numSerie, d.tipo, GROUP_CONCAT(s.tipo ORDER BY s.numSensor SEPARATOR ', ') AS sensores
                            FROM Dispositivo d LEFT JOIN Sensor s ON s.numSerie = d.numSerie
                            WHERE d.idAdulto = ? GROUP BY d.numSerie, d.tipo", [$idAdulto]);

$cuidadores = filas($db, "SELECT CONCAT_WS(' ', c.nombre, c.apPaterno, c.apMaterno) AS nombre, cu.rol, cu.parentesco,
                                 c.recibeNotif, GROUP_CONCAT(t.telefono SEPARATOR ', ') AS telefonos
                          FROM Cuida cu
                          JOIN Cuidador c ON c.idCuidador = cu.idCuidador
                          LEFT JOIN TelefonosCuidador t ON t.idCuidador = c.idCuidador
                          WHERE cu.idAdulto = ?
                          GROUP BY c.idCuidador, cu.rol, cu.parentesco
                          ORDER BY cu.rol, nombre", [$idAdulto]);

$oxi = filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, spo2, bpm FROM LecturaOxi
                   WHERE idAdulto = ? AND fecha BETWEEN ? AND ? ORDER BY fecha, hora", [$idAdulto, $desde, $hasta]);

$temp = filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, tempC FROM LecturaTemp
                    WHERE idAdulto = ? AND fecha BETWEEN ? AND ? ORDER BY fecha, hora", [$idAdulto, $desde, $hasta]);

// La caida y la postura despues del impacto se guardan con la misma fecha y hora
$caidas = filas($db, "SELECT CONCAT(a.fecha, 'T', a.hora) AS t, a.valorDetectado AS pico, m.acelX, m.acelY, m.acelZ
                      FROM Alerta a
                      LEFT JOIN LecturaMov m ON m.idAdulto = a.idAdulto AND m.fecha = a.fecha AND m.hora = a.hora
                      WHERE a.idAdulto = ? AND a.tipo = 'caida' AND a.fecha BETWEEN ? AND ?
                      ORDER BY a.fecha DESC, a.hora DESC", [$idAdulto, $desde, $hasta]);

$num = fn($v) => $v === null ? null : (float)$v;

echo json_encode([
    'adultos' => array_map(fn($a) => ['id' => (int)$a['idAdulto'], 'nombre' => $a['nombre']], $adultos),
    'adulto' => $adulto === null ? null : [
        'id' => (int)$adulto['idAdulto'], 'nombre' => $adulto['nombre'],
        'fechaNac' => $adulto['fechaNac'], 'edad' => (int)$adulto['edad'],
    ],
    'rango' => ['desde' => $desde, 'hasta' => $hasta, 'hoy' => $hoy],
    'dispositivos' => $dispositivos,
    'cuidadores' => array_map(fn($c) => $c + ['recibeNotif' => (bool)$c['recibeNotif']], $cuidadores),
    // Series [t, valor]: t = 'YYYY-MM-DDTHH:MM:SS' en la hora local de MySQL
    'spo2' => array_map(fn($r) => [$r['t'], (int)$r['spo2']], $oxi),
    'bpm' => array_values(array_map(fn($r) => [$r['t'], (int)$r['bpm']], array_filter($oxi, fn($r) => $r['bpm'] !== null))),
    'temp' => array_map(fn($r) => [$r['t'], (float)$r['tempC']], $temp),
    'caidas' => array_map(fn($c) => [
        't' => $c['t'], 'pico' => $num($c['pico']),
        'acel' => $c['acelX'] === null ? null : [$num($c['acelX']), $num($c['acelY']), $num($c['acelZ'])],
    ], $caidas),
], JSON_UNESCAPED_UNICODE);
