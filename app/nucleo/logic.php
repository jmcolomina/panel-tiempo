<?php
/** Lógica: tipo de cada día, franjas libres, clases, objetivos de la semana, tiempo, conexiones y avisos. */
declare(strict_types=1);

function registrar(string $tipo, string $descripcion): void
{
    q('INSERT INTO historial (creado, tipo, descripcion) VALUES (?,?,?)', [ahora(), $tipo, mb_substr($descripcion, 0, 500)]);
    q('DELETE FROM historial WHERE id NOT IN (SELECT id FROM historial ORDER BY id DESC LIMIT 1500)');
}

function marcar_modificado(): void
{
    set_ajuste('ultima_modificacion', date('Y-m-d H:i:s'));
}

function ajuste_json(string $clave, array $def = []): array
{
    $v = json_decode((string)ajuste($clave, ''), true);
    return is_array($v) ? $v : $def;
}

const HORARIO_DEF = [
    'levantarse' => ['1' => '08:00', '2' => '06:15', '3' => '08:00', '4' => '06:15', '5' => '06:15'],
    'levantarse_libre' => '08:00',
    'disponible_desde' => ['1' => '17:00', '2' => '17:00', '3' => '17:00', '4' => '17:00', '5' => '17:00'],
    'empezar_libre' => '09:30',
    'comida_libre' => ['14:00', '16:30'],
    'cena' => ['21:00', '21:45'],
    'sueno_min' => 450,
    'acostarse_max' => '23:00',
    'desconexion' => 30,
    'margen' => 10,
    'libre_finde_min' => 240,
];

function horario(): array
{
    static $h = null;
    if ($h === null) {
        $h = array_replace(HORARIO_DEF, ajuste_json('horario'));
    }
    return $h;
}

/* ---------------- Calendario: festivos, periodos y tipo de día ---------------- */

function festivos(): array
{
    static $f = null;
    if ($f === null) {
        $f = [];
        foreach (filas('SELECT fecha, descripcion FROM festivos') as $r) {
            $f[$r['fecha']] = $r['descripcion'];
        }
        foreach ((remoto('docente')['festivos'] ?? []) as $r) {
            if (!empty($r['fecha']) && ($r['tipo'] ?? '') !== 'local_otro') {
                $f[$r['fecha']] ??= (string)($r['descripcion'] ?? 'Festivo');
            }
        }
    }
    return $f;
}

function periodo_de(string $f): ?array
{
    static $ps = null;
    $ps ??= filas('SELECT * FROM periodos ORDER BY desde');
    foreach ($ps as $p) {
        if ($f >= $p['desde'] && $f <= $p['hasta']) {
            return $p;
        }
    }
    return null;
}

/** ¿Es un día de trabajo (presencial en el instituto)? */
function es_laborable(string $f): bool
{
    $n = (int)date('N', strtotime($f));
    if ($n > 5 || isset(festivos()[$f])) {
        return false;
    }
    $fin = ajuste('contrato_fin', '');
    if ($fin && $f > $fin) {
        return false;
    }
    $p = periodo_de($f);
    return !($p && $p['tipo'] === 'vacaciones');
}

function hora_levantarse(string $f): int
{
    $h = horario();
    if (es_laborable($f)) {
        $n = date('N', strtotime($f));
        return amin($h['levantarse'][$n] ?? $h['levantarse_libre']);
    }
    return amin($h['levantarse_libre']);
}

/** Hora recomendada para acostarse la noche de $f (según a qué hora toca levantarse al día siguiente). */
function hora_acostarse(string $f): int
{
    $h = horario();
    $sig = hora_levantarse(sumar_dias($f, 1));
    return min(amin($h['acostarse_max']), 1440 + $sig - (int)$h['sueno_min']);
}

