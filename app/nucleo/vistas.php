<?php
/** Vistas: plantilla común, piezas de interfaz, Hoy y Semana. */
declare(strict_types=1);

const NAV = [
    'hoy' => 'Hoy', 'semana' => 'Semana', 'agenda' => 'Agenda', 'objetivos' => 'Objetivos',
    'oposicion' => 'Oposición', 'revision' => 'Revisión', 'ajustes' => 'Ajustes',
];

/** Horas que se muestran en la rejilla semanal. */
const REJILLA_INI = 7 * 60;
const REJILLA_FIN = 24 * 60;

function layout_inicio(string $titulo, string $activo): void
{
    $n_altos = count(array_filter(avisos(), fn($a) => $a['nivel'] === 'alto'));
    ?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1f2a37">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<title><?= h($titulo) ?> · <?= APP_NOMBRE ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= APP_VERSION ?>">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="assets/icon-192.png">
<link rel="apple-touch-icon" href="assets/icon-192.png">
</head>
<body>
<header class="top">
  <a class="marca" href="<?= url('hoy') ?>"><img src="assets/icon-192.png" alt="" width="30" height="30"><span>Mi <b>tiempo</b></span></a>
  <nav>
  <?php foreach (NAV as $k => $v): ?>
    <a href="<?= url($k) ?>" class="<?= $k === $activo ? 'act' : '' ?>"><?= h($v) ?><?php if ($k === 'hoy' && $n_altos): ?> <span class="badge"><?= $n_altos ?></span><?php endif; ?></a>
  <?php endforeach; ?>
  </nav>
  <form method="post" action="<?= url('logout') ?>" class="salir"><?= csrf_campo() ?><button class="btn-link" title="Cerrar sesión">Salir</button></form>
</header>
<main>
<?php foreach (tomar_flash() as [$tipo, $msg]): ?>
  <div class="flash <?= h($tipo) ?>"><?= h($msg) ?></div>
<?php endforeach;
}

function layout_fin(): void
{
    ?>
</main>
<footer class="pie">Mi tiempo · José María Colomina Plasencia · v<?= APP_VERSION ?></footer>
<?php dialogo_bloque(); ?>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
<?php
}

/* ---------------- Piezas de interfaz ---------------- */

function opciones(array $lista, $sel, bool $vacio = false, string $txt_vacio = '—'): string
{
    $o = $vacio ? '<option value="">' . h($txt_vacio) . '</option>' : '';
    foreach ($lista as $k => $v) {
        $o .= '<option value="' . h($k) . '"' . ((string)$k === (string)$sel ? ' selected' : '') . '>' . h($v) . '</option>';
    }
    return $o;
}

function campo_volver(?string $u = null): string
{
    $u ??= $_SERVER['REQUEST_URI'] ?? '';
    $u = preg_replace('~^.*/~', '', (string)$u);
    return '<input type="hidden" name="volver" value="' . h(str_starts_with($u, 'index.php?') ? $u : url('hoy')) . '">';
}

function form_accion_inicio(string $a, int $id = 0, string $clase = 'inl', bool $multipart = false): string
{
    return '<form method="post" action="' . url('accion') . '" class="' . h($clase) . '"' . ($multipart ? ' enctype="multipart/form-data"' : '') . '>' . csrf_campo()
        . '<input type="hidden" name="a" value="' . h($a) . '"><input type="hidden" name="id" value="' . $id . '">' . campo_volver();
}

function lista_avisos(array $av): void
{
    if (!$av) {
        echo '<p class="vacio">Sin avisos. Todo en orden.</p>';
        return;
    }
    echo '<ul class="avisos">';
    foreach ($av as $a) {
        echo '<li class="av ' . h($a['nivel']) . '">' . ($a['enlace'] ? '<a href="' . h($a['enlace']) . '">' . h($a['texto']) . '</a>' : h($a['texto'])) . '</li>';
    }
    echo '</ul>';
}

