<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Guarda una alerta de signos vitales (las caidas las guarda registrarCaida.php). Lo llama
// tools/servicio_alertas.py cuando un valor sigue fuera de rango varios payloads seguidos:
//   registrarAlerta.php?tipo=spo2_baja&valor=91&serie=B81F3F2C9240&retraso=0
// La alerta queda a nombre del adulto que trae puesta la placa. Placa sin adulto: 200 sin guardar.

require __DIR__ . '/conexion.php';

const TIPOS = ['spo2_baja', 'pulso_bajo', 'pulso_alto', 'temp_baja', 'temp_alta'];

$tipo = $_GET['tipo'] ?? '';
if (!in_array($tipo, TIPOS, true)) responder(400, 'tipo no valido: ' . implode(', ', TIPOS));
$valor = numero('valor');
if (abs($valor) > 9999.99) responder(400, 'valor fuera de rango');
$serie = serie();
$retraso = retraso();

$db = conectar();
try {
    $st = $db->prepare("INSERT IGNORE INTO Alerta (idAdulto, tipo, fecha, hora, valorDetectado)
                        SELECT d.idAdulto, ?, DATE(NOW() - INTERVAL ? SECOND), TIME(NOW() - INTERVAL ? SECOND), ?
                        FROM Dispositivo d WHERE d.numSerie = ? AND d.idAdulto IS NOT NULL");
    $st->bind_param('siids', $tipo, $retraso, $retraso, $valor, $serie);
    $st->execute();
} catch (mysqli_sql_exception $e) {
    responder(500, 'Error de MySQL: ' . $e->getMessage());
}
responder(200, $st->affected_rows ? 'OK' : 'OK (placa sin adulto asignado o alerta repetida: no se guardo)');
