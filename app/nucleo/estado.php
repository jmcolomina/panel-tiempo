<?php
/** Exportación de datos (copia y sincronización con GitHub) y resumen legible para Claude. */
declare(strict_types=1);

const COPIA_FORMATO = 'tiempo-copia';

function exportar_datos(): array
{
    $d = [
        'formato' => COPIA_FORMATO,
        'version_app' => APP_VERSION,
        'esquema' => (int)ajuste('schema_version', '1'),
        'generado' => date('Y-m-d H:i:s'),
        'ultima_modificacion' => ajuste('ultima_modificacion', ''),
        'ajustes' => [],
    ];
    foreach (AJUSTES_DATOS as $k) {
        $v = ajuste($k);
        if ($v !== null) {
            $j = json_decode($v, true);
            $d['ajustes'][$k] = is_array($j) ? $j : $v;
        }
    }
    $orden = ['actividades' => 'orden', 'materias' => 'codigo', 'bloques' => 'fecha, inicio', 'fijos' => 'fecha', 'periodos' => 'desde', 'festivos' => 'fecha', 'temas' => 'numero', 'revisiones' => 'semana', 'historial' => 'id DESC LIMIT 300'];
    foreach (TABLAS_DATOS as $t) {
        $d[$t] = filas("SELECT * FROM $t ORDER BY " . $orden[$t]);
    }
    $d['plan_avisos'] = ajuste_json('plan_avisos');
    return $d;
}

function linea_bloque(array $b): string
{
    return '- ' . fecha_corta($b['fecha']) . ' ' . $b['inicio'] . '-' . $b['fin'] . ' · ' . $b['titulo'] . ' [' . $b['actividad'] . ($b['subtipo'] ? '/' . $b['subtipo'] : '') . '] '
        . ESTADOS_BLOQUE[$b['estado']] . ($b['fijado'] ? ' · fijado' : '') . ' (id ' . $b['id'] . ')';
}

