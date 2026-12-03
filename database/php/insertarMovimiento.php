<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Pico de aceleracion de un minuto (MPU6050 del dot). Lo llama tools/servicio_alertas.py una vez
// por minuto con el maximo de los peak_g que mando el dot en ese minuto:
//   insertarMovimiento.php?pico=1.18&numSensor=2&serie=B81F3F2CA220&retraso=0
// Las caidas no pasan por aqui: las guarda registrarCaida.php (con la Alerta).

require __DIR__ . '/conexion.php';

$pico = numero('pico');
if ($pico < 0 || $pico > 999.99) responder(400, 'pico fuera de 0-999.99');

$db = conectar();
insertarLectura($db, 'LecturaMov', 'MPU6050', ['picoG'], [round((float)$pico, 2)]);
responder(200, 'OK');
