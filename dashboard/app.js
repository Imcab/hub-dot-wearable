// Hub&Dot — dashboard
// Una sola pagina con pestanas: Resumen, Signos, Enfoque (vista para proyectar) e Historial.
//
// En vivo: MQTT sobre WebSocket (Mosquitto, listener 9001). Topicos del reto:
//   reto2026/<equipo>/data          payload JSON de cada placa, cada 5 s
//   reto2026/<equipo>/status/<placa> {"online","worn"} retenido (+ Last Will)
//   reto2026/<equipo>/imu           {"roll","pitch"} del dot, 5 por segundo
// Los mensajes entran por ingestHub / ingestDot / ingestStatus / ingestImu.
// El historial viene de database/php/api_historico.php (MySQL).
//
// Parametros de la URL (opcionales): ?broker=ws://IP:9001  ?eq=eq04  ?demo (datos simulados)

const URLP = new URLSearchParams(location.search);
const CONFIG = {
  demo: URLP.has('demo'),
  broker: URLP.get('broker') || `ws://${location.hostname || 'localhost'}:9001`,
  equipo: URLP.get('eq') || 'eq04',
  historialUrl: URLP.get('api') || '../api_historico.php',   // XAMPP: htdocs/proyecto/dashboard -> htdocs/proyecto
  livePeriodMs: 5000,
  liveWindow: 120,      // puntos de historia simulada en ?demo
  liveWindowMs: 10 * 60e3,  // la grafica en vivo guarda 10 min
};

if (location.search.includes('shot')) document.documentElement.classList.add('shot');

const $ = s => document.querySelector(s);
const $$ = s => [...document.querySelectorAll(s)];
const COLORS = { spo2: '#2b7def', hr: '#ef6a5a', bpm: '#ef6a5a', temp: '#f5a000' };
const RANGE = { spo2: [95, 100], hr: [60, 100], bpm: [60, 100], temp: [35.5, 37.5] };   // vital_ranges.hpp
const AXIS = { spo2: [85, 100, 5], hr: [40, 130, 30], bpm: [40, 130, 30], temp: [30, 40, 2] };

// ---------------------------------------------------------------- utilidades
function tween(el, to, dec) {
  if (to === null || to === undefined || Number.isNaN(to)) { el.textContent = '—'; delete el.dataset.cur; return; }
  const from = el.dataset.cur !== undefined ? parseFloat(el.dataset.cur) : to;
  el.dataset.cur = to;
  const t0 = performance.now(), ms = 900;
  const step = t => {
    // el tiempo del cuadro puede ser anterior a t0: acotado a [0, 1] para no extrapolar
    const k = Math.min(1, Math.max(0, (t - t0) / ms)), e = 1 - Math.pow(1 - k, 3);
    el.textContent = (from + (to - from) * e).toFixed(dec);
    if (k < 1) requestAnimationFrame(step);
  };
  requestAnimationFrame(step);
}
function ring(box, size, stroke, color) {
  const r = (size - stroke) / 2, c = 2 * Math.PI * r;
  box.innerHTML = `<svg class="ring" width="100%" height="100%" viewBox="0 0 ${size} ${size}">
    <circle class="track" cx="${size / 2}" cy="${size / 2}" r="${r}" fill="none" stroke-width="${stroke}"/>
    <circle class="val" cx="${size / 2}" cy="${size / 2}" r="${r}" fill="none" stroke="${color}" stroke-width="${stroke}"
      stroke-linecap="round" stroke-dasharray="${c}" stroke-dashoffset="${c}" transform="rotate(-90 ${size / 2} ${size / 2})"/></svg>
    <div class="in"><svg class="ico" viewBox="0 0 48 48"><path d="M24 6c6 8 12 15 12 22a12 12 0 0 1-24 0c0-7 6-14 12-22z"/><path d="M19 30a5 5 0 0 0 5 5"/></svg></div>`;
  const val = box.querySelector('.val');
  return f => { val.style.strokeDashoffset = c * (1 - Math.max(0, Math.min(1, f))); };
}
const pad = n => String(n).padStart(2, '0');
const hhmm = t => new Date(t).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
const isoDay = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
function ago(t) {
  const d = Math.max(0, Math.round((Date.now() - t) / 1000));
  if (d < 60) return `hace ${d} s`;
  if (d < 3600) return `hace ${Math.round(d / 60)} min`;
  if (d < 86400) return `hace ${Math.round(d / 3600)} h`;
  return `hace ${Math.round(d / 86400)} d`;
}
const ICON = {
  alert: '<path d="M24 7l19 33H5z"/><path d="M24 19v10M24 34v1"/>',
  drop: '<path d="M24 6c6 8 12 15 12 22a12 12 0 0 1-24 0c0-7 6-14 12-22z"/>',
  heart: '<path d="M24 40S8 30 8 18a8 8 0 0 1 16-2 8 8 0 0 1 16 2c0 12-16 22-16 22z"/>',
  thermo: '<path d="M20 8a4 4 0 0 1 8 0v20a8 8 0 1 1-8 0z"/><path d="M24 18v14"/>',
  person: '<circle cx="24" cy="16" r="7"/><path d="M10 40c0-8 6-13 14-13s14 5 14 13"/>',
};
const icon = (n, cls = 'ico') => `<svg class="${cls}" viewBox="0 0 48 48">${ICON[n]}</svg>`;