/** Información del día: tipo, horas y franjas disponibles [[ini, fin], …] en minutos. */
function dia_info(string $f): array
{
    static $cache = [];
    if (isset($cache[$f])) {
        return $cache[$f];
    }
    $h = horario();
    $lab = es_laborable($f);
    $n = (int)date('N', strtotime($f));
    $acost = hora_acostarse($f);
    $fin = $acost - (int)$h['desconexion'];
    $ini = $lab ? amin($h['disponible_desde'][(string)$n] ?? '17:00') : amin($h['empezar_libre']);
    $franjas = [[$ini, $fin]];
    $quitar = [[amin($h['cena'][0]), amin($h['cena'][1])]];
    if (!$lab) {
        $quitar[] = [amin($h['comida_libre'][0]), amin($h['comida_libre'][1])];
    }
    foreach ($quitar as [$a, $b]) {
        $franjas = restar_intervalo($franjas, $a, $b);
    }
    $p = periodo_de($f);
    return $cache[$f] = [
        'fecha' => $f,
        'laborable' => $lab,
        'lectivo' => (bool)clases_de($f),
        'finde' => $n >= 6,
        'festivo' => festivos()[$f] ?? null,
        'periodo' => $p,
        'levantarse' => hora_levantarse($f),
        'acostarse' => $acost,
        'fin' => $fin,
        'franjas' => array_values(array_filter($franjas, fn($x) => $x[1] - $x[0] >= 15)),
    ];
}

/** Resta [a, b) de una lista de intervalos. */
function restar_intervalo(array $ints, int $a, int $b): array
{
    $r = [];
    foreach ($ints as [$x, $y]) {
        if ($b <= $x || $a >= $y) {
            $r[] = [$x, $y];
            continue;
        }
        if ($a > $x) {
            $r[] = [$x, $a];
        }
        if ($b < $y) {
            $r[] = [$b, $y];
        }
    }
    return $r;
}

function minutos_libres(array $ints): int
{
    return array_sum(array_map(fn($x) => $x[1] - $x[0], $ints));
}

/* ---------------- Clases ---------------- */

/** Materias con clase el día $f: [[codigo, nombre, minutos], …]. Usa el panel docente si está conectado. */
function clases_de(string $f): array
{
    static $mat = null, $por_fecha = null;
    if ($mat === null) {
        $mat = [];
        foreach (filas('SELECT * FROM materias WHERE activa = 1') as $m) {
            $mat[$m['codigo']] = $m;
        }
        $doc = remoto('docente');
        if ($doc && !empty($doc['sesiones'])) {
            $cod = [];
            foreach ($doc['materias'] ?? [] as $m) {
                $cod[(int)$m['id']] = (string)$m['codigo'];
            }
            $por_fecha = [];
            foreach ($doc['sesiones'] as $s) {
                if (($s['estado'] ?? '') === 'perdida') {
                    continue;
                }
                $c = $cod[(int)($s['materia_id'] ?? 0)] ?? '';
                if ($c !== '' && isset($mat[$c])) {
                    $por_fecha[$s['fecha']][$c] = true;
                }
            }
        }
    }
    if (!es_laborable($f) || isset(festivos()[$f])) {
        return [];
    }
    $p = periodo_de($f);
    if ($p && $p['tipo'] === 'sin_clases') {
        return [];
    }
    $r = [];
    if ($por_fecha !== null) {
        foreach (array_keys($por_fecha[$f] ?? []) as $c) {
            $r[] = $mat[$c];
        }
        return $r;
    }
    $ini = ajuste('curso_inicio', '');
    if ($ini && $f < $ini) {
        return [];
    }
    $n = date('N', strtotime($f));
    foreach ($mat as $m) {
        $dias = array_filter(explode(',', (string)$m['dias']));
        if (in_array($n, $dias, true) && (!$m['fin_clases'] || $f <= $m['fin_clases'])) {
            $r[] = $m;
        }
    }
    return $r;
}

/* ---------------- Actividades y objetivos ---------------- */

function actividades(): array
{
    static $a = null;
    if ($a === null) {
        $a = [];
        foreach (filas('SELECT * FROM actividades ORDER BY orden, clave') as $r) {
            $r['prefs'] = json_decode((string)$r['prefs'], true) ?: [];
            $a[$r['clave']] = $r;
        }
    }
    return $a;
}