function chip_act(string $a, string $sub = ''): string
{
    $t = ACTIVIDADES[$a] ?? $a;
    if ($a === 'oposicion' && isset(PARTES_OPOSICION[$sub])) {
        $t = PARTES_OPOSICION[$sub];
    } elseif ($a === 'youtube' && isset(PASOS_VIDEO[$sub])) {
        $t = PASOS_VIDEO[$sub];
    }
    return '<span class="chip" style="--c:' . h(color_act($a)) . '">' . h(ICONOS[$a] ?? '·') . ' ' . h($t) . '</span>';
}

/** Atributos data-* con los datos de un bloque para el diálogo de edición. */
function datos_bloque(array $b): string
{
    $d = ['id' => $b['id'], 'fecha' => $b['fecha'], 'inicio' => $b['inicio'], 'dur' => amin($b['fin']) - amin($b['inicio']), 'actividad' => $b['actividad'],
        'subtipo' => $b['subtipo'], 'titulo' => $b['titulo'], 'notas' => $b['notas'], 'estado' => $b['estado'], 'fijado' => $b['fijado']];
    $s = '';
    foreach ($d as $k => $v) {
        $s .= ' data-' . $k . '="' . h((string)$v) . '"';
    }
    return $s;
}

/** Barra de un objetivo semanal: hecho (lleno), planificado (rayado), marcas de mínimo e ideal. */
function barra_semana(string $act, string $l, bool $con_titulo = true): void
{
    $a = actividad($act);
    $p = progreso_semana($act, $l);
    $tope = max($p['ideal'], $p['hecho'] + $p['plan'], 0.0001);
    $pc = fn(float $v) => round(min(100, $v / $tope * 100), 1);
    $txt = ['ideal' => 'Ideal cumplido', 'minimo' => 'Mínimo cumplido', 'en_camino' => 'En camino', 'riesgo' => 'En riesgo'][$p['estado']];
    ?>
    <div class="obj est-<?= h($p['estado']) ?>">
      <?php if ($con_titulo): ?><div class="obj-cab"><span><?= chip_act($act) ?></span><span class="tag <?= ['ideal' => 'verde', 'minimo' => 'verde', 'en_camino' => 'azul', 'riesgo' => 'rojo'][$p['estado']] ?>"><?= $txt ?></span></div><?php endif; ?>
      <div class="obj-barra" title="Hecho <?= h(fmt_unidad($p['hecho'], $a['unidad'])) ?> · planificado <?= h(fmt_unidad($p['plan'], $a['unidad'])) ?>">
        <span class="hecho" style="width:<?= $pc($p['hecho']) ?>%;--c:<?= h(color_act($act)) ?>"></span><span class="plan" style="width:<?= $pc($p['plan']) ?>%;--c:<?= h(color_act($act)) ?>"></span>
        <?php if ($p['min'] > 0): ?><i class="marca-min" style="left:<?= $pc($p['min']) ?>%" title="Mínimo"></i><?php endif; ?>
        <?php if ($p['ideal'] > $p['min']): ?><i class="marca-ideal" style="left:<?= $pc($p['ideal']) ?>%" title="Ideal"></i><?php endif; ?>
      </div>
      <small><b><?= h(fmt_unidad($p['hecho'], $a['unidad'])) ?></b> hecho · <?= h(fmt_unidad($p['plan'], $a['unidad'])) ?> planificado · mínimo <?= h(fmt_unidad($p['min'], $a['unidad'])) ?>, ideal <?= h(fmt_unidad($p['ideal'], $a['unidad'])) ?></small>
    </div>
    <?php
}

function botones_estado(array $b): void
{
    if ($b['estado'] === 'pendiente'): ?>
      <?= form_accion_inicio('bloque_estado', (int)$b['id']) ?><input type="hidden" name="estado" value="hecho"><button class="btn-sm ok" title="Hecho">✓ Hecho</button></form>
      <?= form_accion_inicio('bloque_estado', (int)$b['id']) ?><input type="hidden" name="estado" value="no_hecho"><button class="btn-sm" title="No lo he hecho: se recoloca">✗ No</button></form>
    <?php else: ?>
      <?= form_accion_inicio('bloque_estado', (int)$b['id']) ?><input type="hidden" name="estado" value="pendiente"><button class="btn-sm" title="Volver a pendiente">↺</button></form>
    <?php endif;
}

