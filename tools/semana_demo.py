#!/usr/bin/env python3
# Hub and dot 2026
# Imad Jared Cabrera Trejo
# Melissa Moreno Franca
#
# Llena la base con "una semana de José usando las placas", para mostrar los historicos con
# datos de varios dias. Genera lo mismo que guardarian las placas y tools/servicio_alertas.py,
# al mismo ritmo:
#   - LecturaOxi cada 15 s, LecturaTemp cada 30 s (ya estable), LecturaMov cada minuto (pico)
#     mientras trae puestas las placas: de ~7:20 a ~22:40, menos un rato al bañarse.
#   - Alerta con la regla del servicio: un valor urgente (umbrales.php) que sigue asi 15 s
#     genera alerta, y se repite cada 10 min mientras siga. Las caidas, en el momento.
#   - Una historia que se puede contar: la SpO2 va bajando poco a poco en la semana, la
#     temperatura sube los ultimos dias con una fiebre, dos bajadas de oxigenacion, una
#     bradicardia en la siesta, dos caidas (> 6 g, el umbral del servicio) y golpes que no lo fueron.
#
# Solo toca al adulto 2 (José) y sus placas de ejemplo (AAAAAAAA0001 hub, AAAAAAAA0002 dot):
# borra sus lecturas y alertas y las vuelve a generar. Las de Maria (placas reales) no se tocan.
# Termina hace 30 min por defecto: correrlo otra vez el dia de la presentacion para que
# "ultimas 24 horas" tenga datos.
#
#   python tools/semana_demo.py                  # 7 dias que terminan hace 30 min
#   python tools/semana_demo.py --fin "2026-12-03 08:30"
#   python tools/semana_demo.py --sql semana.sql # solo escribe el SQL, no lo ejecuta

import argparse, math, os, random, subprocess, sys
from datetime import datetime, timedelta

ADULTO = 2
HUB, DOT = 'AAAAAAAA0001', 'AAAAAAAA0002'
U = {'spo2Min': 90, 'bpmMin': 50, 'bpmMax': 120, 'tempMin': 35.0, 'tempMax': 38.0}  # = umbrales.php
MYSQL = r'C:\xampp\mysql\bin\mysql.exe'


def ventanas(fin, dias, rnd):
    """Intervalos [inicio, fin) en que trae puestas las placas."""
    out = []
    primero = (fin - timedelta(days=dias)).date()
    for k in range(dias + 1):
        d = datetime.combine(primero + timedelta(days=k), datetime.min.time())
        pone = d + timedelta(hours=7, minutes=20 + rnd.randint(-15, 15))
        bano = d + timedelta(hours=13, minutes=5 + rnd.randint(-10, 10))
        vuelve = bano + timedelta(minutes=35 + rnd.randint(0, 15))
        quita = d + timedelta(hours=22, minutes=40 + rnd.randint(-20, 15))
        for a, b in ((pone, bano), (vuelve, quita)):
            a, b = max(a, fin - timedelta(days=dias)), min(b, fin)
            if b > a:
                out.append((a, b))
    return out


def en(t, d, hh, mm, minutos):
    """¿t cae en el episodio que empieza el dia d (datetime.date) a las hh:mm y dura 'minutos'?"""
    ini = datetime.combine(d, datetime.min.time()) + timedelta(hours=hh, minutes=mm)
    return ini <= t < ini + timedelta(minutes=minutos), (t - ini).total_seconds() / 60 / max(minutos, 1)


