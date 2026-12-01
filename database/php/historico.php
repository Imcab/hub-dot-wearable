<?php
// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca
//
// Programa de consulta de datos historicos. Abrir en el navegador:
//   http://localhost/proyecto/historico.php
// Elige un adulto y un rango de fechas: muestra su ficha, sus cuidadores, indicadores, una
// grafica por signo vital (con la franja del rango normal), las caidas y todas las lecturas.

require __DIR__ . '/conexion.php';
header('Content-Type: text/html; charset=utf-8');

// Rangos normales: los mismos de components/net/include/vital_ranges.hpp
const SPO2_MIN = 95;
const HR_MIN = 60;
const HR_MAX = 100;
const TEMP_MIN = 35.5;
const TEMP_MAX = 37.5;

$db = conectar();

function filas(mysqli $db, string $sql, array $params = []): array
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

function fechaValida(?string $f, string $porDefecto): string
{
    return ($f !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) ? $f : $porDefecto;
}

$adultos = filas($db, "SELECT idAdulto, CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre
                       FROM AdultoMayor ORDER BY nombre");
$idAdulto = (int)($_GET['adulto'] ?? ($adultos[0]['idAdulto'] ?? 0));
// "Hoy" segun el reloj de MySQL (el mismo que fecha y hora de las lecturas), no el de PHP
[$hoy, $hace7, $hace30] = $db->query('SELECT CURDATE(), CURDATE() - INTERVAL 7 DAY, CURDATE() - INTERVAL 30 DAY')->fetch_row();
$hasta = fechaValida($_GET['hasta'] ?? null, $hoy);
$desde = fechaValida($_GET['desde'] ?? null, $hace7);
if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];

