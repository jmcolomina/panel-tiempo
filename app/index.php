<?php
/** Mi tiempo · punto de entrada. */
declare(strict_types=1);

require __DIR__ . '/nucleo/app.php';

if (!instalado()) {
    header('Location: install.php');
    exit;
}

asegurar_servidor();
require LIB_DIR . '/schema.php';
require LIB_DIR . '/logic.php';
require LIB_DIR . '/planificador.php';
require LIB_DIR . '/migraciones.php';
require LIB_DIR . '/parches.php';
require LIB_DIR . '/estado.php';
require LIB_DIR . '/vistas.php';
require LIB_DIR . '/vistas2.php';
require LIB_DIR . '/vistas3.php';

cabeceras_seguridad();
header('Cache-Control: no-store');
iniciar_sesion();
migrar();

$p = (string)($_GET['p'] ?? 'hoy');
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- Login / logout ---------- */
if ($p === 'login') {
    if ($metodo === 'POST') {
        csrf_comprobar();
        if (login_bloqueado()) {
            vista_login('Demasiados intentos. Espera 15 minutos.');
            exit;
        }
        if (intentar_login((string)($_POST['pass'] ?? ''), !empty($_POST['recordar']))) {
            redirigir(url('hoy'));
        }
        vista_login('Contraseña incorrecta.');
        exit;
    }
    vista_login();
    exit;
}

if (!autenticado()) {
    if ($metodo === 'POST') {
        http_response_code(403);
        exit('Sesión caducada. Vuelve a entrar.');
    }
    redirigir(url('login'));
}

if ($p === 'logout' && $metodo === 'POST') {
    csrf_comprobar();
    cerrar_sesion();
    redirigir(url('login'));
}

