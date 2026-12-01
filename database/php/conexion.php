<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Conexion y utilidades que comparten los scripts que llaman las placas.
//
// Codigos HTTP que espera db_upload.cpp:
//   200       guardado (o ya estaba guardado: un reintento de la misma lectura)
//   4xx       la peticion esta mal o la placa/sensor no esta registrado: la placa NO reintenta
//   5xx       la base de datos fallo: una caida se reintenta hasta 10 min

const DB_HOST = 'localhost';
const DB_USER = 'root';
const DB_PASS = '';          // XAMPP trae root sin contraseña
const DB_NAME = 'ProyectoIoT';

const ER_DUP_ENTRY = 1062;   // misma llave primaria: la lectura ya estaba

header('Content-Type: text/plain; charset=utf-8');

function responder(int $codigo, string $mensaje): void
{
    http_response_code($codigo);
    echo $mensaje;
    exit;
}

function conectar(): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        $db->set_charset('utf8mb4');
        return $db;
    } catch (mysqli_sql_exception $e) {
        responder(503, 'Sin conexion a MySQL: ' . $e->getMessage());
    }
}

// Parametro obligatorio que debe ser numero (entero o decimal, puede ser negativo)
function numero(string $nombre): string
{
    $v = $_GET[$nombre] ?? '';
    if (!is_numeric($v)) responder(400, "Falta o no es numero: $nombre");
    return $v;
}

// La MAC de la placa: 12 digitos hex, se guarda en mayusculas
function serie(): string
{
    $v = strtoupper($_GET['serie'] ?? '');
    if (!preg_match('/^[0-9A-F]{12}$/', $v)) responder(400, 'Falta o no es valida: serie');
    return $v;
}

function numSensor(): int
{
    $v = $_GET['numSensor'] ?? '';
    if (!ctype_digit($v) || (int)$v > 255) responder(400, 'Falta o no es valido: numSensor');
    return (int)$v;
}

// Segundos que la lectura espero en la cola de la placa. Se resta de NOW() para guardar la
// hora en que paso, no la hora en que llego. Opcional (0 si no viene).
function retraso(): int
{
    $v = $_GET['retraso'] ?? '0';
    if (!ctype_digit($v)) responder(400, 'No es valido: retraso');
    return min((int)$v, 86400);
}

// Parametro opcional numerico: null si no viene o viene vacio (por ejemplo bpm aun no valido)
function opcional(string $nombre): ?string
{
    $v = $_GET[$nombre] ?? '';
    if ($v === '') return null;
    if (!is_numeric($v)) responder(400, "No es numero: $nombre");
    return $v;
}

// Guarda una lectura con un solo INSERT ... SELECT:
//   - busca el sensor (numSerie, numSensor) y revisa que sea del tipo esperado
//   - copia el idAdulto que trae la placa en este momento
//   - fecha y hora = NOW() - retraso (el reloj de MySQL, el mismo de los DEFAULT)
// $columnas/$valores son los datos propios de la lectura (spo2, tempC...), en ese orden.
function insertarLectura(mysqli $db, string $tabla, string $tipoSensor, array $columnas, array $valores): void
{
    $cols = implode(', ', $columnas);
    $marcas = implode(', ', array_fill(0, count($columnas), '?'));
    $sql = "INSERT INTO $tabla (numSerie, numSensor, fecha, hora, idAdulto, $cols)
            SELECT s.numSerie, s.numSensor, DATE(NOW() - INTERVAL ? SECOND), TIME(NOW() - INTERVAL ? SECOND),
                   d.idAdulto, $marcas
            FROM Sensor s JOIN Dispositivo d ON d.numSerie = s.numSerie
            WHERE s.numSerie = ? AND s.numSensor = ? AND s.tipo = ?";
    $retraso = retraso();
    try {
        $st = $db->prepare($sql);
        $st->execute([$retraso, $retraso, ...$valores, serie(), numSensor(), $tipoSensor]);
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === ER_DUP_ENTRY) responder(200, 'Ya estaba guardada');
        responder(500, 'Error de MySQL: ' . $e->getMessage());
    }
    if ($st->affected_rows === 0) {
        responder(404, "Sensor no registrado o no es $tipoSensor: revisa Dispositivo y Sensor");
    }
}
