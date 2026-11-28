<?php
/**
 * Planificador: coloca solo los bloques en los huecos libres de esta semana y la siguiente.
 * Orden: preparar clases (víspera) → mínimos → ideales (según «orden_prioridades»).
 * No toca nunca: bloques hechos, bloques fijados (movidos o creados a mano) ni citas fijas.
 */
declare(strict_types=1);

const ORDEN_DEF = ['oposicion:min', 'deporte:min', 'youtube:min', 'oposicion:ideal', 'deporte:ideal', 'youtube:ideal'];

final class Plan
{
    /** @var array<string, array> fecha => intervalos libres */
    public array $libre = [];
    /** @var array<int, array> bloques nuevos */
    public array $nuevos = [];
    public array $avisos = [];
    public array $usadas = [];
    public int $margen = 10;
    public string $desde;
    public string $hasta;

    public function ocupar(string $f, int $a, int $b): void
    {
        if (isset($this->libre[$f])) {
            $this->libre[$f] = restar_intervalo($this->libre[$f], $a - $this->margen, $b + $this->margen);
        }
    }

    /**
     * Busca un hueco de $dur minutos el día $f. $pref: ventanas preferidas [[a,b],…] por orden; si no caben, cualquier hueco.
     * $despues: no empezar antes de ese minuto. Devuelve el minuto de inicio o null.
     */
    public function hueco(string $f, int $dur, array $pref = [], int $despues = 0, bool $solo_pref = false): ?int
    {
        $libres = $this->libre[$f] ?? [];
        $listas = [];
        foreach ($pref as [$pa, $pb]) {
            $l = [];
            foreach ($libres as [$a, $b]) {
                $x = max($a, $pa, $despues);
                $y = min($b, $pb);
                if ($y - $x >= $dur) {
                    $l[] = $x;
                }
            }
            $listas[] = $l;
        }
        if (!$solo_pref || !$pref) {
            $l = [];
            foreach ($libres as [$a, $b]) {
                $x = max($a, $despues);
                if ($b - $x >= $dur) {
                    $l[] = $x;
                }
            }
            $listas[] = $l;
        }
        foreach ($listas as $l) {
            if ($l) {
                return $l[0];
            }
        }
        return null;
    }

    public function poner(string $f, int $ini, int $dur, string $act, string $sub, string $titulo, string $notas = '', ?string $para = null, ?string $grupo = null): array
    {
        $b = ['fecha' => $f, 'inicio' => hm($ini), 'fin' => hm($ini + $dur), 'actividad' => $act, 'subtipo' => $sub, 'titulo' => $titulo,
            'notas' => $notas, 'para' => $para, 'grupo' => $grupo, 'a' => $ini, 'b' => $ini + $dur];
        $this->nuevos[] = $b;
        $this->ocupar($f, $ini, $ini + $dur);
        return $b;
    }

    public function libres_dia(string $f): int
    {
        return minutos_libres($this->libre[$f] ?? []);
    }

    /** Minutos de una actividad ya colocados (existentes + nuevos) en un día. */
    public function carga(string $f, string $act): int
    {
        $m = 0;
        foreach ($this->nuevos as $b) {
            if ($b['fecha'] === $f && $b['actividad'] === $act) {
                $m += $b['b'] - $b['a'];
            }
        }
        foreach (filas("SELECT inicio, fin FROM bloques WHERE fecha = ? AND actividad = ? AND estado IN ('pendiente','hecho')", [$f, $act]) as $r) {
            $m += amin($r['fin']) - amin($r['inicio']);
        }
        return $m;
    }

    /** ¿Hay ya una grabación (exterior o estudio) ese día? */
    public function graba(string $f): bool
    {
        foreach ($this->nuevos as $b) {
            if ($b['fecha'] === $f && in_array($b['subtipo'], ['exterior', 'interior'], true)) {
                return true;
            }
        }
        return (bool)valor("SELECT COUNT(*) FROM bloques WHERE fecha = ? AND actividad = 'youtube' AND subtipo IN ('exterior','interior') AND estado IN ('pendiente','hecho')", [$f]);
    }