def generar(fin, dias, semilla):
    rnd = random.Random(semilla)
    inicio = fin - timedelta(days=dias)
    dia = lambda k: (fin - timedelta(days=k)).date()   # k = dias antes del ultimo
    oxi, temp, mov, alertas = [], [], [], []
    caidas = [  # (momento, pico)
        (datetime.combine(dia(4), datetime.min.time()) + timedelta(hours=8, minutes=12, seconds=31), 7.84),
        (datetime.combine(dia(1), datetime.min.time()) + timedelta(hours=21, minutes=27, seconds=8), 6.61),
    ]

    for a, b in ventanas(fin, dias, rnd):
        avance = lambda t: (t - inicio).total_seconds() / (dias * 86400)   # 0 al inicio, 1 al final
        hora = lambda t: t.hour + t.minute / 60

        # ---- SpO2 y pulso cada 15 s
        t, sin_dedo = a, 0
        while t < b:
            if sin_dedo > 0:
                sin_dedo -= 1
            elif rnd.random() < 0.004:
                sin_dedo = rnd.randint(2, 12)   # se movio la correa: sin lecturas un rato
            else:
                p = avance(t)
                spo2 = 96.8 - 1.6 * p + 0.5 * math.sin(hora(t) / 3) + rnd.gauss(0, 0.6)
                bpm = 71 + 6 * math.sin((hora(t) - 9) / 24 * 2 * math.pi) + 4 * p + rnd.gauss(0, 3)
                e1, f1 = en(t, dia(4), 16, 20, 7)       # bajada de oxigenacion con taquicardia
                e2, f2 = en(t, dia(2), 21, 5, 14)       # otra, mas larga (con la fiebre)
                e3, f3 = en(t, dia(3), 14, 40, 5)       # siesta: bradicardia
                if e1:
                    spo2 = 87.5 + 2 * abs(f1 - 0.5) * 2 + rnd.gauss(0, 0.5)
                    bpm = 118 + 8 * math.sin(f1 * math.pi) + rnd.gauss(0, 2)
                if e2:
                    spo2 = 88.3 + 1.5 * abs(f2 - 0.5) * 2 + rnd.gauss(0, 0.4)
                    bpm += 14
                if e3:
                    bpm = 47 + rnd.gauss(0, 1.2)
                b_ = None if rnd.random() < 0.05 else int(round(min(max(bpm, 35), 180)))
                oxi.append((t, int(round(min(spo2, 100))), b_))
            t += timedelta(seconds=15)

        # ---- Temperatura cada 30 s, desde que se estabiliza (5 min despues de ponerla)
        t = a + timedelta(minutes=5, seconds=rnd.randint(0, 29))
        while t < b:
            p = avance(t)
            tc = 36.25 + 0.2 * math.sin((hora(t) - 10) / 24 * 2 * math.pi) + (0.45 * (p - 0.7) / 0.3 if p > 0.7 else 0)
            tc += rnd.gauss(0, 0.05)
            e, f = en(t, dia(2), 19, 0, 150)           # fiebre: sube a ~38.5 y baja en 2.5 h
            if e:
                tc += 2.1 * math.sin(f * math.pi) ** 1.5
            e, f = en(t, dia(5), 14, 12, 10)           # despues del baño, la axila aun fria
            if e:
                tc = 34.7 + 0.4 * f + rnd.gauss(0, 0.04)
            temp.append((t, round(tc, 2)))
            t += timedelta(seconds=30)

        # ---- Movimiento: pico de cada minuto
        t = a + timedelta(seconds=rnd.randint(0, 59))
        while t < b:
            r = rnd.random()
            if r < 0.70:
                pico = 1.02 + abs(rnd.gauss(0, 0.05))   # sentado, quieto
            elif r < 0.97:
                pico = 1.2 + abs(rnd.gauss(0, 0.2))     # caminando
            else:
                pico = 1.7 + abs(rnd.gauss(0, 0.3))     # se sento de golpe, se agacho
            mov.append((t, round(min(pico, 2.45), 2)))
            t += timedelta(seconds=60)

    # Golpes que NO fueron caida (abajo de CAIDA_MIN_G = 6 g del servicio, o sin cambio de postura):
    # estan en LecturaMov, sin Alerta
    for k, hh, mm, g in ((1, 11, 3, 4.37), (1, 17, 44, 3.12), (3, 10, 15, 5.21), (5, 19, 2, 2.86)):
        t = datetime.combine(dia(k), datetime.min.time()) + timedelta(hours=hh, minutes=mm, seconds=12)
        if inicio <= t < fin:
            mov.append((t, g))
    for t, g in caidas:
        if inicio <= t < fin:
            mov.append((t, g))
            alertas.append((t, 'caida', g))

    # ---- Alertas de signos vitales con la regla del servicio
    def regla(lecturas, tipo, fuera):
        desde, avisada = None, None
        for (t, v), (t_ant, _) in zip(lecturas, [(None, None)] + lecturas[:-1]):
            if v is None or not fuera(v):
                desde = None
                continue
            if desde is None or (t_ant is not None and (t - t_ant).total_seconds() > 60):
                desde = t
            if (t - desde).total_seconds() >= 15 and (avisada is None or (t - avisada).total_seconds() >= 600):
                avisada = t
                alertas.append((t, tipo, v))

    regla([(t, s) for t, s, _ in oxi], 'spo2_baja', lambda v: v < U['spo2Min'])
    regla([(t, b_) for t, _, b_ in oxi], 'pulso_bajo', lambda v: v < U['bpmMin'])
    regla([(t, b_) for t, _, b_ in oxi], 'pulso_alto', lambda v: v > U['bpmMax'])
    regla(temp, 'temp_baja', lambda v: v < U['tempMin'])
    regla(temp, 'temp_alta', lambda v: v > U['tempMax'])
    return oxi, temp, sorted(set(mov), key=lambda x: x[0]), alertas