/** Bloque en una lista (Hoy, móvil). */
function linea_bloque_html(array $b, bool $con_fecha = false): void
{
    ?>
    <li class="bl-li est-<?= h($b['estado']) ?>" style="--c:<?= h(color_act($b['actividad'])) ?>">
      <span class="bl-h"><?php if ($con_fecha): ?><b><?= h(fecha_corta($b['fecha'])) ?></b><br><?php endif; ?><?= h($b['inicio']) ?><br><small><?= h($b['fin']) ?></small></span>
      <span class="bl-txt">
        <a href="#" class="editar-bloque"<?= datos_bloque($b) ?>><?= h($b['titulo']) ?></a>
        <?php if ($b['fijado'] && $b['origen'] === 'auto'): ?><span class="tag" title="Lo moviste tú: el planificador no lo toca">fijado</span><?php endif; ?>
        <?php if ($b['estado'] !== 'pendiente'): ?><span class="tag <?= $b['estado'] === 'hecho' ? 'verde' : 'rojo' ?>"><?= h(ESTADOS_BLOQUE[$b['estado']]) ?></span><?php endif; ?>
        <br><small class="gris"><?= h(dur(amin($b['fin']) - amin($b['inicio']))) ?><?= $b['notas'] !== '' ? ' · ' . h(mb_strimwidth($b['notas'], 0, 90, '…')) : '' ?></small>
      </span>
      <span class="bl-btn"><?php botones_estado($b); ?></span>
    </li>
    <?php
}

function linea_fijo(array $x, bool $con_fecha = false): void
{
    ?>
    <li class="bl-li fijo" style="--c:<?= h(color_act($x['categoria'])) ?>">
      <span class="bl-h"><?php if ($con_fecha): ?><b><?= h(fecha_corta($x['fecha'])) ?></b><br><?php endif; ?><?= $x['dia_completo'] ? 'Todo el día' : h($x['inicio']) . '<br><small>' . h($x['fin']) . '</small>' ?></span>
      <span class="bl-txt"><a href="<?= url('agenda') ?>#fijo-<?= (int)$x['id'] ?>"><?= h($x['titulo']) ?></a> <?= chip_act($x['categoria']) ?><?php if ($x['notas'] !== ''): ?><br><small class="gris"><?= h($x['notas']) ?></small><?php endif; ?></span>
    </li>
    <?php
}

/** Diálogo para crear o editar un bloque (lo rellena app.js con los data-* del bloque pulsado). */
function dialogo_bloque(): void
{
    if (!autenticado()) {
        return;
    }
    $subs = ['' => '—'] + PARTES_OPOSICION + PASOS_VIDEO;
    ?>
<dialog id="dlg-bloque" class="dlg">
  <?= form_accion_inicio('bloque_guardar', 0, 'mini') ?>
    <h2 id="dlg-tit">Bloque</h2>
    <label>Qué<input name="titulo" required maxlength="200"></label>
    <div class="dos">
      <label>Actividad<select name="actividad"><?= opciones(array_diff_key(ACTIVIDADES, ['libre' => 1]), 'personal') ?></select></label>
      <label>Tipo<select name="subtipo"><?= opciones($subs, '') ?></select></label>
    </div>
    <div class="tres">
      <label>Día<input type="date" name="fecha" required></label>
      <label>Empieza<input type="time" name="inicio" required step="300"></label>
      <label>Minutos<input type="number" name="dur" min="10" max="720" step="5" required></label>
    </div>
    <label>Notas<textarea name="notas" rows="2" maxlength="1000"></textarea></label>
    <label class="chk"><input type="checkbox" name="fijado" value="1"> Fijado: el planificador no lo mueve ni lo quita</label>
    <label class="solo-editar">Estado<select name="estado"><?= opciones(ESTADOS_BLOQUE, 'pendiente') ?></select></label>
    <div class="fila-btn">
      <button class="btn prim">Guardar</button>
      <button class="btn solo-editar" name="borrar" value="1" data-confirm="¿Borrar este bloque?">Borrar</button>
      <button class="btn" type="button" data-cerrar>Cancelar</button>
    </div>
  </form>
</dialog>
    <?php
}