    public function nuevos_semana(string $l, string $act, ?callable $filtro = null): array
    {
        $fin = sumar_dias($l, 6);
        return array_values(array_filter($this->nuevos, fn($b) => $b['actividad'] === $act && $b['fecha'] >= $l && $b['fecha'] <= $fin && (!$filtro || $filtro($b))));
    }
}

/** Ventanas [[a,b],…] en minutos desde una lista [["HH:MM","HH:MM"],…]. */
function ventanas(array $lista): array
{
    $r = [];
    foreach ($lista as $v) {
        if (is_array($v) && count($v) === 2 && es_hora($v[0]) && es_hora($v[1])) {
            $r[] = [amin($v[0]), amin($v[1])];
        }
    }
    return $r;
}

/** Fechas entre $a y $b (incluidas). */
function rango_fechas(string $a, string $b): array
{
    $r = [];
    for ($f = $a; $f <= $b; $f = sumar_dias($f, 1)) {
        $r[] = $f;
    }
    return $r;
}

/**
 * Replanifica desde ahora hasta el domingo de la semana siguiente. Devuelve un resumen legible.
 * Por defecto es estable: los bloques automáticos que siguen siendo válidos se quedan donde están y solo se
 * coloca lo que falta. Con $desde_cero = true se recoloca todo lo automático pendiente.
 */
