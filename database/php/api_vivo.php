<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Para las pestañas en vivo del dashboard (se consulta cada pocos segundos, por eso es ligero):
//   GET api_vivo.php?adulto=2              el adulto que se eligio en el dashboard
//   GET api_vivo.php?serie=B81F3F2CA220    el adulto que trae puesta esa placa
// Devuelve la lista de adultos (para el selector), el adulto, sus placas (para saber que datos de
// MQTT son suyos) y sus alertas mas recientes (consulta 6, panel "Alertas recientes").
// Solo lee, nunca escribe.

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

if (isset($_GET['serie'])) {
    $idAdulto = (int)(filas($db, 'SELECT idAdulto FROM Dispositivo WHERE numSerie = ?', [serie()])[0]['idAdulto'] ?? 0);
} else {
    $idAdulto = (int)($_GET['adulto'] ?? 0);
}

$adultos = filas($db, "SELECT a.idAdulto, CONCAT_WS(' ', a.nombre, a.apPaterno, a.apMaterno) AS nombre,
                              (SELECT COUNT(*) FROM Dispositivo d WHERE d.idAdulto = a.idAdulto) AS placas
                       FROM AdultoMayor a ORDER BY a.nombre");
$adulto = filas($db, "SELECT idAdulto, CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre,
                             TIMESTAMPDIFF(YEAR, fechaNac, CURDATE()) AS edad
                      FROM AdultoMayor WHERE idAdulto = ?", [$idAdulto])[0] ?? null;
$dispositivos = filas($db, 'SELECT numSerie, tipo FROM Dispositivo WHERE idAdulto = ?', [$idAdulto]);
$alertas = filas($db, "SELECT CONCAT(fecha, 'T', hora) AS t, tipo, valorDetectado AS valor FROM Alerta
                       WHERE idAdulto = ? ORDER BY fecha DESC, hora DESC LIMIT 8", [$idAdulto]);

echo json_encode([
    'adultos' => array_map(fn($a) => ['id' => (int)$a['idAdulto'], 'nombre' => $a['nombre'], 'placas' => (int)$a['placas']], $adultos),
    'adulto' => $adulto === null ? null : ['id' => (int)$adulto['idAdulto'], 'nombre' => $adulto['nombre'], 'edad' => (int)$adulto['edad']],
    'dispositivos' => $dispositivos,
    'alertas' => array_map(fn($a) => ['t' => $a['t'], 'tipo' => $a['tipo'], 'valor' => $a['valor'] === null ? null : (float)$a['valor']], $alertas),
], JSON_UNESCAPED_UNICODE);