// ---------------------------------------------------------------- estado en vivo
const S = {
  broker: CONFIG.demo ? 'ok' : 'connecting',
  spo2: null, hr: null, finger: false, temp: null, tempStable: false,
  peak: null, fall: false, roll: 0, pitch: 0,
  dev: { hub: { online: false, worn: false }, dot: { online: false, worn: false } },
  last: 0, alerts: [],
  hist: { t: [], spo2: [], hr: [], temp: [] },
};

function pushHist(t) {
  const h = S.hist, n = h.t.length;
  if (n && t - h.t[n - 1] < 600) {    // hub y dot llegan casi juntos: un solo punto
    h.t[n - 1] = t; h.spo2[n - 1] = S.spo2; h.hr[n - 1] = S.hr; h.temp[n - 1] = S.temp;
    return;
  }
  h.t.push(t); h.spo2.push(S.spo2); h.hr.push(S.hr); h.temp.push(S.temp);
  while (h.t.length && t - h.t[0] > CONFIG.liveWindowMs) for (const k in h) h[k].shift();
}

// Payload del hub: {"device_id","serie","ts","ts_sync","finger","spo2","hr","alarm","alarm_reasons"}
function ingestHub(p) {
  S.finger = p.finger; S.spo2 = p.spo2; S.hr = p.hr; S.last = Date.now();
  for (const r of p.alarm_reasons || []) addAlert(r, p);
  pushHist(S.last); render();
}
// Payload del dot: {"temp_c","temp_stable","peak_g","fall",...} (+ "roll","pitch" si el firmware los manda)
function ingestDot(p) {
  S.temp = p.temp_c; S.tempStable = p.temp_stable; S.peak = p.peak_g; S.last = Date.now();
  if (typeof p.roll === 'number') ingestImu(p);
  if (p.fall && !S.fall) { S.fall = true; addAlert('fall', p); openFallDialog(p); }
  for (const r of p.alarm_reasons || []) if (r !== 'fall') addAlert(r, p);
  pushHist(S.last); render();
}
// reto2026/<equipo>/status/<placa>: {"online":true,"worn":true|false} o el Last Will {"online":false}
function ingestStatus(board, p) {
  S.dev[board] = { online: !!p.online, worn: !!p.online && p.worn !== false };
  render();
}
// Inclinacion del dot en grados (rapida, para el indicador)
function ingestImu(p) { S.roll = p.roll; S.pitch = p.pitch; renderAtt(); }

const ALERT_TEXT = { fall: 'Caída detectada', spo2_low: 'SpO2 baja', hr_low: 'Pulso bajo', hr_high: 'Pulso alto', temp_low: 'Temperatura baja', temp_high: 'Temperatura alta' };
function addAlert(kind, p) {
  const prev = S.alerts.find(a => a.kind === kind);
  if (prev && Date.now() - prev.t < 60000 && kind !== 'fall') return; // una por minuto basta
  const detail = kind === 'fall' ? `Impacto de ${p.peak_g} g`
    : kind.startsWith('spo2') ? `${p.spo2} %` : kind.startsWith('hr') ? `${p.hr} lpm` : `${p.temp_c} °C`;
  S.alerts.unshift({ t: Date.now(), kind, text: ALERT_TEXT[kind] || kind, detail });
  S.alerts.length = Math.min(S.alerts.length, 20);
}

function status() {
  if (S.fall) return ['bad', 'Caída detectada'];
  if (S.broker === 'connecting') return ['off', 'Conectando…'];
  if (S.broker !== 'ok') return ['off', 'Sin conexión con el servidor'];
  const { hub, dot } = S.dev;
  if (!hub.online && !dot.online) return ['off', 'Sin conexión con las placas'];
  if (!hub.online || !dot.online) return ['warn', `El ${!hub.online ? 'hub' : 'dot'} no responde`];
  if (!hub.worn || !dot.worn) return ['warn', `El ${!hub.worn ? 'hub' : 'dot'} no está puesto`];
  if (S.spo2 !== null && S.spo2 < RANGE.spo2[0]) return ['warn', 'Oxigenación baja'];
  if (S.hr !== null && (S.hr < RANGE.hr[0] || S.hr > RANGE.hr[1])) return ['warn', 'Pulso fuera de rango'];
  return ['', 'Todo en orden'];
}
function vitalState(k) {
  const v = k === 'spo2' ? S.spo2 : k === 'hr' ? S.hr : S.temp;
  if (v === null) return ['off', 'Sin lectura'];
  if (k === 'temp' && !S.tempStable) return ['warn', 'Estabilizando'];
  const [lo, hi] = RANGE[k];
  if (v < lo) return ['warn', k === 'temp' ? 'Baja' : 'Baja'];
  if (v > hi) return ['warn', 'Alta'];
  return ['', 'Normal'];
}
function devText(d) {
  if (!d.online) return ['off', 'Desconectado'];
  if (!d.worn) return ['warn', 'Conectado, no está puesto'];
  return ['', 'Conectado y puesto'];
}

// ---------------------------------------------------------------- render en vivo
const setSpo = ring($('#spo-ring'), 120, 11, COLORS.spo2);
const atts = [];