function planificar(bool $desde_cero = false): array
{
    $hoy = hoy();
    $ya = (int)date('G') * 60 + (int)date('i');
    $plan = new Plan();
    $plan->margen = (int)horario()['margen'];
    $plan->desde = $hoy;
    $plan->hasta = sumar_dias(lunes_de($hoy), 13);
    $ahora_hm = hm($ya);

    $pdo = db();
    $pdo->beginTransaction();
    // 1. Lo automático que no se ha empezado: se queda lo que sigue valiendo; el resto se quita (lo fijado, hecho o creado a mano no se toca)
    $cands = filas("SELECT * FROM bloques WHERE origen = 'auto' AND fijado = 0 AND estado = 'pendiente' AND (fecha > ? OR (fecha = ? AND inicio >= ?))", [$hoy, $hoy, $ahora_hm]);
    $quedan = $desde_cero ? [] : bloques_validos($cands, $hoy, $plan->hasta, $ya);
    $borrados = 0;
    foreach ($cands as $c) {
        if (!isset($quedan[(int)$c['id']])) {
            q('DELETE FROM bloques WHERE id = ?', [$c['id']]);
            $borrados++;
        }
    }

    // 2. Huecos libres de cada día
    foreach (rango_fechas($hoy, $plan->hasta) as $f) {
        $fr = dia_info($f)['franjas'];
        if ($f === $hoy) {
            $fr = restar_intervalo($fr, 0, (int)(ceil(($ya + 5) / 15) * 15));
        }
        $plan->libre[$f] = $fr;
        foreach (fijos_de($f) as $x) {
            $plan->ocupar($f, (int)$x['a'], (int)$x['b']);
        }
        // Lo cancelado también ocupa: si quitas un bloque, ese rato queda libre para ti, no para otra cosa
        foreach (filas("SELECT inicio, fin FROM bloques WHERE fecha = ? AND estado IN ('pendiente','hecho','cancelado')", [$f]) as $b) {
            $plan->ocupar($f, amin($b['inicio']), amin($b['fin']));
        }
    }

    // 3. Preparar clases: la víspera de cada día con clase (si no cabe, el día anterior)
    foreach (rango_fechas(sumar_dias($hoy, 1), sumar_dias($plan->hasta, 1)) as $d) {
        $mats = clases_de($d);
        if (!$mats || !actividad('clases')['activa']) {
            continue;
        }
        if (valor("SELECT COUNT(*) FROM bloques WHERE actividad = 'clases' AND para = ? AND estado IN ('pendiente','hecho','cancelado')", [$d])) {
            continue;
        }
        $dur = min(240, array_sum(array_map(fn($m) => (int)$m['minutos'], $mats)));
        $dur = (int)(ceil($dur / 15) * 15);
        $cods = implode(', ', array_map(fn($m) => $m['codigo'], $mats));
        $tit = 'Preparar ' . DIAS_C[(int)date('N', strtotime($d))] . ' ' . (int)substr($d, 8) . ': ' . $cods;
        $pref = ventanas(actividad('clases')['prefs']['franjas'] ?? []);
        $hecho = false;
        foreach ([sumar_dias($d, -1), sumar_dias($d, -2)] as $v) {
            if ($v < $hoy) {
                continue;
            }
            $ini = $plan->hueco($v, $dur, $pref);
            if ($ini !== null) {
                $plan->poner($v, $ini, $dur, 'clases', '', $tit, '', $d);
                $hecho = true;
                break;
            }
        }
        if (!$hecho) {
            // Lo que quepa en el mayor hueco de la víspera (mínimo 30 minutos)
            $v = max($hoy, sumar_dias($d, -1));
            $mejor = null;
            foreach ($plan->libre[$v] ?? [] as [$a, $b]) {
                if ($b - $a >= 30 && (!$mejor || $b - $a > $mejor[1] - $mejor[0])) {
                    $mejor = [$a, $b];
                }
            }
            if ($mejor && $v < $d) {
                $plan->poner($v, $mejor[0], $mejor[1] - $mejor[0], 'clases', '', $tit, 'No cabía entera: faltan ' . dur($dur - ($mejor[1] - $mejor[0])) . '.', $d);
                $plan->avisos[] = 'La preparación de las clases del ' . fecha_corta($d) . ' no cabe entera la víspera (faltan ' . dur($dur - ($mejor[1] - $mejor[0])) . ').';
            } elseif ($v < $d) {
                $plan->avisos[] = 'No hay hueco para preparar las clases del ' . fecha_corta($d) . '.';
            }
        }
    }

    // 4. Objetivos de cada semana, por prioridad
    $orden = ajuste_json('orden_prioridades', ORDEN_DEF) ?: ORDEN_DEF;
    foreach ([lunes_de($hoy), sumar_dias(lunes_de($hoy), 7)] as $l) {
        foreach ($orden as $paso) {
            [$act, $nivel] = array_pad(explode(':', (string)$paso), 2, 'min');
            if (!isset(ACTIVIDADES[$act]) || !actividad($act)['activa']) {
                continue;
            }
            match ($act) {
                'oposicion' => planificar_horas($plan, $l, $nivel),
                'deporte' => planificar_sesiones($plan, $l, $nivel),
                'youtube' => planificar_youtube($plan, $l, $nivel),
                default => null,
            };
        }
    }

    // 5. Guardar
    $ins = $pdo->prepare('INSERT INTO bloques (fecha, inicio, fin, actividad, subtipo, titulo, notas, estado, origen, fijado, para, grupo, creado) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($plan->nuevos as $b) {
        $ins->execute([$b['fecha'], $b['inicio'], $b['fin'], $b['actividad'], $b['subtipo'], $b['titulo'], $b['notas'], 'pendiente', 'auto', 0, $b['para'], $b['grupo'], ahora()]);
    }
    set_ajuste('plan_avisos', json_encode(array_values(array_unique($plan->avisos)), JSON_UNESCAPED_UNICODE));
    set_ajuste('plan_ultimo', ahora());
    $pdo->commit();
    return ['colocados' => count($plan->nuevos), 'quitados' => $borrados, 'avisos' => $plan->avisos];
}

/**
 * De los bloques automáticos pendientes, cuáles pueden quedarse donde están: caben en el tiempo libre de hoy
 * (sin chocar con citas, bloques fijados ni entre sí), siguen haciendo falta y no pasan del ideal de la semana.
 * @return array<int, true> ids que se quedan
 */