function actividad(string $c): array
{
    return actividades()[$c] ?? ['clave' => $c, 'nombre' => ACTIVIDADES[$c] ?? $c, 'color' => '#6b7280', 'unidad' => 'horas', 'min_semana' => 0, 'ideal_semana' => 0, 'duracion' => 60, 'max_dia' => 1, 'prefs' => [], 'activa' => 1];
}

function color_act(string $c): string
{
    $col = (string)(actividades()[$c]['color'] ?? '');
    if (preg_match('/^#[0-9a-fA-F]{6}$/', $col)) {
        return $col;
    }
    return ['ocio' => '#d99a1e', 'obligacion' => '#6b7280', 'personal' => '#8a8f98', 'libre' => '#9aa5b1'][$c] ?? '#6b7280';
}

/** Objetivo [min, ideal] de una actividad en la semana que empieza el lunes $l (los periodos pueden cambiarlo). */
function objetivo_semana(string $act, string $l): array
{
    $a = actividad($act);
    $min = (float)$a['min_semana'];
    $ideal = (float)$a['ideal_semana'];
    // Periodo especial: si cubre 4 días o más de la semana, manda su objetivo
    $cuenta = [];
    for ($i = 0; $i < 7; $i++) {
        $p = periodo_de(sumar_dias($l, $i));
        if ($p) {
            $cuenta[$p['id']] = ($cuenta[$p['id']] ?? 0) + 1;
        }
    }
    arsort($cuenta);
    if ($cuenta && reset($cuenta) >= 4) {
        $p = fila('SELECT * FROM periodos WHERE id = ?', [array_key_first($cuenta)]);
        $o = json_decode((string)($p['objetivos'] ?? '{}'), true) ?: [];
        if (isset($o[$act]) && is_array($o[$act]) && count($o[$act]) === 2) {
            [$min, $ideal] = [(float)$o[$act][0], (float)$o[$act][1]];
        }
    }
    // Semana en la que se instaló la app: solo cuenta la parte que queda
    $inst = substr((string)ajuste('instalado', ''), 0, 10);
    if ($inst && $inst > $l && $inst <= sumar_dias($l, 6)) {
        $fac = (dias_entre($inst, sumar_dias($l, 6)) + 1) / 7;
        $red = fn(float $v) => $a['unidad'] === 'horas' ? round($v * $fac * 2) / 2 : round($v * $fac);
        [$min, $ideal] = [$red($min), $red($ideal)];
    }
    return [$min, max($min, $ideal)];
}

/** Cuánto lleva una actividad en la semana: hecho y planificado (pendiente desde ahora) en su unidad. */
function progreso_semana(string $act, string $l): array
{
    $fin = sumar_dias($l, 6);
    $a = actividad($act);
    $hoy = hoy();
    $ahora = date('H:i');
    $hecho = 0.0;
    $plan = 0.0;
    $min_hecho = 0;
    $min_plan = 0;
    $cancel = 0.0;
    foreach (filas("SELECT * FROM bloques WHERE actividad = ? AND fecha BETWEEN ? AND ? AND estado IN ('hecho','pendiente','cancelado')", [$act, $l, $fin]) as $b) {
        $m = amin($b['fin']) - amin($b['inicio']);
        $u = match ($a['unidad']) {
            'horas' => $m / 60,
            'videos' => in_array($b['subtipo'], ['exterior', 'interior'], true) ? 1 : 0,
            default => 1,
        };
        if ($b['estado'] === 'cancelado') {
            $cancel += $u; // quitado a propósito esta semana: el planificador no lo repone
        } elseif ($b['estado'] === 'hecho') {
            $hecho += $u;
            $min_hecho += $m;
        } elseif ($b['fecha'] > $hoy || ($b['fecha'] === $hoy && $b['fin'] > $ahora)) {
            $plan += $u;
            $min_plan += $m;
        }
    }
    [$min, $ideal] = objetivo_semana($act, $l);
    return ['hecho' => $hecho, 'plan' => $plan, 'cancel' => $cancel, 'min' => $min, 'ideal' => $ideal, 'min_hecho' => $min_hecho, 'min_plan' => $min_plan,
        'estado' => $hecho >= $ideal && $ideal > 0 ? 'ideal' : ($hecho >= $min ? 'minimo' : ($hecho + $plan >= $min ? 'en_camino' : 'riesgo'))];
}

