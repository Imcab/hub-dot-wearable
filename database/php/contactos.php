<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// A quien avisar cuando una placa manda una alerta. Lo usa tools/servicio_alertas.py:
//   contactos.php?serie=B81F3F2CA220
// Devuelve el adulto que trae puesta la placa hoy y los telefonos de sus cuidadores que
// reciben notificaciones (Cuidador.recibeNotif). Solo lee, nunca escribe.

require __DIR__ . '/conexion.php';

$serie = serie();
$db = conectar();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$st = $db->prepare("SELECT a.idAdulto, CONCAT_WS(' ', a.nombre, a.apPaterno, a.apMaterno) AS nombre
                    FROM Dispositivo d JOIN AdultoMayor a ON a.idAdulto = d.idAdulto
                    WHERE d.numSerie = ?");
$st->bind_param('s', $serie);
$st->execute();
$adulto = $st->get_result()->fetch_assoc();

$contactos = [];
if ($adulto !== null) {
    $st = $db->prepare("SELECT CONCAT_WS(' ', c.nombre, c.apPaterno, c.apMaterno) AS nombre, cu.rol, cu.parentesco,
                               t.telefono
                        FROM Cuida cu
                        JOIN Cuidador c ON c.idCuidador = cu.idCuidador
                        JOIN TelefonosCuidador t ON t.idCuidador = c.idCuidador
                        WHERE cu.idAdulto = ? AND c.recibeNotif
                        ORDER BY c.idCuidador, t.telefono");
    $st->bind_param('i', $adulto['idAdulto']);
    $st->execute();
    $contactos = $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

echo json_encode([
    'adulto' => $adulto === null ? null : ['id' => (int)$adulto['idAdulto'], 'nombre' => $adulto['nombre']],
    'contactos' => $contactos,
], JSON_UNESCAPED_UNICODE);
