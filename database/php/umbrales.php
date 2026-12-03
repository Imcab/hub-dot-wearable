<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Limites URGENTES: lo que se considera "fuera de rango" en las consultas y lo que manda aviso al
// celular (tools/servicio_alertas.py usa los mismos). Son mas amplios que el rango normal de
// vital_ranges.hpp (SpO2 >= 95, pulso 60-100, temp 35.5-37.5), que el dashboard marca en amarillo:
// salir un poco del rango normal es para vigilar; pasar estos limites es para avisar.

const U_SPO2_MIN = 90;     // %
const U_BPM_MIN = 50;      // lpm
const U_BPM_MAX = 120;
const U_TEMP_MIN = 35.0;   // C axilar
const U_TEMP_MAX = 38.0;
const U_IMPACTO_G = 2.5;   // = FallDetector::IMPACT_G

const UMBRALES = ['spo2Min' => U_SPO2_MIN, 'bpmMin' => U_BPM_MIN, 'bpmMax' => U_BPM_MAX,
                  'tempMin' => U_TEMP_MIN, 'tempMax' => U_TEMP_MAX, 'impactoG' => U_IMPACTO_G];