function bloques_validos(array $cands, string $hoy, string $hasta, int $ya): array
{
    $ids = array_column($cands, 'id');
    $margen = (int)horario()['margen'];
    $libre = [];
    $libre_de = function (string $f) use (&$libre, $hoy, $ya, $ids, $margen): array {
        if (!isset($libre[$f])) {
            $fr = dia_info($f)['franjas'];
            if ($f === $hoy) {
                $fr = restar_intervalo($fr, 0, $ya);
            }
            foreach (fijos_de($f) as $x) {
                $fr = restar_intervalo($fr, (int)$x['a'] - $margen, (int)$x['b'] + $margen);
            }
            foreach (filas("SELECT id, inicio, fin FROM bloques WHERE fecha = ? AND estado IN ('pendiente','hecho','cancelado')", [$f]) as $b) {
                if (!in_array($b['id'], $ids)) {
                    $fr = restar_intervalo($fr, amin($b['inicio']) - $margen, amin($b['fin']) + $margen);
                }
            }
            $libre[$f] = $fr;
        }
        return $libre[$f];
    };
    $cabe = function (array $b) use (&$libre, $libre_de, $margen): bool {
        $a = amin($b['inicio']);
        $z = amin($b['fin']);
        foreach ($libre_de($b['fecha']) as [$x, $y]) {
            if ($x <= $a && $z <= $y) {
                $libre[$b['fecha']] = restar_intervalo($libre[$b['fecha']], $a - $margen, $z + $margen);
                return true;
            }
        }
        return false;
    };
    // Lo que ya cuenta en cada semana sin estos bloques (hecho, fijado, manual o cancelado)
    $base = function (string $act, string $l) use ($ids, $hoy, $ya): float {
        $u = 0.0;
        $uni = actividad($act)['unidad'];
        foreach (filas("SELECT * FROM bloques WHERE actividad = ? AND fecha BETWEEN ? AND ? AND estado IN ('hecho','pendiente','cancelado')", [$act, $l, sumar_dias($l, 6)]) as $b) {
            if (in_array($b['id'], $ids) || ($b['estado'] === 'pendiente' && ($b['fecha'] < $hoy || ($b['fecha'] === $hoy && amin($b['fin']) <= $ya)))) {
                continue;
            }
            $u += match ($uni) {
                'horas' => (amin($b['fin']) - amin($b['inicio'])) / 60,
                'videos' => in_array($b['subtipo'], ['exterior', 'interior'], true) ? 1 : 0,
                default => 1,
            };
        }
        return $u;
    };
    $cuenta = [];
    $quedan = [];
    $grupos = [];
    $orden = ['clases' => 0, 'youtube' => 1, 'oposicion' => 3, 'deporte' => 4];
    usort($cands, function ($x, $y) use ($orden) {
        $px = ($orden[$x['actividad']] ?? 9) + ($x['actividad'] === 'youtube' && !in_array($x['subtipo'], ['exterior', 'interior'], true) ? 1 : 0);
        $py = ($orden[$y['actividad']] ?? 9) + ($y['actividad'] === 'youtube' && !in_array($y['subtipo'], ['exterior', 'interior'], true) ? 1 : 0);
        return [$px, $x['fecha'], $x['inicio']] <=> [$py, $y['fecha'], $y['inicio']];
    });
    $dep_dia = [];
    $para_ok = [];
    foreach ($cands as $b) {
        $act = $b['actividad'];
        if ($b['fecha'] > $hasta || !actividad($act)['activa']) {
            continue;
        }
        $l = lunes_de($b['fecha']);
        $k = "$act|$l";
        $cuenta[$k] ??= $base($act, $l);
        $ideal = objetivo_semana($act, $l)[1];
        $ok = match ($act) {
            'clases' => $b['para'] && $b['para'] > $b['fecha'] && clases_de($b['para']) && !isset($para_ok[$b['para']])
                && !valor("SELECT COUNT(*) FROM bloques WHERE actividad = 'clases' AND para = ? AND estado IN ('hecho','cancelado') ", [$b['para']]),
            'oposicion' => $cuenta[$k] + (amin($b['fin']) - amin($b['inicio'])) / 60 <= $ideal + 0.25,
            'deporte' => $cuenta[$k] + 1 <= $ideal && !isset($dep_dia[$b['fecha']]) && !valor("SELECT COUNT(*) FROM bloques WHERE actividad = 'deporte' AND fecha = ? AND estado IN ('hecho','pendiente') AND id NOT IN (" . implode(',', array_map('intval', $ids)) . ')', [$b['fecha']]),
            'youtube' => in_array($b['subtipo'], ['exterior', 'interior'], true)
                ? ($cuenta[$k] + 1 <= $ideal && ($b['subtipo'] !== 'exterior' || (buen_tiempo($b['fecha']) !== false && amin($b['fin']) <= ocaso($b['fecha']))))
                : ($b['grupo'] && (isset($grupos[$b['grupo']]) || valor("SELECT COUNT(*) FROM bloques WHERE grupo = ? AND subtipo IN ('exterior','interior') AND estado IN ('hecho','pendiente') AND id NOT IN (" . implode(',', array_map('intval', $ids)) . ')', [$b['grupo']]))),
            default => false,
        };
        if (!$ok || !$cabe($b)) {
            continue;
        }
        $quedan[(int)$b['id']] = true;
        if ($act === 'clases') {
            $para_ok[$b['para']] = true;
        } elseif ($act === 'deporte') {
            $dep_dia[$b['fecha']] = true;
            $cuenta[$k] += 1;
        } elseif ($act === 'oposicion') {
            $cuenta[$k] += (amin($b['fin']) - amin($b['inicio'])) / 60;
        } elseif (in_array($b['subtipo'], ['exterior', 'interior'], true)) {
            $cuenta[$k] += 1;
            $grupos[$b['grupo']] = true;
        }
    }
    return $quedan;
}