function render() {
  const [cls, txt] = status();
  $('#st-dot').className = 'dot ' + cls; $('#st-text').textContent = txt;
  $$('[data-v]').forEach(el => tween(el, S[el.dataset.v], +el.dataset.dec));
  if (S.spo2 !== null) setSpo((S.spo2 - 85) / 15);
  $$('[data-heart]').forEach(el => el.style.animationDuration = S.hr ? (60 / S.hr) + 's' : '0s');
  $$('[data-state]').forEach(el => { const [c, t] = vitalState(el.dataset.state); el.innerHTML = `<i class="dot sm ${c}"></i> ${t}`; });
  $$('[data-tstate]').forEach(el => { const [c, t] = vitalState('temp'); el.innerHTML = `<i class="dot sm ${c}"></i>${t}`; });
  if (S.temp !== null) $$('[data-tbar]').forEach(el => el.style.width = Math.max(0, Math.min(100, (S.temp - 30) * 10)) + '%');
  $$('[data-therm]').forEach(el => { const h = S.temp === null ? 0 : Math.max(0, Math.min(150, (S.temp - 30) * 15));
    el.setAttribute('y', 200 - h); el.setAttribute('height', h + 10); });
  $$('[data-peak]').forEach(el => el.textContent = S.peak === null ? '—' : S.peak.toFixed(2));
  $$('[data-peakbar]').forEach(el => { el.style.width = Math.min(100, (S.peak || 0) / 4 * 100) + '%';
    el.style.background = (S.peak || 0) > 2.5 ? 'var(--red)' : 'var(--green)'; });
  $$('[data-fallstate]').forEach(el => el.innerHTML = S.fall
    ? '<i class="dot sm bad"></i>Caída ' + hhmm(S.alerts.find(a => a.kind === 'fall').t) : '<i class="dot sm"></i>Sin caídas');
  $$('[data-dev]').forEach(el => { const [c, t] = devText(S.dev[el.dataset.dev]); el.innerHTML = `<i class="dot sm ${c}"></i>${t}`; });
  $('#alerts').innerHTML = S.alerts.length ? S.alerts.slice(0, 5).map((a, i) =>
    `<li class="${i === 0 && a.kind === 'fall' && S.fall ? 'new' : ''}">${icon(a.kind === 'fall' ? 'alert' : a.kind.startsWith('spo2') ? 'drop' : a.kind.startsWith('hr') ? 'heart' : 'thermo')}
      <div>${a.text}<span>${ago(a.t)} · ${a.detail}</span></div></li>`).join('')
    : '<li class="sub" style="display:block">Sin alertas. Aquí aparecen las caídas y los valores fuera de rango.</li>';
  liveCharts.forEach(c => c.update());
  renderRecent();
}
// Resumen de la ventana en vivo (10 min)
function renderRecent() {
  const v = k => S.hist[k].filter(x => x !== null && x !== undefined);
  const avg = a => a.length ? a.reduce((s, x) => s + x, 0) / a.length : null;
  const sp = v('spo2'), hr = v('hr'), tp = v('temp');
  const put = (k, html) => $$(`[data-r="${k}"]`).forEach(el => el.innerHTML = html);
  put('spo2avg', sp.length ? `${avg(sp).toFixed(1)}<small>%</small>` : '—');
  put('hravg', hr.length ? `${Math.round(avg(hr))}<small>lpm</small>` : '—');
  put('hrrange', hr.length ? `${Math.min(...hr)}–${Math.max(...hr)}<small>lpm</small>` : '—');
  put('tmax', tp.length ? `${Math.max(...tp).toFixed(1)}<small>°C</small>` : '—');
}

// Inclinacion del cuerpo como nivel de burbuja: la burbuja se va hacia el lado alto, como en
// un nivel de verdad. Centrada (dentro de la diana) = el cuerpo esta derecho.
const LEVEL_FULL_DEG = 30;   // a 30 grados la burbuja toca el borde
function makeAtt(box) {
  box.innerHTML = `<svg viewBox="0 0 200 200" aria-hidden="true">
      <circle class="glass" cx="100" cy="100" r="90"/>
      <line class="cross" x1="14" y1="100" x2="186" y2="100"/><line class="cross" x1="100" y1="14" x2="100" y2="186"/>
      <circle class="ringl" cx="100" cy="100" r="60"/>
      <circle class="target" cx="100" cy="100" r="26"/>
      <g class="bubble"><circle cx="100" cy="100" r="19"/><circle cx="94" cy="94" r="5" fill="#fff" opacity=".7"/></g>
    </svg>
    <div class="vals"><div><span>Lado</span><b data-roll>0°</b></div><div><span>Frente</span><b data-pitch>0°</b></div></div>`;
  const bubble = box.querySelector('.bubble'), target = box.querySelector('.target');
  return (roll, pitch) => {
    let x = -roll / LEVEL_FULL_DEG * 68, y = pitch / LEVEL_FULL_DEG * 68;
    const m = Math.hypot(x, y);
    if (m > 68) { x *= 68 / m; y *= 68 / m; }
    bubble.style.transform = `translate(${x}px, ${y}px)`;
    target.classList.toggle('ok', Math.hypot(roll, pitch) < 5);
  };
}
$$('[data-att]').forEach(b => atts.push(makeAtt(b)));
function renderAtt() {
  atts.forEach(f => f(S.roll, S.pitch));
  const r = Math.round(S.roll), p = Math.round(S.pitch);
  $$('[data-roll]').forEach(el => el.textContent = r + '°');
  $$('[data-pitch]').forEach(el => el.textContent = p + '°');
  $$('[data-rollbar]').forEach(el => el.style.width = Math.min(100, Math.abs(S.roll) / 90 * 100) + '%');
  $$('[data-pitchbar]').forEach(el => el.style.width = Math.min(100, Math.abs(S.pitch) / 90 * 100) + '%');
}