function tiempo_chip(string $f): string
{
    $t = prevision()[$f] ?? null;
    if (!$t) {
        return '';
    }
    return '<span class="tiempo" title="Probabilidad de lluvia ' . $t['lluvia'] . ' % · máxima ' . $t['tmax'] . ' °C">' . icono_tiempo($t['codigo']) . ' ' . $t['tmax'] . '° · ' . $t['lluvia'] . ' %</span>';
}

function tipo_dia_txt(array $d): string
{
    if ($d['festivo']) {
        return 'Festivo · ' . $d['festivo'];
    }
    if ($d['periodo']) {
        return $d['periodo']['nombre'];
    }
    if ($d['laborable']) {
        return $d['lectivo'] ? 'Día de clase' : 'Laborable';
    }
    return $d['finde'] ? 'Fin de semana' : 'Día libre';
}

/* ---------------- Hoy ---------------- */

function vista_hoy(): void
{
    layout_inicio('Hoy', 'hoy');
    $hoy = hoy();
    $l = lunes_de($hoy);
    $d = dia_info($hoy);
    $man = sumar_dias($hoy, 1);
    $dm = dia_info($man);
    $bloques = filas("SELECT * FROM bloques WHERE fecha = ? AND estado <> 'cancelado' ORDER BY inicio", [$hoy]);
    $fijos = fijos_de($hoy);
    $sin = filas("SELECT * FROM bloques WHERE estado = 'pendiente' AND fecha < ? AND actividad NOT IN ('ocio','obligacion','personal') ORDER BY fecha, inicio", [$hoy]);
    $manana = filas("SELECT * FROM bloques WHERE fecha = ? AND estado <> 'cancelado' ORDER BY inicio", [$man]);
    $prox_ocio = filas("SELECT * FROM fijos WHERE COALESCE(NULLIF(fecha_fin,''), fecha) >= ? AND categoria = 'ocio' ORDER BY fecha LIMIT 4", [$hoy]);
    $op = oposicion_resumen();
    $n = (int)date('N');
    $libre_min = minutos_libres($d['franjas']);
    $ocupado = array_sum(array_map(fn($b) => amin($b['fin']) - amin($b['inicio']), $bloques));
    ?>
    <div class="cab-pag">
      <h1><?= h(ucfirst(fecha_larga($hoy))) ?> <small><?= h(tipo_dia_txt($d)) ?></small></h1>
      <?= tiempo_chip($hoy) ?>
      <span class="derecha fila-btn">
        <button class="btn nuevo-bloque" data-fecha="<?= h($hoy) ?>">+ Bloque</button>
        <?= form_accion_inicio('replanificar') ?><button class="btn prim" title="Recoloca lo automático en los huecos libres">↻ Replanificar</button></form>
      </span>
    </div>

    <div class="kpis">
      <?php foreach (['oposicion', 'deporte', 'youtube'] as $a): if (actividad($a)['activa']): ?>
        <a class="kpi" href="<?= url('semana') ?>"><?php barra_semana($a, $l); ?></a>
      <?php endif; endforeach; ?>
      <div class="kpi noche">
        <span>Esta noche</span>
        <b class="kpi-txt">A la cama a las <?= h(hm($d['acostarse'])) ?></b>
        <small>Mañana te levantas a las <?= h(hm($dm['levantarse'])) ?> · <?= h(mb_strtolower(tipo_dia_txt($dm))) ?></small>
      </div>
    </div>

    <div class="dos-col">
      <div>
        <section class="card">
          <h2>Hoy <small><?= h(horas($ocupado)) ?> planificadas de <?= h(horas($libre_min)) ?> disponibles</small></h2>
          <?php if ($bloques || $fijos): ?>
            <ul class="bl-lista">
              <?php foreach ($fijos as $x) { linea_fijo($x); } ?>
              <?php foreach ($bloques as $b) { linea_bloque_html($b); } ?>
            </ul>
          <?php else: ?><p class="vacio">Nada planificado para hoy. Disfruta del tiempo libre.</p><?php endif; ?>
        </section>
        <?php if ($sin): ?>
        <section class="card aviso-card" id="sin-marcar">
          <h2>¿Lo hiciste? <small>de días anteriores</small></h2>
          <p class="mini-txt">Si no lo marcas, el planificador cree que no se hizo y lo vuelve a colocar. A los 3 días pasa solo a «no hecho».</p>
          <ul class="bl-lista"><?php foreach ($sin as $b) { linea_bloque_html($b, true); } ?></ul>
          <?= form_accion_inicio('todos_hechos') ?><button class="btn-sm" data-confirm="¿Marcar todos estos como hechos?">Marcar todos como hechos</button></form>
        </section>
        <?php endif; ?>
        <section class="card">
          <h2>Mañana, <?= h(fecha_larga($man)) ?> <small><a href="<?= url('semana') ?>">ver semana →</a></small></h2>
          <?php $fm = fijos_de($man); if ($manana || $fm): ?>
            <ul class="bl-lista compacta"><?php foreach ($fm as $x) { linea_fijo($x); } foreach ($manana as $b) { linea_bloque_html($b); } ?></ul>
          <?php else: ?><p class="vacio">Nada planificado.</p><?php endif; ?>
        </section>
      </div>
      <div>
        <?php if ($n === 7 || $n === 1): $sr = $n === 7 ? $l : sumar_dias($l, -7); if (!valor('SELECT cerrada_el FROM revisiones WHERE semana = ?', [$sr])): ?>
        <section class="card ritual">
          <h2>Revisión semanal</h2>
          <p>Diez minutos: mira qué salió, apunta qué cambiar y deja lista la semana que viene.</p>
          <a class="btn prim" href="<?= url('revision', ['s' => $sr]) ?>">Hacer la revisión →</a>
        </section>
        <?php endif; endif; ?>
        <section class="card">
          <h2>Avisos</h2>
          <?php lista_avisos(avisos()); ?>
        </section>
        <section class="card">
          <h2>Fin de semana</h2>
          <?php $sab = sumar_dias($l, $n === 7 ? 12 : 5); ?>
          <ul class="lista-simple">
            <?php foreach ([$sab, sumar_dias($sab, 1)] as $f): ?>
              <li><b><?= h(ucfirst(fecha_corta($f))) ?></b> <?= tiempo_chip($f) ?: '<small class="gris">sin previsión todavía</small>' ?>
                <?php foreach (filas("SELECT titulo FROM bloques WHERE fecha = ? AND actividad = 'youtube' AND subtipo = 'exterior' AND estado = 'pendiente'", [$f]) as $e): ?><br><small>▶ <?= h($e['titulo']) ?></small><?php endforeach; ?>
                <?php foreach (fijos_de($f) as $x): ?><br><small>☀ <?= h($x['titulo']) ?></small><?php endforeach; ?></li>
            <?php endforeach; ?>
          </ul>
        </section>
        <section class="card">
          <h2>Oposición <small><a href="<?= url('oposicion') ?>">ver →</a></small></h2>
          <?php if ($op['semanas'] !== null): ?>
            <p class="grande"><b><?= (int)$op['semanas'] ?></b> semanas <small class="gris">hasta el <?= h(fecha_corta($op['fecha'])) ?> (fecha prevista)</small></p>
          <?php endif; ?>
          <p class="mini-txt">Temas estudiados: <?= $op['total_temas'] - $op['temas']['pendiente'] ?> de <?= $op['total_temas'] ?> · llevas <?= h(horas($op['min_hecho'])) ?> en total.</p>
        </section>
        <?php if ($prox_ocio): ?>
        <section class="card">
          <h2>Próximos planes</h2>
          <ul class="bl-lista compacta"><?php foreach ($prox_ocio as $x) { linea_fijo($x, true); } ?></ul>
        </section>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_fin();
}