function fmt_unidad(float $v, string $unidad): string
{
    $n = str_replace('.', ',', (string)(round($v, 1) == (int)round($v, 1) ? (int)round($v, 1) : round($v, 1)));
    return match ($unidad) {
        'horas' => "$n h",
        'videos' => $n . ($n === '1' ? ' vídeo' : ' vídeos'),
        default => $n . ($n === '1' ? ' sesión' : ' sesiones'),
    };
}

/* ---------------- Citas fijas (ocio, obligaciones) ---------------- */

/** Citas fijas que tocan el día $f, con su intervalo en minutos (día completo = todo el día). */
function fijos_de(string $f): array
{
    $r = [];
    foreach (filas('SELECT * FROM fijos WHERE fecha <= ? AND COALESCE(NULLIF(fecha_fin, \'\'), fecha) >= ? ORDER BY inicio', [$f, $f]) as $x) {
        $multi = $x['fecha_fin'] && $x['fecha_fin'] > $x['fecha'];
        if ($x['dia_completo'] || !es_hora($x['inicio']) || !es_hora($x['fin'])) {
            $x['a'] = 0;
            $x['b'] = 1440;
            $x['dia_completo'] = 1;
        } else {
            // En varios días con horas: del inicio del primero al fin del último
            $x['a'] = ($multi && $f > $x['fecha']) ? 0 : amin($x['inicio']);
            $x['b'] = ($multi && $f < $x['fecha_fin']) ? 1440 : amin($x['fin']);
        }
        $r[] = $x;
    }
    return $r;
}

/* ---------------- Conexiones con los otros paneles ---------------- */

/** Datos de otro panel (docente | sketching) leídos de su estado.php, con caché de 60 minutos. null si no hay conexión. */
function remoto(string $cual, bool $forzar = false): ?array
{
    static $mem = [];
    if (!$forzar && array_key_exists($cual, $mem)) {
        return $mem[$cual];
    }
    $url = (string)ajuste("remoto_{$cual}_url", '');
    $tok = (string)ajuste("remoto_{$cual}_token", '');
    if ($url === '' || $tok === '' || getenv('PANEL_SIN_RED')) {
        return $mem[$cual] = remoto_cache($cual);
    }
    $cache = config()['storage'] . "/cache_$cual.json";
    if (!$forzar && is_file($cache) && filemtime($cache) > time() - 3600) {
        return $mem[$cual] = remoto_cache($cual);
    }
    $json = http_get(rtrim($url, '/') . '/estado.php?formato=json', ['X-Panel-Token: ' . $tok]);
    $d = $json ? json_decode($json, true) : null;
    if (is_array($d) && !empty($d['formato'])) {
        @file_put_contents($cache, $json, LOCK_EX);
        set_ajuste("remoto_{$cual}_ok", ahora());
        set_ajuste("remoto_{$cual}_error", '');
        return $mem[$cual] = $d;
    }
    set_ajuste("remoto_{$cual}_error", ahora());
    @touch($cache); // no reintentar en cada página: la caché vieja vale una hora más
    return $mem[$cual] = remoto_cache($cual);
}

function remoto_cache(string $cual): ?array
{
    $f = (config()['storage'] ?? '') . "/cache_$cual.json";
    if (!is_file($f)) {
        return null;
    }
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : null;
}

function http_get(string $url, array $cab = [], int $timeout = 6): ?string
{
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => $cab, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'MiTiempo/' . APP_VERSION]);
        $r = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return ($r !== false && $code === 200) ? (string)$r : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => implode("\r\n", $cab), 'ignore_errors' => false]]);
    $r = @file_get_contents($url, false, $ctx);
    return $r === false ? null : $r;
}