// Lineas de pulso decorativas
let ecgPhase = 0;
(function ecgLoop() {
  const small = $$('[data-ecg]'), big = $$('[data-ecg-big]');
  if (small.length) {
    let d = 'M0 22';
    for (let x = 0; x <= 300; x += 3) {
      const p = ((x + ecgPhase) % 100) / 100; let y = 22;
      if (p > .40 && p < .44) y = 14; else if (p > .44 && p < .48) y = 32; else if (p > .48 && p < .52) y = 4; else if (p > .52 && p < .56) y = 26; else if (p > .70 && p < .78) y = 18;
      d += ` L${x} ${y}`;
    }
    small.forEach(e => e.setAttribute('d', d));
  }
  if (big.length) {
    let d = '';
    for (let x = 0; x <= 300; x += 3) {
      const p = ((x + ecgPhase * 1.5) % 150) / 150; let y = 255;
      if (p > .40 && p < .43) y = 245; else if (p > .43 && p < .46) y = 267; else if (p > .46 && p < .49) y = 231; else if (p > .49 && p < .52) y = 259;
      d += (x ? ' L' : 'M') + x + ' ' + y;
    }
    big.forEach(e => e.setAttribute('d', d));
  }
  ecgPhase = (ecgPhase + 1.2) % 300;
  requestAnimationFrame(ecgLoop);
})();

// ---------------------------------------------------------------- graficas
function lineChart(el, opts) {
  const chart = echarts.init(el, null, { renderer: 'svg' });
  chart.setOption({
    animationDurationUpdate: 900, animationEasingUpdate: 'cubicOut',
    grid: { left: 36, right: 12, top: 12, bottom: opts.zoom ? 30 : 22 },
    textStyle: { fontFamily: 'Noto Sans' },
    tooltip: { trigger: 'axis', backgroundColor: '#fff', borderColor: '#e6e6e6', textStyle: { color: '#2d2d2d' },
      valueFormatter: v => v === null || v === undefined ? '—' : v + ' ' + (opts.unit || '') },
    xAxis: { type: 'time', axisLine: { show: false }, axisTick: { show: false }, splitLine: { show: false },
      axisLabel: { color: '#a3a3a3', fontSize: 11, hideOverlap: true, formatter: v => { const d = new Date(v);
        return opts.dayLabels && d.getHours() === 0 && d.getMinutes() === 0
          ? d.toLocaleDateString('es-MX', { day: 'numeric', month: 'short' }) : `${pad(d.getHours())}:${pad(d.getMinutes())}`; } } },
    yAxis: { type: 'value', axisLabel: { color: '#a3a3a3', fontSize: 11 }, splitLine: { lineStyle: { color: '#efefef' } } },
    dataZoom: opts.zoom ? [{ type: 'inside', filterMode: 'none' }] : [],
    series: [{ type: 'line', smooth: .3, symbol: 'none', connectNulls: false, data: [] }],
  });
  const setKey = k => {
    const c = COLORS[k], [mn, mx, iv] = AXIS[k], [lo, hi] = RANGE[k];
    chart.setOption({
      yAxis: { min: mn, max: mx, interval: iv },
      tooltip: { valueFormatter: v => v === null || v === undefined ? '—' : v + ' ' + ({ spo2: '%', hr: 'lpm', bpm: 'lpm', temp: '°C' })[k] },
      series: [{ lineStyle: { width: 2.4, color: c },
        areaStyle: { color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [{ offset: 0, color: c + '26' }, { offset: 1, color: c + '00' }]) },
        markArea: { silent: true, itemStyle: { color: '#28be5a12' }, data: [[{ yAxis: lo }, { yAxis: hi }]] } }],
    });
  };
  new ResizeObserver(() => chart.resize()).observe(el);
  return { chart, setKey, setData: d => chart.setOption({ series: [{ data: d }] }) };
}

const liveCharts = [];
{ // Resumen: una grafica con selector
  let key = 'spo2';
  const c = lineChart($('#live-plot'), {});
  c.setKey(key);
  liveCharts.push({ update: () => c.setData(S.hist.t.map((t, i) => [t, S.hist[key][i]])) });
  $('#live-seg').addEventListener('click', e => {
    if (!e.target.dataset.k) return;
    key = e.target.dataset.k;
    $$('#live-seg button').forEach(b => b.classList.toggle('on', b === e.target));
    c.setKey(key); liveCharts[0].update();
  });
}
// Signos: tres graficas finas apiladas
[['#s-c1', 'spo2'], ['#s-c2', 'hr'], ['#s-c3', 'temp']].forEach(([sel, k]) => {
  const c = lineChart($(sel), {});
  c.setKey(k);
  c.chart.setOption({ grid: { left: 6, right: 6, top: 8, bottom: 4 }, xAxis: { axisLabel: { show: false } }, yAxis: { axisLabel: { show: false } } });
  liveCharts.push({ update: () => c.setData(S.hist.t.map((t, i) => [t, S.hist[k][i]])) });
});

