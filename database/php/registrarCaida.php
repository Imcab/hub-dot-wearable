<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Lo llama el dot cuando detecta una caida (con reintentos hasta 10 min):
//   registrarCaida.php?pico=3.45&ax=120&ay=-980&az=40&numSensor=2&serie=B81F3F2CA220&retraso=0
//
// pico en g; ax, ay, az en mg (la postura despues de la caida). Guarda, en una transaccion,
// la LecturaMov del MPU6050 y la Alerta 'caida' del adulto que trae puesta la placa.

require __DIR__ . '/conexion.php';

$pico = numero('pico');
$ax = numero('ax') / 1000;
$ay = numero('ay') / 1000;
$az = numero('az') / 1000;
if ($pico < 0 || $pico > 9999.99) responder(400, 'pico fuera de rango');
foreach ([$ax, $ay, $az] as $a) {
    if (abs($a) > 999.999) responder(400, 'aceleracion fuera de rango');
}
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

    // INSERT IGNORE solo para la llave repetida (un reintento de la misma caida): el sensor
    // y el adulto ya se verificaron arriba
    $st = $db->prepare('INSERT IGNORE INTO LecturaMov (numSerie, numSensor, fecha, hora, idAdulto, acelX, acelY, acelZ)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->bind_param('sissiddd', $serie, $numSensor, $fecha, $hora, $idAdulto, $ax, $ay, $az);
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