/** Próximo vídeo pendiente en el panel de Sketchingterapia para un tipo de grabación (exterior → proceso; estudio → estudio/técnico/reseña). */
function sugerencia_video(string $paso, array $usadas = []): ?array
{
    $d = remoto('sketching');
    if (!$d) {
        return null;
    }
    $tipos = $paso === 'exterior' ? ['proceso'] : ['estudio', 'tecnico', 'resena'];
    $cands = [];
    $fecha_grabar = [];
    foreach ($d['acciones'] ?? [] as $a) {
        if (($a['tipo'] ?? '') === 'grabar' && ($a['estado'] ?? '') === 'pendiente' && $a['pieza_id']) {
            $fecha_grabar[(int)$a['pieza_id']] = (string)$a['fecha'];
        }
    }
    foreach ($d['piezas'] ?? [] as $p) {
        if (!in_array($p['tipo'] ?? '', $tipos, true) || !in_array($p['estado'] ?? '', ['planificada', 'idea'], true) || in_array($p['clave'], $usadas, true)) {
            continue;
        }
        $cands[] = $p + ['_orden' => ($fecha_grabar[(int)$p['id']] ?? '9999') . ($p['estado'] === 'planificada' ? '0' : '1') . (int)($p['prioridad'] ?? 2)];
    }
    usort($cands, fn($x, $y) => strcmp($x['_orden'], $y['_orden']));
    return $cands[0] ?? null;
}

/* ---------------- Previsión del tiempo (Open-Meteo, sin clave) ---------------- */

/** fecha => ['lluvia' => % máx., 'tmax' => °C, 'codigo' => WMO]. Caché de 3 horas. */
function prevision(): array
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $cache = ajuste_json('tiempo_cache');
    if (($cache['t'] ?? 0) > time() - 3 * 3600 || getenv('PANEL_SIN_RED')) {
        return $p = $cache['dias'] ?? [];
    }
    $u = ajuste_json('ubicacion', ['nombre' => 'Cáceres', 'lat' => 39.4753, 'lon' => -6.3724]);
    $url = 'https://api.open-meteo.com/v1/forecast?latitude=' . (float)$u['lat'] . '&longitude=' . (float)$u['lon']
        . '&daily=precipitation_probability_max,temperature_2m_max,weather_code,sunset&timezone=Europe%2FMadrid&forecast_days=14';
    $j = json_decode((string)http_get($url, [], 5), true);
    $dias = [];
    if (isset($j['daily']['time'])) {
        foreach ($j['daily']['time'] as $i => $f) {
            $dias[$f] = ['lluvia' => (int)($j['daily']['precipitation_probability_max'][$i] ?? 0), 'tmax' => (int)round((float)($j['daily']['temperature_2m_max'][$i] ?? 0)), 'codigo' => (int)($j['daily']['weather_code'][$i] ?? 0), 'ocaso' => substr((string)($j['daily']['sunset'][$i] ?? ''), 11, 5)];
        }
        set_ajuste('tiempo_cache', json_encode(['t' => time(), 'dias' => $dias]));
    } else {
        set_ajuste('tiempo_cache', json_encode(['t' => time() - 2 * 3600, 'dias' => $cache['dias'] ?? []])); // reintento en 1 h
        $dias = $cache['dias'] ?? [];
    }
    return $p = $dias;
}

function icono_tiempo(int $codigo): string
{
    return match (true) {
        $codigo === 0 => '☀️',
        $codigo <= 2 => '🌤️',
        $codigo === 3 => '☁️',
        $codigo <= 48 => '🌫️',
        $codigo <= 67, $codigo >= 80 && $codigo <= 82 => '🌧️',
        $codigo <= 77, $codigo === 85, $codigo === 86 => '❄️',
        default => '⛈️',
    };
}