def sql(oxi, temp, mov, alertas):
    f = lambda t: f"'{t:%Y-%m-%d}', '{t:%H:%M:%S}'"
    n = lambda v: 'NULL' if v is None else str(v)
    out = ['USE ProyectoIoT;', 'SET autocommit = 0;',
           f"DELETE FROM LecturaOxi WHERE idAdulto = {ADULTO} OR numSerie = '{HUB}';",
           f"DELETE FROM LecturaTemp WHERE idAdulto = {ADULTO} OR numSerie = '{DOT}';",
           f"DELETE FROM LecturaMov WHERE idAdulto = {ADULTO} OR numSerie = '{DOT}';",
           f'DELETE FROM Alerta WHERE idAdulto = {ADULTO};']

    def lotes(cabeza, filas):
        for i in range(0, len(filas), 1000):
            out.append(cabeza + ',\n'.join(filas[i:i + 1000]) + ';')

    vistos = set()
    def unico(t, clave):   # la llave primaria es al segundo
        while (clave, t) in vistos:
            t += timedelta(seconds=1)
        vistos.add((clave, t))
        return t

    lotes('INSERT INTO LecturaOxi (numSerie, numSensor, fecha, hora, idAdulto, spo2, bpm) VALUES\n',
          [f"('{HUB}', 1, {f(t)}, {ADULTO}, {s}, {n(b)})" for t, s, b in oxi])
    lotes('INSERT INTO LecturaTemp (numSerie, numSensor, fecha, hora, idAdulto, tempC) VALUES\n',
          [f"('{DOT}', 1, {f(t)}, {ADULTO}, {c})" for t, c in temp])
    lotes('INSERT INTO LecturaMov (numSerie, numSensor, fecha, hora, idAdulto, picoG) VALUES\n',
          [f"('{DOT}', 2, {f(unico(t, 'mov'))}, {ADULTO}, {g})" for t, g in mov])
    lotes('INSERT INTO Alerta (idAdulto, tipo, fecha, hora, valorDetectado) VALUES\n',
          [f"({ADULTO}, '{tipo}', {f(t)}, {v})" for t, tipo, v in sorted(alertas)])
    out.append('COMMIT;')
    return '\n'.join(out) + '\n'


def main():
    ap = argparse.ArgumentParser(description='Genera una semana de lecturas de José (adulto 2)')
    ap.add_argument('--fin', help='"AAAA-MM-DD HH:MM" (por defecto, hace 30 min)')
    ap.add_argument('--dias', type=int, default=7)
    ap.add_argument('--semilla', type=int, default=2026)
    ap.add_argument('--sql', help='solo escribir el SQL en este archivo')
    ap.add_argument('--mysql', default=MYSQL)
    a = ap.parse_args()

    fin = datetime.strptime(a.fin, '%Y-%m-%d %H:%M') if a.fin else datetime.now().replace(microsecond=0) - timedelta(minutes=30)
    oxi, temp, mov, alertas = generar(fin, a.dias, a.semilla)
    texto = sql(oxi, temp, mov, alertas)
    print(f'{fin - timedelta(days=a.dias):%Y-%m-%d %H:%M} a {fin:%Y-%m-%d %H:%M}: {len(oxi)} LecturaOxi, '
          f'{len(temp)} LecturaTemp, {len(mov)} LecturaMov, {len(alertas)} Alerta')
    cuenta = {}
    for _, tipo, _ in alertas:
        cuenta[tipo] = cuenta.get(tipo, 0) + 1
    print('Alertas:', ', '.join(f'{k} {v}' for k, v in sorted(cuenta.items())))
    if a.sql:
        with open(a.sql, 'w', encoding='utf-8') as fh:
            fh.write(texto)
        return
    if not os.path.exists(a.mysql):
        sys.exit(f'No encontre {a.mysql}; usa --sql y carga el archivo en phpMyAdmin')
    r = subprocess.run([a.mysql, '-u', 'root'], input=texto.encode('utf-8'), capture_output=True)
    if r.returncode:
        sys.exit(r.stderr.decode('utf-8', 'replace'))
    print('Listo: cargado en ProyectoIoT')


if __name__ == '__main__':
    main()