// Esfera de Signos: marcas de 85 a 100 %
const dialSet = (() => {
  const svg = $('#dial-svg'), C = 200, R = 160, A0 = 135, SPAN = 270;
  const pt = (deg, r) => [C + r * Math.cos(deg * Math.PI / 180), C + r * Math.sin(deg * Math.PI / 180)];
  let marks = '';
  for (let v = 85; v <= 100; v++) {
    const a = A0 + (v - 85) / 15 * SPAN, major = v % 5 === 0;
    const [x1, y1] = pt(a, R + 14), [x2, y2] = pt(a, R + (major ? 30 : 22));
    marks += `<line class="tick ${major ? '' : 'minor'}" x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}"/>`;
    if (major) { const [tx, ty] = pt(a, R + 44); marks += `<text class="tl" x="${tx}" y="${ty + 4}" text-anchor="middle">${v}</text>`; }
  }
  const arc = (a1, a2, r) => { const [x1, y1] = pt(a1, r), [x2, y2] = pt(a2, r); return `M${x1} ${y1} A${r} ${r} 0 ${a2 - a1 > 180 ? 1 : 0} 1 ${x2} ${y2}`; };
  const LEN = 2 * Math.PI * (R - 18) * SPAN / 360;
  svg.innerHTML = `<circle class="face" cx="${C}" cy="${C}" r="${R}"/>${marks}
    <path d="${arc(A0, A0 + SPAN, R - 18)}" fill="none" stroke="#e6e6e6" stroke-width="14" stroke-linecap="round"/>
    <path d="${arc(A0 + 10 / 15 * SPAN, A0 + SPAN, R - 18)}" fill="none" stroke="#d6f2df" stroke-width="14" stroke-linecap="round"/>
    <path id="dial-val" d="${arc(A0, A0 + SPAN, R - 18)}" fill="none" stroke="var(--blue)" stroke-width="14" stroke-linecap="round"
      stroke-dasharray="${LEN}" stroke-dashoffset="${LEN}" style="transition: stroke-dashoffset 1.2s var(--ease)"/>`;
  const el = $('#dial-val');
  return f => { el.style.strokeDashoffset = LEN * (1 - Math.max(0, Math.min(1, f))); };
})();
liveCharts.push({ update: () => { if (S.spo2 !== null) dialSet((S.spo2 - 85) / 15); } });

// ---------------------------------------------------------------- dialogo de caida
const veil = $('#veil');
function openFallDialog(p) {
  $('#dlg-p').innerHTML = `El dot registró un impacto de <b>${p.peak_g} g</b> a las ${hhmm(Date.now())}.<br>Revisa a ${$('#pac-name').textContent.split(' ')[0]} lo antes posible.`;
  veil.classList.add('on');
}
veil.addEventListener('click', e => {
  const a = e.target.dataset.a; if (!a) return;
  veil.classList.remove('on');
  if (a === 'ok') { S.fall = false; const f = S.alerts.find(x => x.kind === 'fall'); if (f) f.detail += ', atendida'; render(); }
});

// ---------------------------------------------------------------- pestanas
const VIEWS = ['resumen', 'signos', 'enfoque', 'historial'];
function show(v) {
  if (!VIEWS.includes(v)) v = 'resumen';
  $$('.tab').forEach(t => t.classList.toggle('on', t.dataset.view === v));
  $$('.view').forEach(s => s.classList.toggle('on', s.id === 'v-' + v));
  if (v === 'historial' && !hist.loaded) hist.load();
  carousel.run(v === 'enfoque');
  window.scrollTo({ top: 0 });
}
$$('.tab').forEach(t => t.addEventListener('click', () => { history.replaceState(null, '', '#' + t.dataset.view); show(t.dataset.view); }));
window.addEventListener('hashchange', () => show(location.hash.slice(1)));

// ---------------------------------------------------------------- enfoque (carrusel)
const carousel = (() => {
  const slides = $$('.slide'), cards = $$('#strip .card');
  $('#pages').innerHTML = slides.map(() => '<i></i>').join('');
  const dots = [...$('#pages').children];
  let cur = 0, timer = null, active = false;
  function go(i, manual) {
    const prev = cur; cur = (i + slides.length) % slides.length;
    slides.forEach((s, k) => { s.classList.toggle('on', k === cur); s.classList.toggle('out', k === prev && k !== cur); });
    setTimeout(() => slides[prev].classList.remove('out'), 700);
    dots.forEach((d, k) => { d.classList.toggle('on', k === cur); d.classList.toggle('done', k < cur); });
    cards.forEach((c, k) => c.classList.toggle('sel', k === cur));
    clearInterval(timer);
    if (active) timer = setInterval(() => go(cur + 1), manual ? 20000 : 9000);
  }
  dots.forEach((d, k) => d.onclick = () => go(k, true));
  cards.forEach((c, k) => c.onclick = () => go(k, true));
  // deslizar con el dedo en el celular
  let x0 = null;
  $('#stage').addEventListener('touchstart', e => x0 = e.touches[0].clientX, { passive: true });
  $('#stage').addEventListener('touchend', e => { if (x0 === null) return; const dx = e.changedTouches[0].clientX - x0;
    if (Math.abs(dx) > 50) go(cur + (dx < 0 ? 1 : -1), true); x0 = null; });
  const start = +(new URLSearchParams(location.search).get('slide') || 0);
  go(start);
  return { run(on) { active = on; go(cur); } };
})();
ring($('#art-spo2'), 300, 18, COLORS.spo2);
const artSpo = $('#art-spo2');
artSpo.style.position = 'relative';
artSpo.querySelector('svg.ring').style.cssText = 'width:min(100%,46vh);height:auto';
const setArtSpo = (() => { const val = artSpo.querySelector('.val'); const c = +val.getAttribute('stroke-dasharray');
  return f => val.style.strokeDashoffset = c * (1 - Math.max(0, Math.min(1, f))); })();
artSpo.querySelector('.in .ico').style.cssText = 'width:22%;height:22%;stroke-width:1.6';
liveCharts.push({ update: () => { if (S.spo2 !== null) setArtSpo((S.spo2 - 85) / 15); } });