/* ---------- Acciones (POST) ---------- */
if ($p === 'accion' && $metodo === 'POST') {
    csrf_comprobar();
    $a = (string)($_POST['a'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $volver = (string)($_POST['volver'] ?? '');
    if (!str_starts_with($volver, 'index.php?')) {
        $volver = '';
    }
    $txt = fn(string $k, int $max = 2000) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
    $fecha = function (string $k): ?string {
        $v = trim((string)($_POST[$k] ?? ''));
        return es_fecha($v) ? $v : null;
    };
    $hora = function (string $k, $src = null): ?string {
        $v = trim((string)($src ?? $_POST[$k] ?? ''));
        return es_hora($v) ? $v : null;
    };
    $num = function ($v): ?float {
        $v = str_replace([' ', '%', 'h'], '', trim((string)$v));
        if ($v === '') {
            return null;
        }
        $v = str_replace(',', '.', $v);
        return is_numeric($v) ? (float)$v : null;
    };
    $int = fn(string $k, int $def, int $min, int $max) => max($min, min($max, (int)($num($_POST[$k] ?? '') ?? $def)));
    $enum = fn(string $k, array $lista, $def) => array_key_exists($_POST[$k] ?? '', $lista) ? $_POST[$k] : $def;

    if (!in_array($a, ['exportar', 'estado_regenerar', 'parche_subir', 'parche_descartar', 'copia_crear'], true)) {
        marcar_modificado();
    }

    switch ($a) {
        /* ----- Bloques ----- */
        case 'bloque_estado':
            $b = fila('SELECT * FROM bloques WHERE id = ?', [$id]);
            $est = $enum('estado', ESTADOS_BLOQUE, 'pendiente');
            if ($b) {
                q('UPDATE bloques SET estado = ?, hecho_el = ? WHERE id = ?', [$est, $est === 'hecho' ? ahora() : null, $id]);
                registrar('bloque', ESTADOS_BLOQUE[$est] . ': ' . $b['titulo'] . ' (' . fecha_corta($b['fecha']) . ')');
                if ($est === 'no_hecho' && $b['actividad'] === 'youtube' && in_array($b['subtipo'], ['exterior', 'interior'], true) && $b['grupo']) {
                    // Sin grabación no hay edición ni publicación: se quitan los pasos pendientes de ese vídeo
                    q("DELETE FROM bloques WHERE grupo = ? AND estado = 'pendiente' AND id <> ?", [$b['grupo'], $id]);
                }
                if ($est !== 'hecho' || $b['actividad'] === 'youtube') {
                    pedir_replan();
                }
                flash($est === 'hecho' ? '¡Hecho!' : ($est === 'no_hecho' ? 'Anotado. Lo que falta se recoloca en los huecos que quedan.' : 'Vuelve a estar pendiente.'));
            }
            break;

        case 'todos_hechos':
            $n = q("UPDATE bloques SET estado = 'hecho', hecho_el = ? WHERE estado = 'pendiente' AND fecha < ? AND actividad NOT IN ('ocio','obligacion','personal')", [ahora(), hoy()])->rowCount();
            registrar('bloque', "$n bloques de días anteriores marcados como hechos");
            pedir_replan();
            flash("$n bloques marcados como hechos.");
            break;

        case 'bloque_mover':
            $b = fila("SELECT * FROM bloques WHERE id = ? AND estado = 'pendiente'", [$id]);
            $f = $fecha('fecha');
            $ini = $hora('inicio');
            $ok = $b && $f && $ini;
            if ($ok) {
                $d = amin($b['fin']) - amin($b['inicio']);
                $fin = min(1439, amin($ini) + $d);
                q('UPDATE bloques SET fecha = ?, inicio = ?, fin = ?, fijado = 1 WHERE id = ?', [$f, $ini, hm($fin), $id]);
                registrar('bloque', 'Movido: ' . $b['titulo'] . ' → ' . fecha_corta($f) . " $ini");
                // Si cae encima de otro bloque automático, ese se recoloca
                $choca = valor("SELECT COUNT(*) FROM bloques WHERE fecha = ? AND id <> ? AND estado = 'pendiente' AND inicio < ? AND fin > ?", [$f, $id, hm($fin), $ini]);
                if ($choca) {
                    pedir_replan();
                }
            }
            header('Content-Type: application/json');
            echo json_encode(['ok' => (bool)$ok]);
            exit;

        case 'bloque_guardar':
            $b = $id ? fila('SELECT * FROM bloques WHERE id = ?', [$id]) : null;
            if ($b && !empty($_POST['borrar'])) {
                q('DELETE FROM bloques WHERE id = ?', [$id]);
                registrar('bloque', 'Borrado: ' . $b['titulo']);
                pedir_replan();
                flash('Bloque borrado. Si era automático y hace falta, el planificador lo vuelve a colocar; para que no lo haga, baja el objetivo.');
                break;
            }
            $f = $fecha('fecha');
            $ini = $hora('inicio');
            $dur = $int('dur', 60, 10, 720);
            $tit = $txt('titulo', 200);
            if (!$f || !$ini || $tit === '') {
                flash('Faltan datos del bloque (qué, día y hora).', 'error');
                break;
            }
            $fin = hm(min(1439, amin($ini) + $dur));
            $act = $enum('actividad', ACTIVIDADES, 'personal');
            $sub = $txt('subtipo', 20);
            $fij = !empty($_POST['fijado']) ? 1 : 0;
            if ($b) {
                $est = $enum('estado', ESTADOS_BLOQUE, $b['estado']);
                q('UPDATE bloques SET titulo = ?, actividad = ?, subtipo = ?, fecha = ?, inicio = ?, fin = ?, notas = ?, fijado = ?, estado = ?, hecho_el = ? WHERE id = ?',
                    [$tit, $act, $sub, $f, $ini, $fin, $txt('notas', 1000), $fij, $est, $est === 'hecho' ? ($b['hecho_el'] ?: ahora()) : null, $id]);
                registrar('bloque', 'Editado: ' . $tit);
                flash('Bloque guardado.');
            } else {
                q('INSERT INTO bloques (fecha, inicio, fin, actividad, subtipo, titulo, notas, estado, origen, fijado, creado) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [$f, $ini, $fin, $act, $sub, $tit, $txt('notas', 1000), 'pendiente', 'manual', 1, ahora()]);
                registrar('bloque', 'Nuevo: ' . $tit . ' (' . fecha_corta($f) . " $ini)");
                flash('Bloque añadido el ' . fecha_corta($f) . " a las $ini. Lo automático que chocaba se recoloca.");
            }
            pedir_replan();
            break;

        case 'replanificar':
            $r = planificar();
            registrar('plan', "Replanificado: {$r['colocados']} bloques colocados");
            flash('Semana replanificada: ' . $r['colocados'] . ' bloques colocados.' . ($r['avisos'] ? ' Ojo: ' . implode(' ', $r['avisos']) : ''), $r['avisos'] ? 'error' : 'ok');
            break;

        /* ----- Agenda ----- */
        case 'fijo_guardar':
            $x = $id ? fila('SELECT * FROM fijos WHERE id = ?', [$id]) : null;
            if ($x && !empty($_POST['borrar'])) {
                q('DELETE FROM fijos WHERE id = ?', [$id]);
                registrar('agenda', 'Borrada: ' . $x['titulo']);
                flash('Cita borrada.');
                pedir_replan();
                $volver = url('agenda');
                break;
            }
            $f = $fecha('fecha');
            $tit = $txt('titulo', 200);
            $completo = !empty($_POST['dia_completo']) ? 1 : 0;
            $ini = $hora('inicio');
            $finh = $hora('fin');
            if (!$f || $tit === '') {
                flash('Faltan el título o el día.', 'error');
                break;
            }
            if (!$completo && (!$ini || !$finh || $finh <= $ini) && !($fecha('fecha_fin') && $ini && $finh)) {
                flash('Pon la hora de inicio y de fin (o marca «Todo el día»).', 'error');
                break;
            }
            $ff = $fecha('fecha_fin');
            $ff = $ff && $ff > $f ? $ff : null;
            $d = [$enum('categoria', CATEGORIAS_FIJO, 'ocio'), $tit, $f, $ff, $completo, $completo ? '' : $ini, $completo ? '' : $finh, $txt('notas', 1000)];
            if ($x) {
                q('UPDATE fijos SET categoria = ?, titulo = ?, fecha = ?, fecha_fin = ?, dia_completo = ?, inicio = ?, fin = ?, notas = ? WHERE id = ?', [...$d, $id]);
            } else {
                q('INSERT INTO fijos (categoria, titulo, fecha, fecha_fin, dia_completo, inicio, fin, notas, creado) VALUES (?,?,?,?,?,?,?,?,?)', [...$d, ahora()]);
            }
            registrar('agenda', ($x ? 'Editada: ' : 'Nueva: ') . $tit . ' (' . fecha_corta($f) . ')');
            pedir_replan();
            flash('Guardado en la agenda. La semana se recoloca alrededor.');
            $volver = url('agenda');
            break;

        /* ----- Objetivos ----- */
        case 'actividad_guardar':
            $c = (string)($_POST['clave'] ?? '');
            $act = fila('SELECT * FROM actividades WHERE clave = ?', [$c]);
            if (!$act) {
                break;
            }
            $pr = json_decode((string)$act['prefs'], true) ?: [];
            foreach (['franjas', 'finde_franjas', 'exterior_franjas', 'interior_franjas'] as $k) {
                if (isset($_POST[$k])) {
                    $pr[$k] = leer_franjas((string)$_POST[$k]);
                }
            }
            if ($c === 'oposicion') {
                foreach (array_keys(PARTES_OPOSICION) as $k) {
                    $pr['partes'][$k] = $int("parte_$k", 0, 0, 100);
                }
            } elseif ($c === 'deporte') {
                $pr['texto'] = $txt('texto', 80);
            } elseif ($c === 'youtube') {
                foreach (['exterior_min' => [150, 30, 360], 'interior_min' => [90, 30, 300], 'editar_min' => [60, 15, 300], 'publicar_min' => [15, 0, 120], 'lluvia_max' => [40, 0, 100], 'editar_en_dias' => [3, 1, 7]] as $k => [$def, $mn, $mx]) {
                    $pr[$k] = $int($k, $def, $mn, $mx);
                }
                $pr['minimo_tipo'] = $enum('minimo_tipo', ['exterior' => 1, 'interior' => 1], 'exterior');
            }
            $min = $num($_POST['min_semana'] ?? '') ?? (float)$act['min_semana'];
            $ideal = $num($_POST['ideal_semana'] ?? '') ?? (float)$act['ideal_semana'];
            $col = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($_POST['color'] ?? '')) ? $_POST['color'] : $act['color'];
            q('UPDATE actividades SET min_semana = ?, ideal_semana = ?, duracion = ?, max_dia = ?, color = ?, activa = ?, prefs = ? WHERE clave = ?',
                [max(0, $min), max($min, $ideal), $int('duracion', (int)$act['duracion'], 15, 240), $int('max_dia', (int)$act['max_dia'], 1, 4), $col, !empty($_POST['activa']) ? 1 : 0, json_encode($pr, JSON_UNESCAPED_UNICODE), $c]);
            registrar('objetivos', 'Cambiada la actividad ' . $act['nombre']);
            pedir_replan();
            flash($act['nombre'] . ': guardado. La semana se replanifica.');
            $volver = url('objetivos');
            break;

        case 'prioridades':
            $o = [];
            foreach (ORDEN_DEF as $paso) {
                $o[$paso] = (int)($_POST['orden'][$paso] ?? 9) * 10 + array_search($paso, ORDEN_DEF, true);
            }
            asort($o);
            set_ajuste('orden_prioridades', json_encode(array_keys($o)));
            pedir_replan();
            flash('Prioridades guardadas.');
            $volver = url('objetivos');
            break;

        case 'materias_guardar':
            foreach (filas('SELECT codigo FROM materias') as $m) {
                $c = $m['codigo'];
                $dias = array_values(array_intersect(['1', '2', '3', '4', '5'], (array)($_POST['dias'][$c] ?? [])));
                $fc = (string)($_POST['fin_clases'][$c] ?? '');
                q('UPDATE materias SET minutos = ?, dias = ?, fin_clases = ?, activa = ? WHERE codigo = ?',
                    [max(0, min(300, (int)($_POST['minutos'][$c] ?? 45))), implode(',', $dias), es_fecha($fc) ? $fc : null, !empty($_POST['activa'][$c]) ? 1 : 0, $c]);
            }
            registrar('objetivos', 'Materias actualizadas');
            pedir_replan();
            flash('Materias guardadas.');
            $volver = url('objetivos');
            break;

        /* ----- Oposición ----- */
        case 'temas_guardar':
            foreach ((array)($_POST['estado'] ?? []) as $n => $e) {
                $t = fila('SELECT * FROM temas WHERE numero = ?', [(int)$n]);
                if (!$t) {
                    continue;
                }
                $e = array_key_exists($e, ESTADOS_TEMA) ? $e : $t['estado'];
                $tit = mb_substr(trim((string)($_POST['titulo'][$n] ?? $t['titulo'])), 0, 250);
                if ($e !== $t['estado'] || $tit !== $t['titulo']) {
                    q('UPDATE temas SET estado = ?, titulo = ?, actualizado = ? WHERE numero = ?', [$e, $tit, ahora(), (int)$n]);
                    if ($e !== $t['estado']) {
                        registrar('oposicion', "Tema $n: " . ESTADOS_TEMA[$e]);
                    }
                }
            }
            flash('Temario guardado.');
            $volver = url('oposicion');
            break;

        case 'oposicion_guardar':
            set_ajuste('oposicion_fecha', $fecha('fecha') ?? '');
            set_ajuste('oposicion_nota', $txt('nota', 3000));
            $n = $int('n_temas', 73, 1, 200);
            $hay = (int)valor('SELECT COUNT(*) FROM temas');
            for ($i = $hay + 1; $i <= $n; $i++) {
                q('INSERT OR IGNORE INTO temas (numero, titulo, estado, actualizado) VALUES (?,?,?,?)', [$i, '', 'pendiente', ahora()]);
            }
            if ($n < $hay) {
                q("DELETE FROM temas WHERE numero > ? AND estado = 'pendiente' AND titulo = ''", [$n]);
            }
            flash('Plan de la oposición guardado.');
            $volver = url('oposicion');
            break;

        /* ----- Revisión ----- */
        case 'revision_guardar':
            $s = $fecha('semana');
            if (!$s) {
                break;
            }
            $s = lunes_de($s);
            $v = (int)($_POST['valoracion'] ?? 0);
            $cerrar = !empty($_POST['cerrar']);
            $prev = fila('SELECT * FROM revisiones WHERE semana = ?', [$s]);
            q('INSERT OR REPLACE INTO revisiones (semana, valoracion, bien, mal, cambios, cerrada_el) VALUES (?,?,?,?,?,?)',
                [$s, $v >= 1 && $v <= 5 ? $v : null, $txt('bien'), $txt('mal'), $txt('cambios'), $cerrar ? ahora() : ($prev['cerrada_el'] ?? null)]);
            if ($cerrar) {
                registrar('revision', 'Revisión de la semana del ' . fecha_corta($s) . ' cerrada');
                pedir_replan();
                flash('Revisión cerrada. La semana que viene ya está planificada: échale un vistazo y mueve lo que quieras.');
                $volver = url('semana', ['f' => sumar_dias($s, 7)]);
            } else {
                flash('Revisión guardada.');
                $volver = url('revision', ['s' => $s]);
            }
            break;

        /* ----- Ajustes ----- */
        case 'horario_guardar':
            $h = horario();
            foreach (['1', '2', '3', '4', '5'] as $d) {
                $h['levantarse'][$d] = $hora('', $_POST['levantarse'][$d] ?? '') ?? $h['levantarse'][$d];
                $h['disponible_desde'][$d] = $hora('', $_POST['disponible_desde'][$d] ?? '') ?? $h['disponible_desde'][$d];
            }
            $h['levantarse_libre'] = $hora('levantarse_libre') ?? $h['levantarse_libre'];
            $h['empezar_libre'] = $hora('empezar_libre') ?? $h['empezar_libre'];
            $h['comida_libre'] = [$hora('comida_a') ?? $h['comida_libre'][0], $hora('comida_b') ?? $h['comida_libre'][1]];
            $h['cena'] = [$hora('cena_a') ?? $h['cena'][0], $hora('cena_b') ?? $h['cena'][1]];
            $h['sueno_min'] = (int)round(max(5, min(10, $num($_POST['sueno_h'] ?? '') ?? 7.5)) * 60);
            $h['acostarse_max'] = $hora('acostarse_max') ?? $h['acostarse_max'];
            $h['desconexion'] = $int('desconexion', 30, 0, 120);
            $h['margen'] = $int('margen', 10, 0, 60);
            $h['libre_finde_min'] = (int)round(max(0, min(24, $num($_POST['libre_finde_h'] ?? '') ?? 4)) * 60);
            set_ajuste('horario', json_encode($h, JSON_UNESCAPED_UNICODE));
            set_ajuste('plan_auto', !empty($_POST['plan_auto']) ? '1' : '0');
            registrar('ajustes', 'Horario cambiado');
            pedir_replan();
            flash('Horario guardado. La semana se replanifica.');
            $volver = url('ajustes') . '#horario';
            break;

        case 'periodo_guardar':
            $pe = $id ? fila('SELECT * FROM periodos WHERE id = ?', [$id]) : null;
            if ($pe && !empty($_POST['borrar'])) {
                q('DELETE FROM periodos WHERE id = ?', [$id]);
                flash('Periodo borrado.');
            } else {
                $de = $fecha('desde');
                $ha = $fecha('hasta');
                if (!$de || !$ha || $ha < $de || $txt('nombre') === '') {
                    flash('Faltan el nombre o las fechas (y «hasta» no puede ser antes de «desde»).', 'error');
                    $volver = url('ajustes') . '#periodos';
                    break;
                }
                $ob = [];
                foreach (['oposicion', 'deporte', 'youtube'] as $ac) {
                    $mn = $num($_POST["o_{$ac}_min"] ?? '');
                    $id_ = $num($_POST["o_{$ac}_ideal"] ?? '');
                    if ($mn !== null || $id_ !== null) {
                        $ob[$ac] = [$mn ?? 0, max($mn ?? 0, $id_ ?? ($mn ?? 0))];
                    }
                }
                $d = [$txt('nombre', 80), $enum('tipo', TIPOS_PERIODO, 'vacaciones'), $de, $ha, json_encode($ob ?: new stdClass())];
                $pe ? q('UPDATE periodos SET nombre = ?, tipo = ?, desde = ?, hasta = ?, objetivos = ? WHERE id = ?', [...$d, $id])
                    : q('INSERT INTO periodos (nombre, tipo, desde, hasta, objetivos) VALUES (?,?,?,?,?)', $d);
                flash('Periodo guardado.');
            }
            pedir_replan();
            $volver = url('ajustes') . '#periodos';
            break;

        case 'festivo_guardar':
            if ($f = $fecha('fecha')) {
                q('INSERT OR REPLACE INTO festivos (fecha, descripcion) VALUES (?, ?)', [$f, $txt('descripcion', 80) ?: 'Festivo']);
                pedir_replan();
                flash('Festivo añadido.');
            }
            $volver = url('ajustes') . '#festivos';
            break;

        case 'festivo_borrar':
            if ($f = $fecha('fecha')) {
                q('DELETE FROM festivos WHERE fecha = ?', [$f]);
                pedir_replan();
                flash('Festivo quitado' . (ajuste('remoto_docente_url', '') ? ' (si también está en el panel docente, seguirá contando).' : '.'));
            }
            $volver = url('ajustes') . '#festivos';
            break;

        case 'conexiones_guardar':
            $msgs = [];
            foreach (['docente' => 'Panel docente', 'sketching' => 'Panel Sketchingterapia'] as $k => $n) {
                $u = url_segura($txt("{$k}_url", 300));
                set_ajuste("remoto_{$k}_url", rtrim($u, '/'));
                if ($txt("{$k}_token", 200) !== '') {
                    set_ajuste("remoto_{$k}_token", $txt("{$k}_token", 200));
                }
                if ($u === '') {
                    @unlink(config()['storage'] . "/cache_$k.json");
                    continue;
                }
                $d = remoto($k, true);
                $msgs[] = $n . ': ' . ($d && ajuste("remoto_{$k}_ok", '') >= ajuste("remoto_{$k}_error", '') ? 'conectado ✓' : 'no responde (revisa la dirección y la clave)');
            }
            pedir_replan();
            flash($msgs ? implode(' · ', $msgs) : 'Conexiones guardadas.');
            $volver = url('ajustes') . '#conexiones';
            break;

        case 'general_guardar':
            $lat = $num($_POST['ub_lat'] ?? '');
            $lon = $num($_POST['ub_lon'] ?? '');
            if ($lat !== null && $lon !== null) {
                set_ajuste('ubicacion', json_encode(['nombre' => $txt('ub_nombre', 60) ?: 'Cáceres', 'lat' => $lat, 'lon' => $lon], JSON_UNESCAPED_UNICODE));
                set_ajuste('tiempo_cache', '');
            }
            set_ajuste('curso_inicio', $fecha('curso_inicio') ?? '');
            set_ajuste('contrato_fin', $fecha('contrato_fin') ?? '');
            pedir_replan();
            flash('Guardado.');
            $volver = url('ajustes');
            break;

        case 'parche_subir':
            $f = $_FILES['parche'] ?? null;
            $ok = $f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && $f['size'] < 5 * 1024 * 1024;
            $datos = $ok ? json_decode((string)file_get_contents($f['tmp_name']), true) : null;
            if (!is_array($datos) || ($datos['formato'] ?? '') !== PARCHE_FORMATO) {
                flash('Ese archivo no es un paquete de actualización válido.', 'error');
                $volver = url('ajustes') . '#actualizaciones';
                break;
            }
            $tok = bin2hex(random_bytes(16));
            file_put_contents(ruta_parche($tok), json_encode($datos, JSON_UNESCAPED_UNICODE));
            $volver = url('parche', ['t' => $tok]);
            break;

        case 'parche_aplicar':
            $ruta = ruta_parche((string)($_POST['t'] ?? ''));
            if (!$ruta || !is_file($ruta)) {
                flash('No encuentro ese paquete. Vuelve a subirlo.', 'error');
                $volver = url('ajustes') . '#actualizaciones';
                break;
            }
            $datos = json_decode((string)file_get_contents($ruta), true);
            $cid = copia_db('Antes de aplicar «' . ($datos['titulo'] ?? 'actualización') . '»');
            try {
                $r = aplicar_parche($datos, false);
                q('INSERT INTO importaciones (creado, titulo, resumen, copia_id) VALUES (?,?,?,?)', [ahora(), $r['titulo'], implode(' | ', $r['cambios']), $cid]);
                registrar('paquete', 'Aplicado: ' . $r['titulo']);
                @unlink($ruta);
                flash('Actualización aplicada: ' . count($r['cambios']) . ' cambios. Si algo no cuadra, restaura la copia de justo antes desde Ajustes.');
                $volver = url('hoy');
            } catch (Throwable $e) {
                flash('No se ha aplicado nada: ' . $e->getMessage(), 'error');
                $volver = url('ajustes') . '#actualizaciones';
            }
            break;

        case 'parche_descartar':
            if ($ruta = ruta_parche((string)($_POST['t'] ?? ''))) {
                @unlink($ruta);
            }
            flash('Paquete descartado. No se ha cambiado nada.');
            $volver = url('ajustes') . '#actualizaciones';
            break;

        case 'copia_crear':
            copia_db('Copia manual');
            flash('Copia hecha.');
            $volver = url('ajustes');
            break;

        case 'copia_restaurar':
            try {
                flash(restaurar_copia($id) ? 'Restaurado a la copia elegida.' : 'No se ha podido restaurar esa copia.');
            } catch (Throwable $e) {
                flash('No se ha podido restaurar: ' . $e->getMessage(), 'error');
            }
            $volver = url('ajustes');
            break;

        case 'estado_regenerar':
            set_ajuste('estado_token', bin2hex(random_bytes(32)));
            flash('Nueva clave generada. Cópiala en GitHub (secreto PANEL_TOKEN).');
            $volver = url('ajustes') . '#sincronizacion';
            break;

        case 'password':
            $nueva = (string)($_POST['nueva'] ?? '');
            if (!password_verify((string)($_POST['actual'] ?? ''), (string)ajuste('password_hash'))) {
                flash('La contraseña actual no es correcta.', 'error');
            } elseif (mb_strlen($nueva) < 10 || $nueva !== ($_POST['nueva2'] ?? '')) {
                flash('La nueva contraseña debe tener al menos 10 caracteres y coincidir en los dos campos.', 'error');
            } else {
                set_ajuste('password_hash', password_hash($nueva, PASSWORD_DEFAULT));
                flash('Contraseña cambiada.');
            }
            $volver = url('ajustes');
            break;

        case 'exportar':
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="mi-tiempo-' . date('Y-m-d') . '.json"');
            echo json_encode(exportar_datos(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            exit;
    }
    redirigir($volver ?: url('hoy'));
}

/* ---------- Páginas ---------- */
mantenimiento();
$fget = (string)($_GET['f'] ?? '');
$fget = es_fecha($fget) ? $fget : hoy();
switch ($p) {
    case 'semana':
        vista_semana($fget);
        break;
    case 'agenda':
        vista_agenda();
        break;
    case 'objetivos':
        vista_objetivos();
        break;
    case 'oposicion':
        vista_oposicion();
        break;
    case 'revision':
        $s = (string)($_GET['s'] ?? '');
        vista_revision(es_fecha($s) ? $s : lunes_de(hoy()));
        break;
    case 'ajustes':
        vista_ajustes();
        break;
    case 'parche':
        vista_parche((string)($_GET['t'] ?? ''));
        break;
    default:
        vista_hoy();
}

function vista_login(string $error = ''): void
{
    ?><!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Entrar · <?= APP_NOMBRE ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= APP_VERSION ?>"><link rel="icon" href="assets/icon-192.png"></head>
<body class="login">
<form method="post" action="<?= url('login') ?>" class="card login-box">
  <img class="login-logo" src="assets/icon-192.png" alt="" width="72" height="72">
  <h1 class="centro">Mi tiempo</h1>
  <p class="gris centro">Clases, oposición, YouTube, deporte y ocio</p>
  <?php if ($error): ?><div class="flash error"><?= h($error) ?></div><?php endif; ?>
  <?= csrf_campo() ?>
  <label>Contraseña<input type="password" name="pass" required autofocus autocomplete="current-password"></label>
  <label class="chk"><input type="checkbox" name="recordar" value="1" checked> Recordarme 30 días</label>
  <button class="btn prim">Entrar</button>
</form>
</body></html>
<?php
}