/* ---------------- Semana ---------------- */

function vista_semana(string $f): void
{
    layout_inicio('Semana', 'semana');
    $l = lunes_de($f);
    $dom = sumar_dias($l, 6);
    $hoy = hoy();
    $px = 1; // píxeles por minuto (en CSS: --pxm)
    $tit = 'Semana del ' . (int)substr($l, 8) . ' ' . MESES_C[(int)substr($l, 5, 2)] . ' al ' . (int)substr($dom, 8) . ' ' . MESES_C[(int)substr($dom, 5, 2)];
    $dias = rango_fechas($l, $dom);
    ?>
    <div class="cab-pag">
      <a class="btn-sm" href="<?= url('semana', ['f' => sumar_dias($l, -7)]) ?>" aria-label="Semana anterior">←</a>
      <h1><?= h($tit) ?></h1>
      <a class="btn-sm" href="<?= url('semana', ['f' => sumar_dias($l, 7)]) ?>" aria-label="Semana siguiente">→</a>
      <?php if ($l !== lunes_de($hoy)): ?><a class="btn-sm" href="<?= url('semana') ?>">Esta semana</a><?php endif; ?>
      <span class="derecha fila-btn">
        <button class="btn nuevo-bloque" data-fecha="<?= h(max($hoy, $l)) ?>">+ Bloque</button>
        <?= form_accion_inicio('replanificar') ?><button class="btn prim" title="Coloca lo que falta; lo que ya está bien se queda donde está">↻ Replanificar</button></form>
        <?= form_accion_inicio('replanificar') ?><input type="hidden" name="desde_cero" value="1"><button class="btn-sm" data-confirm="Se recoloca desde cero todo lo automático pendiente (lo hecho, lo fijado y lo tuyo no se toca). ¿Seguir?" title="Recoloca desde cero todo lo automático pendiente">Reorganizar todo</button></form>
      </span>
    </div>
    <div class="objs-fila">
      <?php foreach (['oposicion', 'deporte', 'youtube'] as $a): if (actividad($a)['activa']): ?><div class="card obj-mini"><?php barra_semana($a, $l); ?></div><?php endif; endforeach; ?>
    </div>
    <p class="leyenda">
      <?php foreach (['clases', 'oposicion', 'youtube', 'deporte', 'ocio', 'obligacion'] as $a): ?><?= chip_act($a) ?> <?php endforeach; ?>
      <small class="gris">· Arrastra un bloque para moverlo (queda fijado). Púlsalo para editarlo. Lo gris es tiempo no disponible.</small>
    </p>

    <div class="rejilla" style="--h:<?= (REJILLA_FIN - REJILLA_INI) * $px ?>px">
      <div class="rj-horas">
        <div class="rj-cab"></div>
        <div class="rj-col-h"><?php for ($m = REJILLA_INI; $m < REJILLA_FIN; $m += 60): ?><span style="top:<?= ($m - REJILLA_INI) * $px ?>px"><?= h(hm($m)) ?></span><?php endfor; ?></div>
      </div>
      <?php foreach ($dias as $d):
          $di = dia_info($d);
          $bl = filas("SELECT * FROM bloques WHERE fecha = ? AND estado <> 'cancelado' ORDER BY inicio", [$d]);
          $libre = minutos_libres($di['franjas']);
          $usado = 0;
          foreach ($bl as $b) {
              $usado += amin($b['fin']) - amin($b['inicio']);
          } ?>
        <div class="rj-dia <?= $d === $hoy ? 'es-hoy' : '' ?> <?= $d < $hoy ? 'pasado' : '' ?> <?= $di['laborable'] ? '' : 'libre' ?>">
          <div class="rj-cab">
            <b><?= h(DIAS_C[(int)date('N', strtotime($d))]) ?> <?= (int)substr($d, 8) ?></b> <?= tiempo_chip($d) ?>
            <small><?= h(tipo_dia_txt($di)) ?></small>
            <small class="gris">🛏 <?= h(hm($di['acostarse'])) ?> · libre <?= h(horas(max(0, $libre - $usado))) ?></small>
          </div>
          <div class="rj-col" data-fecha="<?= h($d) ?>">
            <?php // Tiempo no disponible (sombreado)
            $disp = $di['franjas'];
            $cursor = REJILLA_INI;
            foreach (array_merge($disp, [[REJILLA_FIN, REJILLA_FIN]]) as [$a, $b]):
                if ($a > $cursor): ?><div class="rj-no" style="top:<?= ($cursor - REJILLA_INI) * $px ?>px;height:<?= (min($a, REJILLA_FIN) - $cursor) * $px ?>px"></div><?php endif;
                $cursor = max($cursor, $b);
            endforeach; ?>
            <?php for ($m = REJILLA_INI + 60; $m < REJILLA_FIN; $m += 60): ?><i class="rj-linea" style="top:<?= ($m - REJILLA_INI) * $px ?>px"></i><?php endfor; ?>
            <?php if ($d === $hoy): $ya = (int)date('G') * 60 + (int)date('i'); if ($ya > REJILLA_INI && $ya < REJILLA_FIN): ?><i class="rj-ahora" style="top:<?= ($ya - REJILLA_INI) * $px ?>px"></i><?php endif; endif; ?>
            <?php foreach (fijos_de($d) as $x):
                $a = max(REJILLA_INI, (int)$x['a']);
                $b = min(REJILLA_FIN, (int)$x['b']); ?>
              <a class="rj-bl fijo" href="<?= url('agenda') ?>#fijo-<?= (int)$x['id'] ?>" style="top:<?= ($a - REJILLA_INI) * $px ?>px;height:<?= max(18, ($b - $a) * $px) ?>px;--c:<?= h(color_act($x['categoria'])) ?>" title="<?= h($x['titulo']) ?>">
                <span class="t"><?= h($x['titulo']) ?></span><span class="hh"><?= $x['dia_completo'] ? 'todo el día' : h($x['inicio'] . '–' . $x['fin']) ?></span></a>
            <?php endforeach; ?>
            <?php foreach ($bl as $b):
                $a = amin($b['inicio']);
                $z = amin($b['fin']);
                $top = (max(REJILLA_INI, $a) - REJILLA_INI) * $px;
                $alto = max(16, (min(REJILLA_FIN, $z) - max(REJILLA_INI, $a)) * $px); ?>
              <div class="rj-bl editar-bloque est-<?= h($b['estado']) ?> <?= $b['fijado'] ? 'fijado' : '' ?> <?= $alto < 34 ? 'bajo' : '' ?>" <?= $b['estado'] === 'pendiente' ? 'data-arrastrable="1"' : '' ?><?= datos_bloque($b) ?>
                   style="top:<?= $top ?>px;height:<?= $alto ?>px;--c:<?= h(color_act($b['actividad'])) ?>" title="<?= h($b['inicio'] . '–' . $b['fin'] . ' · ' . $b['titulo']) ?>">
                <span class="t"><?= $b['estado'] === 'hecho' ? '✓ ' : ($b['estado'] === 'no_hecho' ? '✗ ' : '') ?><?= h($b['titulo']) ?></span><span class="hh"><?= h($b['inicio'] . '–' . $b['fin']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="semana-lista">
      <?php foreach ($dias as $d):
          $di = dia_info($d);
          $bl = filas("SELECT * FROM bloques WHERE fecha = ? AND estado <> 'cancelado' ORDER BY inicio", [$d]);
          $fx = fijos_de($d); ?>
        <section class="card <?= $d === $hoy ? 'es-hoy' : '' ?>">
          <h2><?= h(ucfirst(fecha_larga($d))) ?> <small><?= h(tipo_dia_txt($di)) ?> · 🛏 <?= h(hm($di['acostarse'])) ?></small> <?= tiempo_chip($d) ?></h2>
          <?php if ($bl || $fx): ?><ul class="bl-lista compacta"><?php foreach ($fx as $x) { linea_fijo($x); } foreach ($bl as $b) { linea_bloque_html($b); } ?></ul>
          <?php else: ?><p class="vacio">Libre.</p><?php endif; ?>
          <button class="btn-sm nuevo-bloque" data-fecha="<?= h($d) ?>">+ Bloque</button>
        </section>
      <?php endforeach; ?>
    </div>
    <p class="mini-txt">Último plan: <?= h(ajuste('plan_ultimo', 'nunca')) ?>. Al replanificar, lo que ya está bien se queda donde está y solo se coloca lo que falta; lo que mueves o creas tú queda fijado. Si borras un bloque automático, esa semana no se vuelve a poner.</p>
    <?php
    layout_fin();
}
