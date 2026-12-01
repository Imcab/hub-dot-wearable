<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Lo llama el hub cada 15 s (bpm va vacio si el pulso aun no es confiable):
//   insertarOximetria.php?spo2=97&bpm=72&numSensor=1&serie=B81F3F2C9240&retraso=0

require __DIR__ . '/conexion.php';

$spo2 = numero('spo2');
if ($spo2 < 0 || $spo2 > 100) responder(400, 'spo2 fuera de 0-100');
$bpm = opcional('bpm');
if ($bpm !== null && ($bpm < 20 || $bpm > 250)) responder(400, 'bpm fuera de 20-250');

$db = conectar();
insertarLectura($db, 'LecturaOxi', 'MAX30102', ['spo2', 'bpm'],
                [(int)round($spo2), $bpm === null ? null : (int)round($bpm)]);
responder(200, 'OK');
