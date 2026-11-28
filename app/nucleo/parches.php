<?php
/**
 * Paquetes de actualización de datos («parches»). Formato en docs/PARCHES.md.
 * Regla: un paquete no toca los datos vivos de Jose (bloques hechos o no hechos, revisiones semanales,
 * estado de los temas) salvo que la operación lo diga expresamente. Tras aplicarlo, se replanifica.
 */
declare(strict_types=1);

const PARCHE_FORMATO = 'tiempo-parche';

class ParcheError extends RuntimeException {}

/** @return array{titulo:string, descripcion:string, cambios:string[], avisos:string[]} */
function aplicar_parche(array $p, bool $simular): array
{
    if (($p['formato'] ?? '') !== PARCHE_FORMATO) {
        throw new ParcheError('El archivo no es un paquete de actualización de Mi tiempo.');
    }
    if (version_compare(APP_VERSION, (string)($p['requiere_version'] ?? '1.0.0'), '<')) {
        throw new ParcheError('Este paquete necesita la versión ' . $p['requiere_version'] . ' del panel (tienes la ' . APP_VERSION . ').');
    }
    $ops = $p['operaciones'] ?? null;
    if (!is_array($ops) || !$ops) {
        throw new ParcheError('El paquete no contiene operaciones.');
    }
    $avisos = [];
    if (!empty($p['basado_en'])) {
        $ult = (string)ajuste('ultima_modificacion', '');
        if ($ult !== '' && $ult > (string)$p['basado_en']) {
            $avisos[] = 'El paquete se preparó con los datos del ' . $p['basado_en'] . ' y el panel ha cambiado después (' . $ult . '). Revisa la lista de cambios.';
        }
    }
    $pdo = db();
    $pdo->beginTransaction();
    $cambios = [];
    try {
        foreach (array_values($ops) as $i => $op) {
            if (!is_array($op) || empty($op['op'])) {
                throw new ParcheError('Operación nº ' . ($i + 1) . ' sin tipo («op»).');
            }
            $fn = 'op_' . preg_replace('/[^a-z_]/', '', (string)$op['op']);
            if (!function_exists($fn)) {
                throw new ParcheError('Operación nº ' . ($i + 1) . ': tipo desconocido «' . $op['op'] . '».');
            }
            try {
                foreach ((array)$fn($op) as $linea) {
                    $cambios[] = $linea;
                }
            } catch (ParcheError $e) {
                throw new ParcheError('Operación nº ' . ($i + 1) . ' (' . $op['op'] . '): ' . $e->getMessage());
            }
        }
        $simular ? $pdo->rollBack() : $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if (!$simular) {
        despues_de_parche();
    }
    return ['titulo' => (string)($p['titulo'] ?? 'Actualización'), 'descripcion' => (string)($p['descripcion'] ?? ''), 'cambios' => $cambios, 'avisos' => $avisos];
}

/* ---------- utilidades ---------- */

function pfecha(array $op, string $k): ?string
{
    if (!array_key_exists($k, $op) || $op[$k] === null || $op[$k] === '') {
        return null;
    }
    if (!es_fecha((string)$op[$k])) {
        throw new ParcheError("«{$k}» debe ser una fecha AAAA-MM-DD.");
    }
    return (string)$op[$k];
}

function pclave(array $op): string
{
    $c = (string)($op['clave'] ?? '');
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,80}$/', $c)) {
        throw new ParcheError('falta una «clave» válida (minúsculas, números, guiones).');
    }
    return $c;
}

function penum(array $op, string $k, array $lista, $def)
{
    if (!array_key_exists($k, $op)) {
        return $def;
    }
    if (!array_key_exists($op[$k], $lista)) {
        throw new ParcheError("«{$k}» = «{$op[$k]}» no es válido (" . implode(', ', array_keys($lista)) . ').');
    }
    return $op[$k];
}

/**
 * Inserta o actualiza una fila por clave. Solo se escriben los campos presentes en la operación.
 * @param array $campos campo => tipo ('t' texto, 'i' entero, 'f' real, 'd' fecha, 'u' url, o array enum)
 */