// ---------------------------------------------------------------- historial
const hist = (() => {
  const charts = { spo2: lineChart($('#h-c-spo2'), { zoom: true, dayLabels: true }), bpm: lineChart($('#h-c-bpm'), { zoom: true, dayLabels: true }),
    temp: lineChart($('#h-c-temp'), { zoom: true, dayLabels: true }) };
  for (const k in charts) charts[k].setKey(k);
  let range = '7', rows = [], shown = 0;
  const q = { adulto: null, desde: null, hasta: null };

  function dates() {
    const today = new Date();
    if (range === 'custom') return [$('#h-desde').value, $('#h-hasta').value];
    const from = new Date(today); from.setDate(today.getDate() - (range === 'hoy' ? 0 : +range));
    return [isoDay(from), isoDay(today)];
  }

  async function load() {
    api.loaded = true;
    [q.desde, q.hasta] = dates();
    const url = `${CONFIG.historialUrl}?${new URLSearchParams(Object.entries(q).filter(([, v]) => v))}`;
    let data;
    try {
      const r = await fetch(url, { cache: 'no-store' });
      if (!r.ok) throw new Error(r.status);
      data = await r.json();
    } catch (err) {
      if (!CONFIG.demo) {
        $('#h-nombre').textContent = 'No se pudo leer la base de datos';
        $('#h-placas').textContent = 'Abre el dashboard desde XAMPP (Apache + MySQL) para ver el historial.';
        return;
      }
      data = demoHistory(q);
    }
    paint(data);
  }

  function paint(d) {
    $('#h-adulto').innerHTML = d.adultos.map(a => `<option value="${a.id}" ${d.adulto && a.id === d.adulto.id ? 'selected' : ''}>${a.nombre}</option>`).join('');
    if (!d.adulto) { $('#h-nombre').textContent = 'No hay adultos registrados'; return; }
    q.adulto = d.adulto.id;
    $('#h-desde').value = d.rango.desde; $('#h-hasta').value = d.rango.hasta;
    $('#h-nombre').textContent = d.adulto.nombre;
    $('#h-edad').textContent = d.adulto.edad + ' años';
    $('#h-nac').textContent = new Date(d.adulto.fechaNac + 'T12:00').toLocaleDateString('es-MX', { day: 'numeric', month: 'long', year: 'numeric' });
    $('#h-placas').innerHTML = d.dispositivos.length ? d.dispositivos.map(x =>
      `<div>${x.tipo === 'hub' ? 'Hub' : 'Dot'} · <span class="sub" style="display:inline">${x.sensores || ''}</span></div>`).join('') : '<span class="sub">Sin placa asignada</span>';
    $('#h-cuid').innerHTML = d.cuidadores.length ? d.cuidadores.map(c => `<div class="person"><div class="avatar">${c.nombre[0]}</div>
      <div>${c.nombre}<span>${c.rol[0].toUpperCase() + c.rol.slice(1)}${c.parentesco ? ' · ' + c.parentesco : ''}${c.telefonos ? ' · ' + c.telefonos : ''}</span></div>
      <span class="tag"><i class="dot sm ${c.recibeNotif ? '' : 'off'}"></i>${c.recibeNotif ? 'Avisos' : 'Sin avisos'}</span></div>`).join('')
      : '<span class="sub">Sin cuidadores registrados</span>';

    const avg = a => a.length ? a.reduce((s, x) => s + x[1], 0) / a.length : null;
    const outO = d.spo2.filter(x => x[1] < RANGE.spo2[0]).length + d.bpm.filter(x => x[1] < RANGE.bpm[0] || x[1] > RANGE.bpm[1]).length;
    const outT = d.temp.filter(x => x[1] < RANGE.temp[0] || x[1] > RANGE.temp[1]).length;
    const f = (v, n, u) => v === null ? '—' : `${v.toFixed(n)}<span class="u">${u}</span>`;
    $('#h-kpis').innerHTML = [
      ['Oxigenación promedio', f(avg(d.spo2), 1, '%'), 'normal ≥ 95 %'],
      ['Pulso promedio', f(avg(d.bpm), 0, 'lpm'), 'normal 60–100 lpm'],
      ['Temperatura promedio', f(avg(d.temp), 1, '°C'), 'normal 35.5–37.5 °C'],
      ['Fuera de rango', String(outO + outT), `de ${d.spo2.length + d.temp.length} lecturas`, outO + outT > 0],
      ['Caídas', String(d.caidas.length), 'en el periodo', d.caidas.length > 0],
    ].map(([k, v, n, al]) => `<div class="card kpi ${al ? 'alert' : ''}"><div class="label">${k}</div><div class="mid">${v}</div><div class="sub">${n}</div></div>`).join('');

    const toT = s => new Date(s).getTime();
    for (const k of ['spo2', 'bpm', 'temp']) charts[k].setData(withGaps(d[k].map(([t, v]) => [toT(t), v])));

    $('#h-falls').innerHTML = d.caidas.length ? d.caidas.map(c => {
      const t = new Date(c.t);
      return `<div class="fall">${icon('alert')}<div>${t.toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long' })}
        <span>${hhmm(t)}${c.acel ? ` · postura después: ${c.acel.map(v => v.toFixed(2)).join(', ')} g` : ''}</span></div>
        <span class="badge">${c.pico} g</span></div>`; }).join('')
      : '<div class="empty">Sin caídas en este periodo</div>';

    // Tabla: todas las lecturas, la mas reciente primero
    rows = [...d.spo2.map(([t, v]) => ({ t, spo2: v })), ...d.temp.map(([t, v]) => ({ t, temp: v }))];
    const bpmAt = new Map(d.bpm.map(([t, v]) => [t, v]));
    rows.forEach(r => { if (r.spo2 !== undefined) r.bpm = bpmAt.get(r.t); });
    rows.sort((a, b) => b.t.localeCompare(a.t));
    $('#h-count').textContent = `(${rows.length})`;
    shown = 0; $('#h-rows').innerHTML = ''; more();
  }

  // Corta la linea si no hubo lecturas por mas de 30 min
  function withGaps(pts) {
    const out = [];
    for (let i = 0; i < pts.length; i++) {
      if (i && pts[i][0] - pts[i - 1][0] > 30 * 60e3) out.push([pts[i - 1][0] + 1, null]);
      out.push(pts[i]);
    }
    return out;
  }

  function more() {
    const cell = (v, k) => v === undefined || v === null ? '<td class="n"></td>'
      : `<td class="n ${v < RANGE[k][0] || v > RANGE[k][1] ? 'out' : ''}">${v < RANGE[k][0] || v > RANGE[k][1] ? '▲ ' : ''}${v}</td>`;
    const next = rows.slice(shown, shown + 150);
    $('#h-rows').insertAdjacentHTML('beforeend', next.map(r => {
      const [f, h] = r.t.split('T');
      return `<tr><td>${new Date(f + 'T12:00').toLocaleDateString('es-MX', { day: 'numeric', month: 'short' })}</td><td>${h.slice(0, 5)}</td>
        ${cell(r.spo2, 'spo2')}${cell(r.bpm, 'bpm')}${cell(r.temp, 'temp')}</tr>`; }).join(''));
    shown += next.length;
    $('#h-more').hidden = shown >= rows.length;
  }

  $('#h-more').onclick = more;
  $('#h-adulto').onchange = e => { q.adulto = e.target.value; load(); };
  $('#h-chips').addEventListener('click', e => {
    const r = e.target.dataset.r; if (!r) return;
    range = r;
    $$('#h-chips button').forEach(b => b.classList.toggle('on', b === e.target));
    $('#h-dates').classList.toggle('on', r === 'custom');
    if (r !== 'custom') load();
  });
  ['#h-desde', '#h-hasta'].forEach(s => $(s).onchange = () => { if ($('#h-desde').value && $('#h-hasta').value) load(); });
  const api = { loaded: false, load };
  return api;
})();