/** Días de la semana $l que caen dentro del plan. */
function dias_plan(Plan $p, string $l): array
{
    return array_values(array_filter(rango_fechas($l, sumar_dias($l, 6)), fn($f) => $f >= $p->desde && $f <= $p->hasta));
}

/** ¿Deja este bloque el tiempo libre mínimo del fin de semana? (solo se exige al colocar ideales) */
function respeta_libre(Plan $p, string $f, int $dur, string $nivel): bool
{
    if ($nivel !== 'ideal' || es_laborable($f)) {
        return true;
    }
    $min = (int)horario()['libre_finde_min'];
    $l = lunes_de($f);
    $libre = 0;
    $dias = 0;
    foreach (dias_plan($p, $l) as $d) {
        if (!es_laborable($d)) {
            $libre += $p->libres_dia($d);
            $dias++;
        }
    }
    // Si quedan menos días libres por delante, se exige la parte proporcional (sobre 2 días de fin de semana)
    $exigido = (int)round($min * min(1, $dias / 2));
    return $libre - $dur >= $exigido;
}

function pref_dia(array $prefs, string $f): array
{
    return ventanas(es_laborable($f) ? ($prefs['franjas'] ?? []) : ($prefs['finde_franjas'] ?? $prefs['franjas'] ?? []));
}

/** Oposición: horas a la semana repartidas en sesiones de «duracion» minutos. */
function planificar_horas(Plan $p, string $l, string $nivel): void
{
    $a = actividad('oposicion');
    $pg = progreso_semana('oposicion', $l);
    $obj = $nivel === 'ideal' ? $pg['ideal'] : $pg['min'];
    $puestos = array_sum(array_map(fn($b) => $b['b'] - $b['a'], $p->nuevos_semana($l, 'oposicion')));
    $falta = (int)round($obj * 60) - (int)round(($pg['hecho'] + $pg['plan'] + $pg['cancel']) * 60) - $puestos;
    $dur_s = max(30, (int)$a['duracion']);
    $max_dia = max(1, (int)$a['max_dia']);
    $dias = dias_plan($p, $l);
    $ya_partes = [];
    // Sesiones enteras: si lo que falta es al menos media sesión, se pone una sesión completa
    while ($falta >= $dur_s / 2) {
        $dur = $dur_s;
        usort($dias, fn($x, $y) => [$p->carga($x, 'oposicion'), $x] <=> [$p->carga($y, 'oposicion'), $y]);
        $ok = false;
        foreach ($dias as $f) {
            if ($p->carga($f, 'oposicion') >= $max_dia * $dur_s || !respeta_libre($p, $f, $dur, $nivel)) {
                continue;
            }
            $ini = $p->hueco($f, $dur, pref_dia($a['prefs'], $f));
            if ($ini === null) {
                continue;
            }
            $parte = siguiente_parte($ya_partes);
            $ya_partes[$parte] = ($ya_partes[$parte] ?? 0) + $dur;
            $p->poner($f, $ini, $dur, 'oposicion', $parte, 'Oposición · ' . PARTES_OPOSICION[$parte]);
            $falta -= $dur;
            $ok = true;
            break;
        }
        if (!$ok) {
            if ($nivel === 'min') {
                $p->avisos[] = 'Oposición: no caben ' . dur($falta) . ' del mínimo de la semana del ' . fecha_corta($l) . '.';
            }
            break;
        }
    }
}

