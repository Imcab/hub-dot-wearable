<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Lo llama el dot cada 30 s cuando la temperatura axilar ya es estable:
//   insertarTemperatura.php?tempC=36.61&numSensor=1&serie=B81F3F2CA220&retraso=0

require __DIR__ . '/conexion.php';

$tempC = numero('tempC');
if ($tempC < 25 || $tempC > 45) responder(400, 'tempC fuera de 25-45');

$db = conectar();
insertarLectura($db, 'LecturaTemp', 'TMP117', ['tempC'], [$tempC]);
responder(200, 'OK');