// ---------------------------------------------------------------- reloj
const clock = () => $('#clock').textContent = new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
clock(); setInterval(clock, 10000);
setInterval(() => {
  $('#last').textContent = S.last ? 'Última lectura ' + ago(S.last) : 'Sin lecturas todavía';
  $('#last-dot').className = 'dot sm ' + (!S.last ? 'off' : Date.now() - S.last > 20000 ? 'warn' : '');
}, 1000);

// ================================================================ MQTT
function connectMqtt() {
  if (typeof mqtt === 'undefined') { S.broker = 'off'; render(); return; }
  const base = `reto2026/${CONFIG.equipo}`;
  const client = mqtt.connect(CONFIG.broker, {
    clientId: 'dashboard-' + Math.random().toString(16).slice(2, 10),
    reconnectPeriod: 3000, connectTimeout: 6000, clean: true,
  });
  client.on('connect', () => {
    S.broker = 'ok';
    client.subscribe([`${base}/data`, `${base}/status/+`, `${base}/imu`], { qos: 0 });
    render();
  });
  const down = () => { if (S.broker !== 'off') { S.broker = 'off'; render(); } };
  client.on('close', down);
  client.on('offline', down);
  client.on('error', down);
  client.on('message', (topic, buf) => {
    let p;
    try { p = JSON.parse(buf.toString()); } catch { return; }
    if (topic === `${base}/imu`) return ingestImu(p);
    if (topic.startsWith(`${base}/status/`)) return ingestStatus(topic.split('/').pop(), p);
    const id = String(p.device_id || '');
    if (id.endsWith('-hub')) ingestHub(p);
    else if (id.endsWith('-dot')) ingestDot(p);
  });
}

// ================================================================ DEMO (sin placas)
// Genera payloads con la misma forma que los de las placas y los mete por ingest*.
function demoLive() {
  const rnd = (a, b) => a + Math.random() * (b - a);
  let spo2 = 97.8, hr = 76, temp = 33.4, n = 0;
  // 10 min de historia previa para que las graficas no arranquen vacias
  for (let i = CONFIG.liveWindow; i > 0; i--) {
    S.hist.t.push(Date.now() - i * CONFIG.livePeriodMs);
    S.hist.spo2.push(+(97.6 + Math.sin(i / 9) * .7 + rnd(-.3, .3)).toFixed(1));
    S.hist.hr.push(Math.round(75 + Math.sin(i / 14) * 5 + rnd(-2, 2)));
    S.hist.temp.push(+(31.5 + (CONFIG.liveWindow - i) / CONFIG.liveWindow * 1.9 + rnd(-.05, .05)).toFixed(1));
  }
  S.alerts.push({ t: Date.now() - 3 * 3600e3, kind: 'fall', text: 'Caída detectada', detail: 'Impacto de 3.1 g, atendida' },
                { t: Date.now() - 26 * 3600e3, kind: 'spo2_low', text: 'SpO2 baja', detail: '93 %' });
  ingestStatus('hub', { online: true, worn: true });
  ingestStatus('dot', { online: true, worn: true });
  const tick = () => {
    spo2 = Math.min(99.6, Math.max(95.4, spo2 + rnd(-.4, .4)));
    hr = Math.min(92, Math.max(64, hr + rnd(-3, 3)));
    temp += (36.6 - temp) * .12 + rnd(-.03, .03); n++;
    ingestHub({ device_id: 'eq04-hub', finger: true, spo2: +spo2.toFixed(1), hr: Math.round(hr), alarm: false, alarm_reasons: [] });
    ingestDot({ device_id: 'eq04-dot', temp_c: +temp.toFixed(1), temp_stable: temp >= 36.3, peak_g: +rnd(1, 1.35).toFixed(2), fall: false, alarm: false, alarm_reasons: [] });
  };
  tick(); setInterval(tick, CONFIG.livePeriodMs);
  // inclinacion: vaivén lento, como alguien que respira y se acomoda
  let t = 0;
  setInterval(() => { t += .1; ingestImu({ roll: 8 * Math.sin(t / 3.1) + 3 * Math.sin(t / 1.3), pitch: 5 * Math.sin(t / 4.3) + 2 * Math.sin(t / 1.7) }); }, 100);
  if (location.search.includes('fall')) setTimeout(() =>
    ingestDot({ device_id: 'eq04-dot', temp_c: +temp.toFixed(1), temp_stable: false, peak_g: 3.42, fall: true, alarm: true, alarm_reasons: ['fall'] }), 400);
}