function resumen_md(): string
{
    $hoy = hoy();
    $l = lunes_de($hoy);
    $o = [];
    $o[] = '# Mi tiempo · estado';
    $o[] = '';
    $o[] = 'Generado: ' . date('Y-m-d H:i') . ' (Europe/Madrid) · versión ' . APP_VERSION . ' · última modificación de datos: ' . ajuste('ultima_modificacion', '—') . ' · último plan: ' . ajuste('plan_ultimo', '—');
    $o[] = '';
    foreach (['esta semana' => $l, 'semana siguiente' => sumar_dias($l, 7), 'semana pasada' => sumar_dias($l, -7)] as $nom => $s) {
        $o[] = "## Objetivos · $nom (desde el " . fecha_corta($s) . ')';
        foreach (['oposicion', 'deporte', 'youtube'] as $a) {
            $act = actividad($a);
            $p = progreso_semana($a, $s);
            $o[] = sprintf('- %s: hecho %s · planificado %s · mínimo %s · ideal %s · estado %s', $act['nombre'], fmt_unidad($p['hecho'], $act['unidad']), fmt_unidad($p['plan'], $act['unidad']),
                fmt_unidad($p['min'], $act['unidad']), fmt_unidad($p['ideal'], $act['unidad']), $p['estado']);
        }
        $cl = (int)valor("SELECT COALESCE(SUM((CAST(substr(fin,1,2) AS INTEGER)*60+CAST(substr(fin,4,2) AS INTEGER))-(CAST(substr(inicio,1,2) AS INTEGER)*60+CAST(substr(inicio,4,2) AS INTEGER))),0) FROM bloques WHERE actividad = 'clases' AND estado = 'hecho' AND fecha BETWEEN ? AND ?", [$s, sumar_dias($s, 6)]);
        $o[] = '- Preparar clases (hecho): ' . horas($cl);
        $o[] = '';
    }
    $o[] = '## Próximos 14 días';
    foreach (rango_fechas($hoy, sumar_dias($hoy, 13)) as $f) {
        $d = dia_info($f);
        $tipo = $d['festivo'] ? 'festivo: ' . $d['festivo'] : ($d['periodo'] ? $d['periodo']['nombre'] : ($d['laborable'] ? 'laborable' : 'libre'));
        $t = prevision()[$f] ?? null;
        $o[] = '### ' . ucfirst(fecha_larga($f)) . " ($tipo) · levantarse " . hm($d['levantarse']) . ' · acostarse ' . hm($d['acostarse']) . ' · libre ' . horas(minutos_libres($d['franjas']))
            . ($t ? ' · lluvia ' . $t['lluvia'] . ' %, ' . $t['tmax'] . ' °C' : '');
        foreach (fijos_de($f) as $x) {
            $o[] = '- [cita] ' . ($x['dia_completo'] ? 'todo el día' : $x['inicio'] . '-' . $x['fin']) . ' · ' . $x['titulo'] . ' (' . $x['categoria'] . ', clave ' . ($x['clave'] ?: 'id ' . $x['id']) . ')';
        }
        foreach (filas("SELECT * FROM bloques WHERE fecha = ? AND estado <> 'cancelado' ORDER BY inicio", [$f]) as $b) {
            $o[] = linea_bloque($b);
        }
    }
    $o[] = '';
    $sin = filas("SELECT * FROM bloques WHERE estado = 'pendiente' AND fecha < ? ORDER BY fecha, inicio", [$hoy]);
    $o[] = '## Sin marcar de días anteriores (' . count($sin) . ')';
    foreach ($sin as $b) {
        $o[] = linea_bloque($b);
    }
    $o[] = '';
    $op = oposicion_resumen();
    $o[] = '## Oposición';
    $o[] = '- Fecha prevista: ' . ($op['fecha'] ?: 'sin fecha') . ($op['semanas'] !== null ? ' · quedan ' . $op['semanas'] . ' semanas' : '');
    $o[] = '- Temas: ' . implode(' · ', array_map(fn($k, $v) => ESTADOS_TEMA[$k] . " $v", array_keys($op['temas']), $op['temas'])) . ' (total ' . $op['total_temas'] . ') · ritmo necesario ' . $op['temas_semana'] . ' temas/semana';
    $o[] = '- Horas hechas: ' . horas($op['min_hecho']) . ' (' . implode(', ', array_map(fn($k, $v) => PARTES_OPOSICION[$k] . ' ' . horas($v), array_keys($op['partes']), $op['partes'])) . ')';
    $o[] = '';
    $o[] = '## Avisos';
    foreach (avisos() as $a) {
        $o[] = '- [' . $a['nivel'] . '] ' . $a['texto'];
    }
    $o[] = '';
    $o[] = '## Revisiones semanales recientes';
    foreach (filas('SELECT * FROM revisiones ORDER BY semana DESC LIMIT 4') as $r) {
        $o[] = '- Semana del ' . $r['semana'] . ': ' . ($r['valoracion'] ? $r['valoracion'] . '/5' : 'sin nota') . ($r['bien'] ? ' · bien: ' . $r['bien'] : '') . ($r['mal'] ? ' · mal: ' . $r['mal'] : '') . ($r['cambios'] ? ' · cambiar: ' . $r['cambios'] : '');
    }
    $o[] = '';
    $o[] = '## Conexiones';
    foreach (['docente' => 'Panel docente', 'sketching' => 'Panel Sketchingterapia'] as $k => $n) {
        $o[] = "- $n: " . (ajuste("remoto_{$k}_url", '') && ajuste("remoto_{$k}_token", '') ? 'configurado · última lectura correcta ' . ajuste("remoto_{$k}_ok", 'nunca') . (ajuste("remoto_{$k}_error", '') ? ' · último error ' . ajuste("remoto_{$k}_error") : '') : 'sin conectar');
    }
    $o[] = '';
    $o[] = '## Últimos cambios';
    foreach (filas('SELECT * FROM historial ORDER BY id DESC LIMIT 15') as $h) {
        $o[] = '- ' . $h['creado'] . ' · ' . $h['descripcion'];
    }
    return implode("\n", $o) . "\n";
}