/** Deporte: sesiones a la semana, como mucho «max_dia» al día y mejor en días no seguidos. */
function planificar_sesiones(Plan $p, string $l, string $nivel): void
{
    $a = actividad('deporte');
    $pg = progreso_semana('deporte', $l);
    $obj = (int)round($nivel === 'ideal' ? $pg['ideal'] : $pg['min']);
    $falta = $obj - (int)round($pg['hecho'] + $pg['plan'] + $pg['cancel']) - count($p->nuevos_semana($l, 'deporte'));
    $dur = max(15, (int)$a['duracion']);
    $dias = dias_plan($p, $l);
    while ($falta > 0) {
        $tiene = fn(string $f) => $p->carga($f, 'deporte') > 0;
        $cands = array_values(array_filter($dias, fn($f) => !$tiene($f)));
        usort($cands, function ($x, $y) use ($tiene) {
            $vx = ($tiene(sumar_dias($x, -1)) ? 1 : 0) + ($tiene(sumar_dias($x, 1)) ? 1 : 0);
            $vy = ($tiene(sumar_dias($y, -1)) ? 1 : 0) + ($tiene(sumar_dias($y, 1)) ? 1 : 0);
            return [$vx, $x] <=> [$vy, $y];
        });
        $ok = false;
        foreach ($cands as $f) {
            if (!respeta_libre($p, $f, $dur, $nivel)) {
                continue;
            }
            $ini = $p->hueco($f, $dur, pref_dia($a['prefs'], $f));
            if ($ini !== null) {
                $p->poner($f, $ini, $dur, 'deporte', '', 'Deporte' . (!empty($a['prefs']['texto']) ? ' · ' . $a['prefs']['texto'] : ''));
                $falta--;
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            if ($nivel === 'min') {
                $p->avisos[] = "Deporte: faltan $falta " . ($falta === 1 ? 'sesión' : 'sesiones') . ' del mínimo de la semana del ' . fecha_corta($l) . ' y no hay hueco.';
            }
            break;
        }
    }
}

/** YouTube: vídeos a la semana (grabar → editar → publicar). Primero termina lo ya grabado. */
function planificar_youtube(Plan $p, string $l, string $nivel): void
{
    $a = actividad('youtube');
    $pr = $a['prefs'];
    $d_edit = max(15, (int)($pr['editar_min'] ?? 60));
    $d_pub = (int)($pr['publicar_min'] ?? 15);
    $hoy = $p->desde;

    // a) Vídeos grabados sin editar (o editados sin publicar): se colocan en cuanto se pueda
    if ($nivel === 'min' && $l === lunes_de($hoy)) {
        foreach (filas("SELECT * FROM bloques WHERE actividad = 'youtube' AND subtipo IN ('exterior','interior') AND estado = 'hecho' AND grupo IS NOT NULL ORDER BY fecha") as $g) {
            $pasos = [];
            foreach (filas("SELECT subtipo, estado, fecha, fin FROM bloques WHERE grupo = ? AND estado IN ('hecho','pendiente')", [$g['grupo']]) as $r) {
                $pasos[$r['subtipo']] = $r;
            }
            foreach ($p->nuevos as $n) {
                if ($n['grupo'] === $g['grupo']) {
                    $pasos[$n['subtipo']] = $n;
                }
            }
            $tit = preg_replace('/^Grabar[^:]*:\s*/u', '', $g['titulo']);
            if (!isset($pasos['editar'])) {
                $e = colocar_tras($p, max($hoy, $g['fecha']), $d_edit, $g['fecha'] === $hoy ? amin($g['fin']) : 0, 'editar', 'Editar: ' . $tit, $g['grupo'], 4);
                if ($e && $d_pub > 0 && !isset($pasos['publicar'])) {
                    colocar_tras($p, $e['fecha'], $d_pub, $e['b'], 'publicar', 'Publicar: ' . $tit, $g['grupo'], 3);
                }
            } elseif ($d_pub > 0 && !isset($pasos['publicar'])) {
                $ed = $pasos['editar'];
                $fe = (string)$ed['fecha'];
                $ini = max($hoy, $fe);
                colocar_tras($p, $ini, $d_pub, $ini === $fe ? amin((string)$ed['fin']) : 0, 'publicar', 'Publicar: ' . $tit, $g['grupo'], 3);
            }
        }
    }

    // b) Grabaciones nuevas
    $pg = progreso_semana('youtube', $l);
    $obj = (int)round($nivel === 'ideal' ? $pg['ideal'] : $pg['min']);
    $grab_nuevas = $p->nuevos_semana($l, 'youtube', fn($b) => in_array($b['subtipo'], ['exterior', 'interior'], true));
    $falta = $obj - (int)round($pg['hecho'] + $pg['plan'] + $pg['cancel']) - count($grab_nuevas);
    $dias = dias_plan($p, $l);
    while ($falta > 0) {
        // Tipos que ya hay esta semana
        $tipos = array_column(filas("SELECT subtipo FROM bloques WHERE actividad = 'youtube' AND subtipo IN ('exterior','interior') AND estado IN ('hecho','pendiente') AND fecha BETWEEN ? AND ?", [$l, sumar_dias($l, 6)]), 'subtipo');
        foreach ($p->nuevos_semana($l, 'youtube') as $b) {
            $tipos[] = $b['subtipo'];
        }
        $pref_tipo = ($pr['minimo_tipo'] ?? 'exterior') === 'interior' ? 'interior' : 'exterior';
        $otro = $pref_tipo === 'exterior' ? 'interior' : 'exterior';
        $tipo = in_array($pref_tipo, $tipos, true) ? (in_array($otro, $tipos, true) ? 'interior' : $otro) : $pref_tipo;
        $libres = array_values(array_filter($dias, fn($f) => !es_laborable($f)));
        $ok = false;
        $intentos = $tipo === 'exterior' ? ['exterior', 'interior'] : ['interior', 'exterior'];
        foreach ($intentos as $k => $t) {
            if ($t === 'exterior') {
                $cands = array_values(array_filter($libres, fn($f) => buen_tiempo($f) !== false));
                usort($cands, fn($x, $y) => [prevision()[$x]['lluvia'] ?? 30, $x] <=> [prevision()[$y]['lluvia'] ?? 30, $y]);
                $dur = (int)($pr['exterior_min'] ?? 150);
                $win = ventanas($pr['exterior_franjas'] ?? [['09:30', '13:30']]);
                $win_dia = fn(string $f) => array_values(array_filter(array_map(fn($w) => [$w[0], min($w[1], ocaso($f) - 15)], $win), fn($w) => $w[1] > $w[0]));
                if (!$cands && $libres && $k === 0) {
                    $p->avisos[] = 'Plan B: se espera lluvia el fin de semana del ' . fecha_corta($l) . '; el vídeo de exterior pasa al estudio.';
                }
            } else {
                $cands = array_merge(array_values(array_filter($dias, 'es_laborable')), $libres);
                $dur = (int)($pr['interior_min'] ?? 90);
                $win = ventanas($pr['interior_franjas'] ?? []);
                $win_dia = fn(string $f) => $win;
            }
            foreach ($cands as $f) {
                if (!respeta_libre($p, $f, $dur, $nivel) || $p->graba($f)) {
                    continue;
                }
                $ini = $p->hueco($f, $dur, $win_dia($f), 0, $t === 'exterior');
                if ($ini === null) {
                    continue;
                }
                $sug = sugerencia_video($t, $p->usadas);
                if ($sug) {
                    $p->usadas[] = $sug['clave'];
                }
                $nombre = $sug['titulo'] ?? ($t === 'exterior' ? 'proceso completo en exterior' : 'vídeo de estudio');
                $grupo = 'v' . bin2hex(random_bytes(5));
                $p->poner($f, $ini, $dur, 'youtube', $t, ($t === 'exterior' ? 'Grabar exterior: ' : 'Grabar en el estudio: ') . $nombre, $sug ? 'Pieza del panel de Sketchingterapia: ' . $sug['clave'] : '', null, $grupo);
                $e = colocar_tras($p, sumar_dias($f, 1), $d_edit, 0, 'editar', 'Editar: ' . $nombre, $grupo, (int)($pr['editar_en_dias'] ?? 3));
                $e ??= colocar_tras($p, $f, $d_edit, $ini + $dur, 'editar', 'Editar: ' . $nombre, $grupo, 1);
                if ($e && $d_pub > 0) {
                    colocar_tras($p, $e['fecha'], $d_pub, $e['b'], 'publicar', 'Publicar: ' . $nombre, $grupo, 3);
                }
                $falta--;
                $ok = true;
                break 2;
            }
        }
        if (!$ok) {
            if ($nivel === 'min') {
                $p->avisos[] = 'YouTube: no hay hueco para grabar el vídeo mínimo de la semana del ' . fecha_corta($l) . '.';
            }
            break;
        }
    }
}

/** Coloca un paso (editar o publicar) a partir del día $f (y minuto $tras ese día), probando $dias días. */
function colocar_tras(Plan $p, string $f, int $dur, int $tras, string $sub, string $titulo, string $grupo, int $dias): ?array
{
    for ($i = 0; $i < $dias; $i++) {
        $d = sumar_dias($f, $i);
        if ($d > $p->hasta || $d < $p->desde) {
            continue;
        }
        $ini = $p->hueco($d, $dur, [], $i === 0 ? $tras : 0);
        if ($ini !== null) {
            return $p->poner($d, $ini, $dur, 'youtube', $sub, $titulo, '', null, $grupo);
        }
    }
    return null;
}

/**
 * Borra un bloque. Uno automático no se borra del todo: queda «cancelado» para que el planificador no lo
 * vuelva a poner esa semana (si es una grabación, con su edición y publicación). Uno manual se borra.
 */
function borrar_bloque(array $b): string
{
    if ($b['origen'] === 'auto' && $b['estado'] === 'pendiente') {
        if ($b['actividad'] === 'youtube' && in_array($b['subtipo'], ['exterior', 'interior'], true) && $b['grupo']) {
            q("UPDATE bloques SET estado = 'cancelado' WHERE grupo = ? AND estado = 'pendiente'", [$b['grupo']]);
        }
        q("UPDATE bloques SET estado = 'cancelado' WHERE id = ?", [$b['id']]);
        registrar('bloque', 'Quitado: ' . $b['titulo'] . ' (' . fecha_corta($b['fecha']) . ')');
        return 'Bloque quitado: ese rato queda libre y esta semana no se vuelve a poner' . ($b['actividad'] === 'youtube' && in_array($b['subtipo'], ['exterior', 'interior'], true) ? ' (ni su edición y publicación)' : '') . '.';
    }
    q('DELETE FROM bloques WHERE id = ?', [$b['id']]);
    registrar('bloque', 'Borrado: ' . $b['titulo'] . ' (' . fecha_corta($b['fecha']) . ')');
    return 'Bloque borrado.';
}

/** Pide replanificar en la siguiente página (con los datos recién guardados ya cargados). */
function pedir_replan(): void
{
    set_ajuste('replan', '1');
}

/** Tareas diarias: marcar como no hechos los bloques viejos sin marcar y replanificar (una vez al día o cuando se pida). */
function mantenimiento(): void
{
    $hoy = hoy();
    $nuevo_dia = ajuste('mant_fecha', '') !== $hoy;
    $pedido = ajuste('replan', '0') === '1';
    if (!$nuevo_dia && !$pedido) {
        return;
    }
    if ($nuevo_dia) {
        set_ajuste('mant_fecha', $hoy);
        $n = q("UPDATE bloques SET estado = 'no_hecho' WHERE estado = 'pendiente' AND fecha < ? AND actividad NOT IN ('ocio','obligacion','personal')", [sumar_dias($hoy, -3)])->rowCount();
        if ($n) {
            registrar('plan', "$n bloques de hace más de 3 días sin marcar pasan a «no hecho».");
        }
    }
    set_ajuste('replan', '0');
    if ($pedido || ajuste('plan_auto', '1') === '1') {
        planificar();
    }
}