// Igual que database/datos_demo.sql: 3 dias, una lectura cada 10 min, una baja de SpO2 y fiebre
function demoHistory(q) {
  const adultos = [{ id: 2, nombre: 'Jose Hernandez Ruiz' }, { id: 1, nombre: 'Maria Lopez Garcia' }, { id: 3, nombre: 'Carmen Diaz' }];
  const id = +(q.adulto || 1);
  const info = { 1: ['1945-03-12', 81], 2: ['1940-07-28', 86], 3: ['1950-11-02', 76] }[id];
  const start = new Date(); start.setDate(start.getDate() - 3); start.setSeconds(0, 0); start.setMinutes(start.getMinutes() - start.getMinutes() % 10);
  const iso = t => { const d = new Date(t); return `${isoDay(d)}T${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`; };
  const inRange = s => s.slice(0, 10) >= q.desde && s.slice(0, 10) <= q.hasta;
  const spo2 = [], bpm = [], temp = [], caidas = [];
  if (id !== 3) for (let i = 0; i < 432; i++) {
    const t = start.getTime() + i * 600e3, s = iso(t);
    if (!inRange(s)) continue;
    if (id === 1) {
      const low = i >= 230 && i <= 245;
      spo2.push([s, Math.round(97 + 1.2 * Math.sin(i / 7) - (low ? 5 : 0))]);
      if (i % 9) bpm.push([s, Math.round(74 + 6 * Math.sin(i / 11) + (low ? 32 : 0))]);
      temp.push([iso(t + 30e3), +(36.4 + .25 * Math.sin(i / 18) + (i >= 300 && i <= 330 ? 1.5 * Math.sin((i - 300) / 30 * Math.PI) : 0)).toFixed(2)]);
      if (i === 238) caidas.push({ t: iso(t + 17e3), pico: 3.45, acel: [.12, -.98, .04] });
      if (i === 402) caidas.push({ t: iso(t + 17e3), pico: 2.87, acel: [.91, .15, -.31] });
    } else {
      spo2.push([s, Math.round(96 + Math.sin(i / 5))]); bpm.push([s, Math.round(68 + 5 * Math.sin(i / 13))]);
      temp.push([iso(t + 30e3), +(36.1 + .2 * Math.sin(i / 15)).toFixed(2)]);
    }
  }
  caidas.reverse();
  const cuid = {
    1: [{ nombre: 'Laura Lopez Martinez', rol: 'familiar', parentesco: 'hija', recibeNotif: true, telefonos: '8112345678, 8187654321' },
        { nombre: 'Ricardo Sanchez Torres', rol: 'enfermero', parentesco: null, recibeNotif: true, telefonos: '8111122233' },
        { nombre: 'Ana Gomez Perez', rol: 'medico', parentesco: null, recibeNotif: false, telefonos: null }],
    2: [{ nombre: 'Laura Lopez Martinez', rol: 'enfermero', parentesco: null, recibeNotif: true, telefonos: '8112345678, 8187654321' },
        { nombre: 'Ricardo Sanchez Torres', rol: 'enfermero', parentesco: null, recibeNotif: true, telefonos: '8111122233' },
        { nombre: 'Ana Gomez Perez', rol: 'medico', parentesco: null, recibeNotif: false, telefonos: null }],
    3: [{ nombre: 'Fernando Diaz Ortiz', rol: 'familiar', parentesco: 'hijo', recibeNotif: true, telefonos: '8199988877' }],
  }[id];
  const disp = { 1: [{ numSerie: 'B81F3F2C9240', tipo: 'hub', sensores: 'MAX30102' }, { numSerie: 'B81F3F2CA220', tipo: 'dot', sensores: 'TMP117, MPU6050' }],
    2: [{ numSerie: 'AAAAAAAA0001', tipo: 'hub', sensores: 'MAX30102' }, { numSerie: 'AAAAAAAA0002', tipo: 'dot', sensores: 'TMP117, MPU6050' }], 3: [] }[id];
  return { adultos, adulto: { id, nombre: adultos.find(a => a.id === id).nombre, fechaNac: info[0], edad: info[1] },
    rango: { desde: q.desde, hasta: q.hasta, hoy: isoDay(new Date()) }, dispositivos: disp, cuidadores: cuid, spo2, bpm, temp, caidas };
}

// ---------------------------------------------------------------- arranque
if (CONFIG.demo) demoLive(); else connectMqtt();
render(); renderAtt();
show(location.hash.slice(1) || 'resumen');