/** Hora de la puesta de sol (minutos). Con previsión, la real; si no, una aproximación para Cáceres por mes. */
function ocaso(string $f): int
{
    $o = prevision()[$f]['ocaso'] ?? '';
    if (es_hora($o)) {
        return amin($o);
    }
    $aprox = [1 => '18:10', 2 => '18:45', 3 => '19:20', 4 => '20:45', 5 => '21:15', 6 => '21:45', 7 => '21:45', 8 => '21:15', 9 => '20:30', 10 => '19:30', 11 => '18:00', 12 => '17:50'];
    return amin($aprox[(int)substr($f, 5, 2)]);
}

/** ¿Se puede grabar en exterior ese día? null = sin previsión. */
function buen_tiempo(string $f): ?bool
{
    $p = prevision()[$f] ?? null;
    if (!$p) {
        return null;
    }
    $max = (int)(actividad('youtube')['prefs']['lluvia_max'] ?? 40);
    return $p['lluvia'] <= $max;
}

/* ---------------- Oposición ---------------- */

function oposicion_resumen(): array
{
    $fecha = (string)ajuste('oposicion_fecha', '');
    $hoy = hoy();
    $semanas = $fecha ? max(0, (int)ceil(dias_entre($hoy, $fecha) / 7)) : null;
    $temas = filas('SELECT estado, COUNT(*) n FROM temas GROUP BY estado');
    $por = array_fill_keys(array_keys(ESTADOS_TEMA), 0);
    foreach ($temas as $t) {
        $por[$t['estado']] = (int)$t['n'];
    }
    $total = array_sum($por);
    $min_hecho = (int)valor("SELECT COALESCE(SUM((CAST(substr(fin,1,2) AS INTEGER)*60+CAST(substr(fin,4,2) AS INTEGER))-(CAST(substr(inicio,1,2) AS INTEGER)*60+CAST(substr(inicio,4,2) AS INTEGER))),0) FROM bloques WHERE actividad = 'oposicion' AND estado = 'hecho'");
    $partes = [];
    foreach (array_keys(PARTES_OPOSICION) as $k) {
        $partes[$k] = (int)valor("SELECT COALESCE(SUM((CAST(substr(fin,1,2) AS INTEGER)*60+CAST(substr(fin,4,2) AS INTEGER))-(CAST(substr(inicio,1,2) AS INTEGER)*60+CAST(substr(inicio,4,2) AS INTEGER))),0) FROM bloques WHERE actividad = 'oposicion' AND estado = 'hecho' AND subtipo = ?", [$k]);
    }
    $sin_estudiar = $por['pendiente'];
    return [
        'fecha' => $fecha, 'semanas' => $semanas, 'temas' => $por, 'total_temas' => $total,
        'temas_semana' => ($semanas && $sin_estudiar) ? round($sin_estudiar / max(1, $semanas - 2), 1) : 0, // deja 2 semanas finales de repaso
        'min_hecho' => $min_hecho, 'partes' => $partes,
    ];
}

/** Parte de la oposición a la que le toca el siguiente bloque (la que más se aleja de su porcentaje). */
function siguiente_parte(array $ya): string
{
    $pct = actividad('oposicion')['prefs']['partes'] ?? ['practica' => 60, 'temario' => 30, 'programacion' => 10];
    $tot = array_sum($pct) ?: 1;
    $hechos = oposicion_resumen()['partes'];
    foreach ($ya as $k => $m) {
        $hechos[$k] = ($hechos[$k] ?? 0) + $m;
    }
    $suma = array_sum($hechos) + 60;
    $mejor = 'practica';
    $deficit = -INF;
    foreach ($pct as $k => $p) {
        if ($p <= 0 || !isset(PARTES_OPOSICION[$k])) {
            continue;
        }
        $d = $p / $tot * $suma - ($hechos[$k] ?? 0);
        if ($d > $deficit) {
            [$deficit, $mejor] = [$d, $k];
        }
    }
    return $mejor;
}

/* ---------------- Avisos ---------------- */