$adulto = filas($db, "SELECT CONCAT_WS(' ', nombre, apPaterno, apMaterno) AS nombre, fechaNac,
                             TIMESTAMPDIFF(YEAR, fechaNac, CURDATE()) AS edad
                      FROM AdultoMayor WHERE idAdulto = ?", [$idAdulto])[0] ?? null;

$dispositivos = filas($db, "SELECT d.numSerie, d.tipo, GROUP_CONCAT(s.tipo ORDER BY s.numSensor SEPARATOR ', ') AS sensores
                            FROM Dispositivo d LEFT JOIN Sensor s ON s.numSerie = d.numSerie
                            WHERE d.idAdulto = ? GROUP BY d.numSerie, d.tipo", [$idAdulto]);

$cuidadores = filas($db, "SELECT CONCAT_WS(' ', c.nombre, c.apPaterno, c.apMaterno) AS nombre, cu.rol, cu.parentesco,
                                 c.recibeNotif, GROUP_CONCAT(t.telefono SEPARATOR ', ') AS telefonos
                          FROM Cuida cu
                          JOIN Cuidador c ON c.idCuidador = cu.idCuidador
                          LEFT JOIN TelefonosCuidador t ON t.idCuidador = c.idCuidador
                          WHERE cu.idAdulto = ?
                          GROUP BY c.idCuidador, cu.rol, cu.parentesco
                          ORDER BY cu.rol, nombre", [$idAdulto]);

$oxi = filas($db, "SELECT fecha, hora, spo2, bpm FROM LecturaOxi
                   WHERE idAdulto = ? AND fecha BETWEEN ? AND ? ORDER BY fecha, hora", [$idAdulto, $desde, $hasta]);

$temp = filas($db, "SELECT fecha, hora, tempC FROM LecturaTemp
                    WHERE idAdulto = ? AND fecha BETWEEN ? AND ? ORDER BY fecha, hora", [$idAdulto, $desde, $hasta]);

// La caida y la postura despues del impacto se guardan con la misma fecha y hora
$caidas = filas($db, "SELECT a.fecha, a.hora, a.valorDetectado AS pico, m.acelX, m.acelY, m.acelZ
                      FROM Alerta a
                      LEFT JOIN LecturaMov m ON m.idAdulto = a.idAdulto AND m.fecha = a.fecha AND m.hora = a.hora
                      WHERE a.idAdulto = ? AND a.tipo = 'caida' AND a.fecha BETWEEN ? AND ?
                      ORDER BY a.fecha DESC, a.hora DESC", [$idAdulto, $desde, $hasta]);

// Indicadores
function promedio(array $filas, string $col): ?float
{
    $v = array_filter(array_column($filas, $col), fn($x) => $x !== null);
    return $v ? array_sum($v) / count($v) : null;
}
$fueraOxi = count(array_filter($oxi, fn($r) => $r['spo2'] < SPO2_MIN
    || ($r['bpm'] !== null && ($r['bpm'] < HR_MIN || $r['bpm'] > HR_MAX))));
$fueraTemp = count(array_filter($temp, fn($r) => $r['tempC'] < TEMP_MIN || $r['tempC'] > TEMP_MAX));

// Todas las lecturas en una tabla, de la mas reciente a la mas vieja
$lecturas = [];
foreach ($oxi as $r) {
    $lecturas[] = ['fecha' => $r['fecha'], 'hora' => $r['hora'], 'spo2' => $r['spo2'], 'bpm' => $r['bpm'], 'tempC' => null];
}
foreach ($temp as $r) {
    $lecturas[] = ['fecha' => $r['fecha'], 'hora' => $r['hora'], 'spo2' => null, 'bpm' => null, 'tempC' => $r['tempC']];
}
usort($lecturas, fn($a, $b) => strcmp($b['fecha'] . $b['hora'], $a['fecha'] . $a['hora']));

$datosJs = json_encode([
    'spo2' => array_map(fn($r) => [$r['fecha'] . 'T' . $r['hora'], (float)$r['spo2']], $oxi),
    'bpm' => array_values(array_map(fn($r) => [$r['fecha'] . 'T' . $r['hora'], (float)$r['bpm']],
                                    array_filter($oxi, fn($r) => $r['bpm'] !== null))),
    'temp' => array_map(fn($r) => [$r['fecha'] . 'T' . $r['hora'], (float)$r['tempC']], $temp),
], JSON_HEX_TAG | JSON_HEX_AMP);

function fmt(?float $v, int $dec, string $unidad): string
{
    return $v === null ? '—' : number_format($v, $dec) . ' ' . $unidad;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Histórico · hub-dot</title>
<style>
  :root {
    color-scheme: light;
    --bg: #f6f6f4;
    --surface-1: #ffffff;
    --text-primary: #191919;
    --text-secondary: #666666;
    --border: #e3e3e0;
    --grid: #ececea;
    --series-1: #257de0;
    --band: rgba(0, 138, 23, 0.08);
    --band-edge: rgba(0, 138, 23, 0.35);
    --critical: #d4282a;
    --critical-bg: #fdecec;
  }
  @media (prefers-color-scheme: dark) {
    :root {
      color-scheme: dark;
      --bg: #111111;
      --surface-1: #191919;
      --text-primary: #efefef;
      --text-secondary: #9c9c9c;
      --border: #2c2c2c;
      --grid: #262626;
      --series-1: #338ced;
      --band: rgba(10, 172, 35, 0.10);
      --band-edge: rgba(10, 172, 35, 0.40);
      --critical: #eb6263;
      --critical-bg: #3a1c1c;
    }
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; background: var(--bg); color: var(--text-primary);
    font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
  }
  main { max-width: 1100px; margin: 0 auto; padding: 24px 20px 48px; }
  h1 { font-size: 22px; margin: 0 0 4px; }
  h2 { font-size: 16px; margin: 0 0 12px; }
  .sub { color: var(--text-secondary); margin: 0 0 20px; }
  .card {
    background: var(--surface-1); border: 1px solid var(--border); border-radius: 10px;
    padding: 16px 18px; margin-bottom: 16px;
  }
  form.filtros { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
  form.filtros label { display: flex; flex-direction: column; font-size: 13px; color: var(--text-secondary); gap: 4px; }
  select, input[type=date], button {
    font: inherit; color: var(--text-primary); background: var(--surface-1);
    border: 1px solid var(--border); border-radius: 6px; padding: 6px 10px; min-height: 36px;
  }
  button { background: var(--series-1); color: #fff; border-color: transparent; cursor: pointer; padding: 6px 16px; }
  .rapidos { display: flex; gap: 6px; }
  .rapidos a {
    font-size: 13px; color: var(--text-secondary); text-decoration: none; border: 1px solid var(--border);
    border-radius: 999px; padding: 6px 10px;
  }
  .rapidos a:hover { color: var(--text-primary); }
  .ficha { display: grid; grid-template-columns: 1fr 2fr; gap: 16px; }
  @media (max-width: 760px) { .ficha { grid-template-columns: 1fr; } }
  .ficha dl { margin: 0; display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; }
  .ficha dt { color: var(--text-secondary); }
  .ficha dd { margin: 0; }
  .tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 16px; }
  .tile { background: var(--surface-1); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; }
  .tile .k { font-size: 13px; color: var(--text-secondary); }
  .tile .v { font-size: 26px; font-weight: 600; font-variant-numeric: tabular-nums; }
  .tile .n { font-size: 12px; color: var(--text-secondary); }
  .tile.alerta .v { color: var(--critical); }
  .graficas { display: grid; gap: 16px; }
  .grafica { position: relative; }
  .grafica svg { display: block; width: 100%; height: 220px; overflow: visible; }
  .grafica .vacio { color: var(--text-secondary); padding: 40px 0; text-align: center; }
  .grafica .rango { font-size: 12px; color: var(--text-secondary); font-weight: normal; margin-left: 8px; }
  .tooltip {
    position: absolute; pointer-events: none; background: var(--surface-1); border: 1px solid var(--border);
    border-radius: 6px; padding: 6px 10px; font-size: 13px; box-shadow: 0 2px 8px rgba(0,0,0,.12);
    white-space: nowrap; display: none;
  }
  .tooltip strong { font-size: 15px; font-variant-numeric: tabular-nums; }
  .tooltip span { color: var(--text-secondary); display: block; }
  table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
  th, td { text-align: left; padding: 7px 10px; border-bottom: 1px solid var(--border); }
  th { font-size: 13px; color: var(--text-secondary); font-weight: 600; }
  td.num, th.num { text-align: right; }
  .fuera { color: var(--critical); font-weight: 600; }
  .fuera::before { content: "▲ "; font-size: 10px; }
  .badge { font-size: 12px; padding: 2px 8px; border-radius: 999px; background: var(--critical-bg); color: var(--critical); }
  .scroll { max-height: 420px; overflow: auto; }
  .muted { color: var(--text-secondary); }
</style>
</head>
<body>
<main>
  <h1>Histórico de signos vitales</h1>
  <p class="sub">hub-dot · consulta por adulto mayor y rango de fechas</p>

  <section class="card">
    <form class="filtros" method="get">
      <label>Adulto mayor
        <select name="adulto">
          <?php foreach ($adultos as $a): ?>
            <option value="<?= (int)$a['idAdulto'] ?>" <?= (int)$a['idAdulto'] === $idAdulto ? 'selected' : '' ?>><?= e($a['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Desde <input type="date" name="desde" value="<?= e($desde) ?>"></label>
      <label>Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>"></label>
      <button type="submit">Consultar</button>
      <div class="rapidos">
        <?php foreach (['Hoy' => $hoy, '7 días' => $hace7, '30 días' => $hace30] as $txt => $inicio): ?>
          <a href="?adulto=<?= $idAdulto ?>&desde=<?= $inicio ?>&hasta=<?= $hoy ?>"><?= $txt ?></a>
        <?php endforeach; ?>
      </div>
    </form>
  </section>

<?php if ($adulto === null): ?>
  <section class="card"><p class="muted">No hay adultos registrados.</p></section>
<?php else: ?>

  <section class="card ficha">
    <div>
      <h2><?= e($adulto['nombre']) ?></h2>
      <dl>
        <dt>Edad</dt><dd><?= (int)$adulto['edad'] ?> años</dd>
        <dt>Nacimiento</dt><dd><?= e($adulto['fechaNac']) ?></dd>
        <dt>Placas</dt>
        <dd>
          <?php if (!$dispositivos): ?><span class="muted">Sin placa asignada</span><?php endif; ?>
          <?php foreach ($dispositivos as $d): ?>
            <div><?= e($d['tipo']) ?> · <code><?= e($d['numSerie']) ?></code> <span class="muted">(<?= e($d['sensores']) ?>)</span></div>
          <?php endforeach; ?>
        </dd>
      </dl>
    </div>
    <div>
      <h2>Cuidadores</h2>
      <?php if (!$cuidadores): ?>
        <p class="muted">Sin cuidadores registrados.</p>
      <?php else: ?>
        <table>
          <thead><tr><th>Nombre</th><th>Rol</th><th>Parentesco</th><th>Teléfonos</th><th>Notificar</th></tr></thead>
          <tbody>
          <?php foreach ($cuidadores as $c): ?>
            <tr>
              <td><?= e($c['nombre']) ?></td>
              <td><?= e($c['rol']) ?></td>
              <td><?= $c['parentesco'] ? e($c['parentesco']) : '<span class="muted">—</span>' ?></td>
              <td><?= $c['telefonos'] ? e($c['telefonos']) : '<span class="muted">—</span>' ?></td>
              <td><?= $c['recibeNotif'] ? 'Sí' : 'No' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </section>

  <section class="tiles">
    <div class="tile"><div class="k">SpO2 promedio</div><div class="v"><?= fmt(promedio($oxi, 'spo2'), 1, '%') ?></div><div class="n">normal ≥ <?= SPO2_MIN ?> %</div></div>
    <div class="tile"><div class="k">Pulso promedio</div><div class="v"><?= fmt(promedio($oxi, 'bpm'), 0, 'lpm') ?></div><div class="n">normal <?= HR_MIN ?>–<?= HR_MAX ?> lpm</div></div>
    <div class="tile"><div class="k">Temperatura promedio</div><div class="v"><?= fmt(promedio($temp, 'tempC'), 1, '°C') ?></div><div class="n">normal <?= TEMP_MIN ?>–<?= TEMP_MAX ?> °C (axilar)</div></div>
    <div class="tile <?= ($fueraOxi + $fueraTemp) ? 'alerta' : '' ?>"><div class="k">Lecturas fuera de rango</div><div class="v"><?= $fueraOxi + $fueraTemp ?></div><div class="n">de <?= count($oxi) + count($temp) ?> lecturas</div></div>
    <div class="tile <?= $caidas ? 'alerta' : '' ?>"><div class="k">Caídas</div><div class="v"><?= count($caidas) ?></div><div class="n"><?= e($desde) ?> a <?= e($hasta) ?></div></div>
  </section>

  <section class="graficas">
    <div class="card grafica" data-serie="spo2" data-min="85" data-max="100" data-lo="<?= SPO2_MIN ?>" data-hi="100" data-unidad="%" data-dec="0">
      <h2>Oxigenación (SpO2)<span class="rango">franja = rango normal</span></h2>
    </div>
    <div class="card grafica" data-serie="bpm" data-min="40" data-max="130" data-lo="<?= HR_MIN ?>" data-hi="<?= HR_MAX ?>" data-unidad="lpm" data-dec="0">
      <h2>Frecuencia cardiaca<span class="rango">franja = rango normal</span></h2>
    </div>
    <div class="card grafica" data-serie="temp" data-min="34" data-max="39" data-lo="<?= TEMP_MIN ?>" data-hi="<?= TEMP_MAX ?>" data-unidad="°C" data-dec="2">
      <h2>Temperatura axilar<span class="rango">franja = rango normal</span></h2>
    </div>
  </section>

  <section class="card">
    <h2>Caídas</h2>
    <?php if (!$caidas): ?>
      <p class="muted">Sin caídas en este periodo.</p>
    <?php else: ?>
      <table>
        <thead><tr><th>Fecha</th><th>Hora</th><th class="num">Pico (g)</th><th class="num">Postura X (g)</th><th class="num">Y (g)</th><th class="num">Z (g)</th></tr></thead>
        <tbody>
        <?php foreach ($caidas as $c): ?>
          <tr>
            <td><?= e($c['fecha']) ?></td><td><?= e($c['hora']) ?></td>
            <td class="num"><span class="badge"><?= e($c['pico']) ?></span></td>
            <td class="num"><?= e($c['acelX'] ?? '—') ?></td><td class="num"><?= e($c['acelY'] ?? '—') ?></td><td class="num"><?= e($c['acelZ'] ?? '—') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Todas las lecturas <span class="muted" style="font-weight:normal;font-size:13px">(<?= count($lecturas) ?>)</span></h2>
    <?php if (!$lecturas): ?>
      <p class="muted">Sin lecturas en este periodo.</p>
    <?php else: ?>
      <div class="scroll">
        <table>
          <thead><tr><th>Fecha</th><th>Hora</th><th class="num">SpO2 (%)</th><th class="num">Pulso (lpm)</th><th class="num">Temp. (°C)</th></tr></thead>
          <tbody>
          <?php foreach ($lecturas as $r):
              $fSpo2 = $r['spo2'] !== null && $r['spo2'] < SPO2_MIN;
              $fBpm = $r['bpm'] !== null && ($r['bpm'] < HR_MIN || $r['bpm'] > HR_MAX);
              $fTemp = $r['tempC'] !== null && ($r['tempC'] < TEMP_MIN || $r['tempC'] > TEMP_MAX); ?>
            <tr>
              <td><?= e($r['fecha']) ?></td><td><?= e($r['hora']) ?></td>
              <td class="num <?= $fSpo2 ? 'fuera' : '' ?>"><?= $r['spo2'] ?? '' ?></td>
              <td class="num <?= $fBpm ? 'fuera' : '' ?>"><?= $r['bpm'] ?? '' ?></td>
              <td class="num <?= $fTemp ? 'fuera' : '' ?>"><?= $r['tempC'] ?? '' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="muted" style="font-size:13px;margin:8px 0 0">▲ = fuera del rango normal</p>
    <?php endif; ?>
  </section>

<?php endif; ?>
</main>

<script>
// Graficas de linea hechas a mano en SVG (sin librerias, funciona sin internet).
// Una serie por grafica y un eje propio cada una: nunca dos escalas en la misma grafica.
const DATOS = <?= $datosJs ?>;
const NS = 'http://www.w3.org/2000/svg';
const HUECO_MS = 30 * 60 * 1000; // sin lecturas por mas de 30 min: la linea se corta

function el(tag, attrs, padre) {
  const n = document.createElementNS(NS, tag);
  for (const k in attrs) n.setAttribute(k, attrs[k]);
  if (padre) padre.appendChild(n);
  return n;
}

function fechaCorta(d, conDia) {
  const hh = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
  return conDia ? d.getDate() + '/' + (d.getMonth() + 1) + ' ' + hh : hh;
}

function grafica(caja) {
  const cfg = caja.dataset;
  const puntos = (DATOS[cfg.serie] || []).map(([t, v]) => ({ t: new Date(t).getTime(), v }));
  if (!puntos.length) {
    const p = document.createElement('div');
    p.className = 'vacio';
    p.textContent = 'Sin lecturas en este periodo';
    caja.appendChild(p);
    return;
  }
  const dec = +cfg.dec, unidad = cfg.unidad;
  const vals = puntos.map(p => p.v);
  const yMin = Math.min(+cfg.min, ...vals), yMax = Math.max(+cfg.max, ...vals);
  let tMin = puntos[0].t, tMax = puntos[puntos.length - 1].t;
  if (tMax === tMin) { tMin -= 30 * 60 * 1000; tMax += 30 * 60 * 1000; }
  const variosDias = new Date(tMin).toDateString() !== new Date(tMax).toDateString();

  const svg = el('svg', { role: 'img', 'aria-label': caja.querySelector('h2').firstChild.textContent }, caja);
  const W = svg.clientWidth || 800, H = 220, M = { l: 44, r: 12, t: 8, b: 26 };
  svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
  const x = t => M.l + (t - tMin) / (tMax - tMin) * (W - M.l - M.r);
  const y = v => M.t + (yMax - v) / (yMax - yMin) * (H - M.t - M.b);
  const css = getComputedStyle(document.documentElement);
  const c = n => css.getPropertyValue(n).trim();

  // Franja del rango normal
  el('rect', { x: M.l, width: W - M.l - M.r, y: y(+cfg.hi), height: y(+cfg.lo) - y(+cfg.hi), fill: c('--band') }, svg);
  for (const v of [+cfg.lo, +cfg.hi]) {
    el('line', { x1: M.l, x2: W - M.r, y1: y(v), y2: y(v), stroke: c('--band-edge'), 'stroke-dasharray': '3 3' }, svg);
  }

  // Ejes: 5 marcas en Y, ~6 en X
  for (let i = 0; i <= 4; i++) {
    const v = yMin + (yMax - yMin) * i / 4;
    el('line', { x1: M.l, x2: W - M.r, y1: y(v), y2: y(v), stroke: c('--grid') }, svg);
    const tx = el('text', { x: M.l - 6, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 11, fill: c('--text-secondary') }, svg);
    tx.textContent = v.toFixed(dec > 0 ? 1 : 0);
  }
  const nX = Math.max(2, Math.floor((W - M.l - M.r) / 120));
  for (let i = 0; i <= nX; i++) {
    const t = tMin + (tMax - tMin) * i / nX;
    const tx = el('text', { x: x(t), y: H - 6, 'text-anchor': i === 0 ? 'start' : i === nX ? 'end' : 'middle', 'font-size': 11, fill: c('--text-secondary') }, svg);
    tx.textContent = fechaCorta(new Date(t), variosDias);
  }

  // Linea, cortada en los huecos
  let d = '';
  puntos.forEach((p, i) => {
    const salto = i === 0 || p.t - puntos[i - 1].t > HUECO_MS;
    d += (salto ? 'M' : 'L') + x(p.t).toFixed(1) + ',' + y(p.v).toFixed(1);
  });
  el('path', { d, fill: 'none', stroke: c('--series-1'), 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, svg);

  // Puntos fuera de rango
  for (const p of puntos) {
    if (p.v < +cfg.lo || p.v > +cfg.hi) {
      el('circle', { cx: x(p.t), cy: y(p.v), r: 4, fill: c('--critical'), stroke: c('--surface-1'), 'stroke-width': 2 }, svg);
    }
  }

  // Cruz + tooltip: se pega a la lectura mas cercana en X
  const guia = el('line', { y1: M.t, y2: H - M.b, stroke: c('--text-secondary'), 'stroke-width': 1, visibility: 'hidden' }, svg);
  const marca = el('circle', { r: 5, fill: c('--series-1'), stroke: c('--surface-1'), 'stroke-width': 2, visibility: 'hidden' }, svg);
  const tip = document.createElement('div');
  tip.className = 'tooltip';
  const tipV = document.createElement('strong'), tipT = document.createElement('span');
  tip.append(tipV, tipT);
  caja.appendChild(tip);

  svg.addEventListener('pointermove', ev => {
    const r = svg.getBoundingClientRect();
    const px = (ev.clientX - r.left) * W / r.width;
    const t = tMin + (px - M.l) / (W - M.l - M.r) * (tMax - tMin);
    let mejor = puntos[0];
    for (const p of puntos) if (Math.abs(p.t - t) < Math.abs(mejor.t - t)) mejor = p;
    const cx = x(mejor.t), cy = y(mejor.v);
    for (const n of [guia, marca]) n.setAttribute('visibility', 'visible');
    guia.setAttribute('x1', cx); guia.setAttribute('x2', cx);
    marca.setAttribute('cx', cx); marca.setAttribute('cy', cy);
    const fuera = mejor.v < +cfg.lo || mejor.v > +cfg.hi;
    tipV.textContent = mejor.v.toFixed(dec) + ' ' + unidad + (fuera ? '  ▲ fuera de rango' : '');
    tipT.textContent = new Date(mejor.t).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'medium' });
    tip.style.display = 'block';
    const escala = r.width / W, off = svg.offsetTop;
    let left = svg.offsetLeft + cx * escala + 12;
    if (left + tip.offsetWidth > caja.clientWidth) left = svg.offsetLeft + cx * escala - tip.offsetWidth - 12;
    tip.style.left = left + 'px';
    tip.style.top = (off + cy * escala - tip.offsetHeight - 8) + 'px';
  });
  svg.addEventListener('pointerleave', () => {
    for (const n of [guia, marca]) n.setAttribute('visibility', 'hidden');
    tip.style.display = 'none';
  });
}

document.querySelectorAll('.grafica').forEach(grafica);
</script>
</body>
</html>
