<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Lo llama el dot cuando detecta una caida (con reintentos hasta 10 min):
//   registrarCaida.php?pico=7.84&numSensor=2&serie=B81F3F2CA220&retraso=0
//
// pico en g. Guarda, en una transaccion, la LecturaMov del MPU6050 (picoG = pico del impacto)
// y la Alerta 'caida' del adulto que trae puesta la placa. La llama tools/servicio_alertas.py
// con las caidas que llegan por MQTT.

require __DIR__ . '/conexion.php';

$pico = numero('pico');
if ($pico < 0 || $pico > 999.99) responder(400, 'pico fuera de rango');
$serie = serie();
$numSensor = numSensor();
$retraso = retraso();

$db = conectar();

try {
    // La misma fecha y hora para las dos filas
    $st = $db->prepare('SELECT DATE(t), TIME(t) FROM (SELECT NOW() - INTERVAL ? SECOND AS t) x');
    $st->bind_param('i', $retraso);
    $st->execute();
    [$fecha, $hora] = $st->get_result()->fetch_row();

    $st = $db->prepare("SELECT d.idAdulto FROM Sensor s JOIN Dispositivo d ON d.numSerie = s.numSerie
                        WHERE s.numSerie = ? AND s.numSensor = ? AND s.tipo = 'MPU6050'");
    $st->bind_param('si', $serie, $numSensor);
    $st->execute();
    $fila = $st->get_result()->fetch_row();
    if ($fila === null) {
        responder(404, 'Sensor no registrado o no es MPU6050: revisa Dispositivo y Sensor');
    }
    $idAdulto = $fila[0];

    $db->begin_transaction();

    // Un reintento de la misma caida no duplica nada (misma llave). Si en ese mismo segundo ya estaba la fila del minuto (insertarMovimiento.php), se queda
    // con el pico mayor
    $st = $db->prepare('INSERT INTO LecturaMov (numSerie, numSensor, fecha, hora, idAdulto, picoG)
                        VALUES (?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE picoG = GREATEST(picoG, VALUES(picoG))');
    $st->bind_param('sissid', $serie, $numSensor, $fecha, $hora, $idAdulto, $pico);
    $st->execute();

    if ($idAdulto !== null) {
        $st = $db->prepare("INSERT IGNORE INTO Alerta (idAdulto, tipo, fecha, hora, valorDetectado)
                            VALUES (?, 'caida', ?, ?, ?)");
        $st->bind_param('issd', $idAdulto, $fecha, $hora, $pico);
        $st->execute();
    }

    $db->commit();
} catch (mysqli_sql_exception $e) {
    responder(500, 'Error de MySQL: ' . $e->getMessage()); // sin commit: MySQL deshace la transaccion
}

responder(200, $idAdulto === null ? 'OK (placa sin adulto asignado: no se creo Alerta)' : 'OK');