function avisos(): array
{
    static $av = null;
    if ($av !== null) {
        return $av;
    }
    $av = [];
    $add = function (string $nivel, string $texto, string $enlace = '') use (&$av) {
        $av[] = ['nivel' => $nivel, 'texto' => $texto, 'enlace' => $enlace];
    };
    $hoy = hoy();
    $l = lunes_de($hoy);
    $n = (int)date('N');
    // Sin marcar de días anteriores
    $sin = (int)valor("SELECT COUNT(*) FROM bloques WHERE estado = 'pendiente' AND fecha < ? AND actividad NOT IN ('ocio','obligacion','personal')", [$hoy]);
    if ($sin) {
        $add('alto', "Tienes $sin " . ($sin === 1 ? 'bloque' : 'bloques') . ' de días anteriores sin marcar: dime si los hiciste para que la semana se recoloque bien.', url('hoy') . '#sin-marcar');
    }
    // Objetivos de la semana en riesgo
    foreach (['oposicion', 'deporte', 'youtube'] as $a) {
        $act = actividad($a);
        if (!$act['activa']) {
            continue;
        }
        $p = progreso_semana($a, $l);
        if ($p['estado'] === 'riesgo' && $p['min'] > 0) {
            $falta = $p['min'] - $p['hecho'] - $p['plan'];
            $add($n >= 5 ? 'alto' : 'medio', $act['nombre'] . ': con lo planificado no llegas al mínimo de la semana (faltan ' . fmt_unidad($falta, $act['unidad']) . '). Libera un hueco o pulsa «Replanificar».', url('semana'));
        }
    }
    // Tiempo para el exterior del fin de semana
    $sab = sumar_dias($l, 5);
    if ($n <= 6 && $n >= 3) {
        $ext = fila("SELECT * FROM bloques WHERE actividad = 'youtube' AND subtipo = 'exterior' AND estado = 'pendiente' AND fecha BETWEEN ? AND ?", [max($hoy, $sab), sumar_dias($sab, 1)]);
        if ($ext && buen_tiempo($ext['fecha']) === false) {
            $add('medio', 'Previsión de lluvia el ' . fecha_corta($ext['fecha']) . ' (' . (prevision()[$ext['fecha']]['lluvia'] ?? '?') . ' %): la grabación de exterior está en riesgo. Plan B: grabar en el estudio.', url('semana'));
        }
    }
    // Plan: lo que no cupo
    foreach (ajuste_json('plan_avisos') as $t) {
        $add('medio', (string)$t, url('semana'));
    }
    // Oposición: ritmo
    $o = oposicion_resumen();
    if ($o['semanas'] !== null && $o['semanas'] <= 12 && $o['temas']['pendiente'] > 0) {
        $add('medio', 'Oposición: quedan ' . $o['semanas'] . ' semanas y ' . $o['temas']['pendiente'] . ' temas sin estudiar (' . str_replace('.', ',', (string)$o['temas_semana']) . ' por semana).', url('oposicion'));
    }
    // Conexiones
    foreach (['docente' => 'panel docente', 'sketching' => 'panel de Sketchingterapia'] as $k => $nom) {
        $err = ajuste("remoto_{$k}_error", '');
        if ($err && $err > (string)ajuste("remoto_{$k}_ok", '') && ajuste("remoto_{$k}_url", '')) {
            $add('bajo', "No consigo leer el $nom desde el $err. Uso los últimos datos que tengo.", url('ajustes') . '#conexiones');
        }
    }
    // Revisión semanal pendiente (domingo o lunes)
    $sem_ant = sumar_dias($l, -7);
    if ($n === 7 && !valor('SELECT cerrada_el FROM revisiones WHERE semana = ?', [$l])) {
        $add('medio', 'Es domingo: haz la revisión de la semana (10 minutos) y deja planificada la siguiente.', url('revision', ['s' => $l]));
    } elseif ($n === 1 && !valor('SELECT cerrada_el FROM revisiones WHERE semana = ?', [$sem_ant])) {
        $add('bajo', 'Te quedó sin hacer la revisión de la semana pasada.', url('revision', ['s' => $sem_ant]));
    }
    return $av;
}