function upsert_clave(string $tabla, array $op, array $campos, string $nombre, array $extra_nueva = []): array
{
    $clave = pclave($op);
    $fila = fila("SELECT * FROM $tabla WHERE clave = ?", [$clave]);
    $set = [];
    foreach ($campos as $c => $t) {
        if (!array_key_exists($c, $op)) {
            continue;
        }
        $v = $op[$c];
        if (is_array($t)) {
            $v = penum($op, $c, $t, null);
        } elseif ($t === 'd') {
            $v = pfecha($op, $c);
        } elseif ($t === 'i') {
            $v = $v === null || $v === '' ? null : (int)$v;
        } elseif ($t === 'f') {
            $v = $v === null || $v === '' ? null : (float)$v;
        } elseif ($t === 'u') {
            $v = url_segura((string)$v);
        } else {
            $v = (string)$v;
        }
        $set[$c] = $v;
    }
    if ($fila) {
        if (!$set) {
            return [];
        }
        q("UPDATE $tabla SET " . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE id = ?', [...array_values($set), $fila['id']]);
        return ["Cambio en $nombre: " . ($set['titulo'] ?? $set['nombre'] ?? $fila['titulo'] ?? $fila['nombre'] ?? $clave) . ' (' . implode(', ', array_keys($set)) . ')'];
    }
    $set = ['clave' => $clave] + $set + $extra_nueva;
    q("INSERT INTO $tabla (" . implode(',', array_keys($set)) . ') VALUES (' . implode(',', array_fill(0, count($set), '?')) . ')', array_values($set));
    return ["Alta en $nombre: " . ($set['titulo'] ?? $set['nombre'] ?? $clave)];
}

function borrar_clave(string $tabla, array $op, string $nombre): string
{
    $clave = pclave($op);
    $f = fila("SELECT * FROM $tabla WHERE clave = ?", [$clave]);
    if (!$f) {
        throw new ParcheError("no existe «{$clave}».");
    }
    q("DELETE FROM $tabla WHERE id = ?", [$f['id']]);
    return "Baja en $nombre: " . ($f['titulo'] ?? $f['nombre'] ?? $clave);
}

/* ---------- operaciones ---------- */

function phora(array $op, string $k): string
{
    $v = (string)($op[$k] ?? '');
    if (!es_hora($v)) {
        throw new ParcheError("«{$k}» debe ser una hora HH:MM.");
    }
    return $v;
}

/** bloque_crear: fecha, inicio, fin (o duracion en minutos), actividad, subtipo, titulo, notas, fijado (1 por defecto) */
function op_bloque_crear(array $op): string
{
    $f = pfecha($op, 'fecha') ?? throw new ParcheError('falta «fecha».');
    $ini = phora($op, 'inicio');
    $fin = isset($op['fin']) ? phora($op, 'fin') : hm(amin($ini) + max(15, (int)($op['duracion'] ?? 60)));
    if ($fin <= $ini) {
        throw new ParcheError('«fin» debe ser posterior a «inicio».');
    }
    $act = penum($op, 'actividad', ACTIVIDADES, 'personal');
    $tit = trim((string)($op['titulo'] ?? '')) ?: ACTIVIDADES[$act];
    q('INSERT INTO bloques (fecha, inicio, fin, actividad, subtipo, titulo, notas, estado, origen, fijado, creado) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$f, $ini, $fin, $act, (string)($op['subtipo'] ?? ''), $tit, (string)($op['notas'] ?? ''), 'pendiente', 'manual', (int)($op['fijado'] ?? 1), ahora()]);
    return 'Bloque nuevo: ' . fecha_corta($f) . " $ini-$fin · $tit";
}

/** bloque_mover: id, fecha, inicio (mantiene la duración). Solo pendientes. Queda fijado. */
function op_bloque_mover(array $op): string
{
    $b = fila("SELECT * FROM bloques WHERE id = ? AND estado = 'pendiente'", [(int)($op['id'] ?? 0)]) ?? throw new ParcheError('no existe ese bloque pendiente.');
    $f = pfecha($op, 'fecha') ?? $b['fecha'];
    $ini = isset($op['inicio']) ? phora($op, 'inicio') : $b['inicio'];
    $fin = hm(amin($ini) + amin($b['fin']) - amin($b['inicio']));
    q('UPDATE bloques SET fecha = ?, inicio = ?, fin = ?, fijado = 1 WHERE id = ?', [$f, $ini, $fin, $b['id']]);
    return 'Bloque movido: ' . $b['titulo'] . ' → ' . fecha_corta($f) . " $ini";
}

function op_bloque_borrar(array $op): string
{
    $b = fila('SELECT * FROM bloques WHERE id = ?', [(int)($op['id'] ?? 0)]) ?? throw new ParcheError('no existe ese bloque.');
    if ($b['estado'] !== 'pendiente') {
        throw new ParcheError('solo se borran bloques pendientes (este está «' . $b['estado'] . '»).');
    }
    q('DELETE FROM bloques WHERE id = ?', [$b['id']]);
    return 'Bloque borrado: ' . fecha_corta($b['fecha']) . ' ' . $b['titulo'];
}

const CAMPOS_FIJO = ['categoria' => CATEGORIAS_FIJO, 'titulo' => 't', 'fecha' => 'd', 'fecha_fin' => 'd', 'dia_completo' => 'i', 'inicio' => 't', 'fin' => 't', 'notas' => 't'];

/** fijo_upsert: cita fija (ocio, obligación, personal). Una nueva necesita titulo y fecha. */
function op_fijo_upsert(array $op): array
{
    if (!valor('SELECT 1 FROM fijos WHERE clave = ?', [pclave($op)]) && (empty($op['titulo']) || empty($op['fecha']))) {
        throw new ParcheError('una cita nueva necesita «titulo» y «fecha».');
    }
    foreach (['inicio', 'fin'] as $k) {
        if (isset($op[$k]) && $op[$k] !== '' && !es_hora((string)$op[$k])) {
            throw new ParcheError("«{$k}» debe ser HH:MM.");
        }
    }
    return upsert_clave('fijos', $op, CAMPOS_FIJO, 'agenda', ['creado' => ahora()]);
}

function op_fijo_borrar(array $op): string
{
    return borrar_clave('fijos', $op, 'agenda');
}

/** periodo_upsert: clave, nombre, tipo (vacaciones | sin_clases), desde, hasta, objetivos {"oposicion":[min,ideal], …}, notas */
function op_periodo_upsert(array $op): array
{
    if (isset($op['objetivos'])) {
        if (!is_array($op['objetivos'])) {
            throw new ParcheError('«objetivos» debe ser un objeto {"oposicion":[min,ideal], …}.');
        }
        $op['objetivos'] = json_encode($op['objetivos'], JSON_UNESCAPED_UNICODE);
    }
    if (!valor('SELECT 1 FROM periodos WHERE clave = ?', [pclave($op)]) && (empty($op['nombre']) || empty($op['desde']) || empty($op['hasta']))) {
        throw new ParcheError('un periodo nuevo necesita «nombre», «desde» y «hasta».');
    }
    return upsert_clave('periodos', $op, ['nombre' => 't', 'tipo' => TIPOS_PERIODO, 'desde' => 'd', 'hasta' => 'd', 'objetivos' => 't', 'notas' => 't'], 'periodos');
}

function op_periodo_borrar(array $op): string
{
    return borrar_clave('periodos', $op, 'periodos');
}

function op_festivo(array $op): string
{
    $f = pfecha($op, 'fecha') ?? throw new ParcheError('falta «fecha».');
    q('INSERT OR REPLACE INTO festivos (fecha, descripcion) VALUES (?, ?)', [$f, (string)($op['descripcion'] ?? 'Festivo')]);
    return 'Festivo: ' . fecha_corta($f) . ' · ' . ($op['descripcion'] ?? 'Festivo');
}

function op_festivo_borrar(array $op): string
{
    $f = pfecha($op, 'fecha') ?? throw new ParcheError('falta «fecha».');
    q('DELETE FROM festivos WHERE fecha = ?', [$f]);
    return 'Ya no es festivo: ' . fecha_corta($f);
}

/** actividad: clave + nombre, color, min_semana, ideal_semana, duracion, max_dia, activa, prefs (se mezclan con las actuales) */
function op_actividad(array $op): string
{
    $c = (string)($op['clave'] ?? '');
    $a = fila('SELECT * FROM actividades WHERE clave = ?', [$c]) ?? throw new ParcheError("no existe la actividad «{$c}».");
    $set = [];
    foreach (['nombre' => 't', 'color' => 't', 'min_semana' => 'f', 'ideal_semana' => 'f', 'duracion' => 'i', 'max_dia' => 'i', 'activa' => 'i'] as $k => $t) {
        if (array_key_exists($k, $op)) {
            $set[$k] = $t === 'f' ? (float)$op[$k] : ($t === 'i' ? (int)$op[$k] : (string)$op[$k]);
        }
    }
    if (isset($op['prefs']) && is_array($op['prefs'])) {
        $set['prefs'] = json_encode(array_replace(json_decode((string)$a['prefs'], true) ?: [], $op['prefs']), JSON_UNESCAPED_UNICODE);
    }
    if (!$set) {
        return "Sin cambios en {$a['nombre']}";
    }
    q('UPDATE actividades SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($set))) . ' WHERE clave = ?', [...array_values($set), $c]);
    return "Actividad {$a['nombre']}: " . implode(', ', array_keys($set));
}

/** materia_upsert: codigo + nombre, minutos, dias ("1,3"), fin_clases, color, activa */
function op_materia_upsert(array $op): string
{
    $c = (string)($op['codigo'] ?? '');
    if (!preg_match('/^[A-Z0-9]{2,8}$/', $c)) {
        throw new ParcheError('falta un «codigo» de materia válido (mayúsculas y números).');
    }
    $m = fila('SELECT * FROM materias WHERE codigo = ?', [$c]);
    if (!$m && empty($op['nombre'])) {
        throw new ParcheError('una materia nueva necesita «nombre».');
    }
    $d = [
        'nombre' => (string)($op['nombre'] ?? $m['nombre']),
        'minutos' => (int)($op['minutos'] ?? $m['minutos'] ?? 45),
        'dias' => (string)($op['dias'] ?? $m['dias'] ?? ''),
        'fin_clases' => array_key_exists('fin_clases', $op) ? pfecha($op, 'fin_clases') : ($m['fin_clases'] ?? null),
        'color' => (string)($op['color'] ?? $m['color'] ?? ''),
        'activa' => (int)($op['activa'] ?? $m['activa'] ?? 1),
    ];
    q('INSERT OR REPLACE INTO materias (codigo, nombre, minutos, dias, fin_clases, color, activa) VALUES (?,?,?,?,?,?,?)', [$c, ...array_values($d)]);
    return ($m ? 'Cambio en' : 'Alta de') . " la materia $c ({$d['minutos']} min por sesión)";
}

/** tema_upsert: numero + titulo, estado, notas. «temas»: [{numero, titulo}, …] para cargar varios. */
function op_tema_upsert(array $op): array
{
    $lista = isset($op['temas']) && is_array($op['temas']) ? $op['temas'] : [$op];
    $r = [];
    foreach ($lista as $t) {
        $n = (int)($t['numero'] ?? 0);
        if ($n < 1 || $n > 200) {
            throw new ParcheError('«numero» de tema no válido.');
        }
        $act = fila('SELECT * FROM temas WHERE numero = ?', [$n]);
        $est = penum($t, 'estado', ESTADOS_TEMA, $act['estado'] ?? 'pendiente');
        q('INSERT OR REPLACE INTO temas (numero, titulo, estado, notas, actualizado) VALUES (?,?,?,?,?)',
            [$n, (string)($t['titulo'] ?? $act['titulo'] ?? ''), $est, (string)($t['notas'] ?? $act['notas'] ?? ''), ahora()]);
        $r[] = "Tema $n" . (!empty($t['titulo']) ? ': ' . $t['titulo'] : '') . ($est !== ($act['estado'] ?? 'pendiente') ? " [$est]" : '');
    }
    return $r;
}

function op_ajuste(array $op): string
{
    $k = (string)($op['clave'] ?? '');
    if (!in_array($k, AJUSTES_DATOS, true)) {
        throw new ParcheError("el ajuste «{$k}» no se puede cambiar por paquete.");
    }
    $v = $op['valor'] ?? '';
    if ($k === 'horario' && is_array($v)) {
        $v = array_replace(horario(), $v);
    }
    set_ajuste($k, is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v);
    return "Ajuste «{$k}» cambiado";
}

/** Tras aplicar un paquete de verdad, replanifica con los datos nuevos. */
function despues_de_parche(): void
{
    pedir_replan(); // la siguiente página replanifica con los datos ya cargados de nuevo
}
