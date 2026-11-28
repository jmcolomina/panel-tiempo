<?php
/** Vistas: Agenda (citas fijas), Objetivos (configuración de actividades), Oposición y Revisión semanal. */
declare(strict_types=1);

/** [["17:00","20:00"],…] → "17:00-20:00, 21:45-22:30" */
function franjas_txt(array $l): string
{
    return implode(', ', array_map(fn($v) => is_array($v) && count($v) === 2 ? $v[0] . '-' . $v[1] : '', $l));
}

/** "17:00-20:00, 21:45-22:30" → [["17:00","20:00"],…] (ignora lo que no se entienda) */
function leer_franjas(string $t): array
{
    $r = [];
    foreach (preg_split('/[,;\n]+/', $t) as $p) {
        if (preg_match('/(\d{1,2})[:.h](\d{2})\s*[-–a]+\s*(\d{1,2})[:.h](\d{2})/u', $p, $m)) {
            $a = sprintf('%02d:%s', $m[1], $m[2]);
            $b = sprintf('%02d:%s', $m[3], $m[4]);
            if (es_hora($a) && es_hora($b) && $b > $a) {
                $r[] = [$a, $b];
            }
        }
    }
    return $r;
}

/* ---------------- Agenda ---------------- */

function form_fijo(array $x = []): void
{
    $nuevo = empty($x['id']);
    echo form_accion_inicio('fijo_guardar', (int)($x['id'] ?? 0), 'mini');
    ?>
      <div class="dos">
        <label>Qué<input name="titulo" required maxlength="200" value="<?= h($x['titulo'] ?? '') ?>" placeholder="Excursión, claustro, cena con amigos…"></label>
        <label>Tipo<select name="categoria"><?= opciones(CATEGORIAS_FIJO, $x['categoria'] ?? 'ocio') ?></select></label>
      </div>
      <div class="dos">
        <label>Día<input type="date" name="fecha" required value="<?= h($x['fecha'] ?? hoy()) ?>"></label>
        <label>Hasta (si dura varios días)<input type="date" name="fecha_fin" value="<?= h($x['fecha_fin'] ?? '') ?>"></label>
      </div>
      <label class="chk"><input type="checkbox" name="dia_completo" value="1" <?= !empty($x['dia_completo']) ? 'checked' : '' ?>> Todo el día</label>
      <div class="dos">
        <label>Desde<input type="time" name="inicio" value="<?= h($x['inicio'] ?? '') ?>" step="300"></label>
        <label>Hasta<input type="time" name="fin" value="<?= h($x['fin'] ?? '') ?>" step="300"></label>
      </div>
      <label>Notas<textarea name="notas" rows="2" maxlength="1000"><?= h($x['notas'] ?? '') ?></textarea></label>
      <div class="fila-btn">
        <button class="btn prim"><?= $nuevo ? 'Añadir a la agenda' : 'Guardar' ?></button>
        <?php if (!$nuevo): ?><button class="btn" name="borrar" value="1" data-confirm="¿Borrar esta cita?">Borrar</button><?php endif; ?>
      </div>
      <p class="mini-txt">Al guardar se replanifica la semana: lo automático que choque se recoloca.</p>
    </form>
    <?php
}

function vista_agenda(): void
{
    layout_inicio('Agenda', 'agenda');
    $hoy = hoy();
    $prox = filas("SELECT * FROM fijos WHERE COALESCE(NULLIF(fecha_fin,''), fecha) >= ? ORDER BY fecha, inicio", [$hoy]);
    $pas = filas("SELECT * FROM fijos WHERE COALESCE(NULLIF(fecha_fin,''), fecha) < ? ORDER BY fecha DESC LIMIT 30", [$hoy]);
    ?>
    <div class="cab-pag"><h1>Agenda <small>planes de ocio, obligaciones y asuntos personales</small></h1></div>
    <div class="dos-col">
      <div>
        <section class="card">
          <h2>Próximas</h2>
          <?php if (!$prox): ?><p class="vacio">No hay nada en la agenda.</p><?php endif; ?>
          <ul class="agenda">
          <?php foreach ($prox as $x): ?>
            <li id="fijo-<?= (int)$x['id'] ?>" style="--c:<?= h(color_act($x['categoria'])) ?>">
              <div class="ag-f"><b><?= h(ucfirst(fecha_corta($x['fecha']))) ?></b><?= $x['fecha_fin'] && $x['fecha_fin'] > $x['fecha'] ? '<br><small>al ' . h(fecha_corta($x['fecha_fin'])) . '</small>' : '' ?></div>
              <div class="ag-t"><b><?= h($x['titulo']) ?></b> <?= chip_act($x['categoria']) ?><br>
                <small class="gris"><?= $x['dia_completo'] ? 'Todo el día' : h($x['inicio'] . '–' . $x['fin']) ?> · <?= h(relativo($x['fecha'])) ?></small>
                <?php if ($x['notas'] !== ''): ?><br><small><?= h($x['notas']) ?></small><?php endif; ?></div>
              <details class="pop izq"><summary class="btn-sm">✎</summary><div class="pop-body"><?php form_fijo($x); ?></div></details>
            </li>
          <?php endforeach; ?>
          </ul>
        </section>
        <?php if ($pas): ?>
        <section class="card">
          <h2>Pasadas</h2>
          <ul class="lista-simple peq"><?php foreach ($pas as $x): ?><li><?= h(fecha_corta($x['fecha'])) ?> · <?= h($x['titulo']) ?> <small class="gris"><?= h(CATEGORIAS_FIJO[$x['categoria']] ?? '') ?></small></li><?php endforeach; ?></ul>
        </section>
        <?php endif; ?>
      </div>
      <div>
        <section class="card">
          <h2>Añadir</h2>
          <?php form_fijo(); ?>
        </section>
        <section class="card">
          <h2>Cómo funciona</h2>
          <ul class="lista-simple">
            <li><b>Ocio</b>: excursiones, escapadas, paseos, quedadas. Se reserva primero y lo demás se coloca alrededor.</li>
            <li><b>Obligación</b>: claustros, evaluaciones, reuniones de tarde… cuando lleguen, apúntalas aquí.</li>
            <li>Una cita de <b>todo el día</b> deja ese día sin planificar; la preparación de clases se adelanta al día anterior.</li>
            <li>El planificador deja además <b><?= h(horas((int)horario()['libre_finde_min'])) ?> libres</b> cada fin de semana sin planificar nada (se cambia en Ajustes).</li>
          </ul>
        </section>
      </div>
    </div>
    <?php
    layout_fin();
}

/* ---------------- Objetivos ---------------- */

function vista_objetivos(): void
{
    layout_inicio('Objetivos', 'objetivos');
    $acts = actividades();
    $orden = ajuste_json('orden_prioridades', ORDEN_DEF) ?: ORDEN_DEF;
    $mats = filas('SELECT * FROM materias ORDER BY codigo');
    $doc = (bool)ajuste('remoto_docente_url', '');
    ?>
    <div class="cab-pag"><h1>Objetivos y preferencias</h1></div>
    <p class="mini-txt">Todo lo que aquí cambies se aplica al replanificar (se hace solo al guardar).</p>
    <div class="cards">
      <?php foreach (['oposicion', 'deporte', 'youtube', 'clases'] as $c): $a = $acts[$c] ?? actividad($c); $pr = $a['prefs']; ?>
      <section class="card act-card" style="--c:<?= h(color_act($c)) ?>">
        <h2><?= chip_act($c) ?> <?= h($a['nombre']) ?></h2>
        <?= form_accion_inicio('actividad_guardar', 0, 'mini') ?>
          <input type="hidden" name="clave" value="<?= h($c) ?>">
          <?php if ($c !== 'clases'): $u = ['horas' => 'horas', 'sesiones' => 'sesiones', 'videos' => 'vídeos'][$a['unidad']] ?? $a['unidad']; ?>
          <div class="dos">
            <label>Mínimo a la semana (<?= h($u) ?>)<input name="min_semana" inputmode="decimal" value="<?= h(str_replace('.', ',', (string)(float)$a['min_semana'])) ?>"></label>
            <label>Ideal a la semana (<?= h($u) ?>)<input name="ideal_semana" inputmode="decimal" value="<?= h(str_replace('.', ',', (string)(float)$a['ideal_semana'])) ?>"></label>
          </div>
          <?php endif; ?>
          <?php if ($c === 'oposicion' || $c === 'deporte'): ?>
          <div class="dos">
            <label>Minutos por sesión<input type="number" name="duracion" min="15" max="240" step="5" value="<?= (int)$a['duracion'] ?>"></label>
            <label>Máximo de sesiones al día<input type="number" name="max_dia" min="1" max="4" value="<?= (int)$a['max_dia'] ?>"></label>
          </div>
          <label>Franjas preferidas entre semana<input name="franjas" value="<?= h(franjas_txt($pr['franjas'] ?? [])) ?>" placeholder="17:00-20:00, 21:45-22:30"></label>
          <label>Franjas preferidas en días libres<input name="finde_franjas" value="<?= h(franjas_txt($pr['finde_franjas'] ?? [])) ?>" placeholder="09:30-13:30"></label>
          <?php endif; ?>
          <?php if ($c === 'oposicion'): $pt = $pr['partes'] ?? []; ?>
          <fieldset class="partes"><legend>Reparto del tiempo entre las partes (%)</legend>
            <?php foreach (PARTES_OPOSICION as $k => $v): ?><label><?= h($v) ?><input type="number" name="parte_<?= h($k) ?>" min="0" max="100" value="<?= (int)($pt[$k] ?? 0) ?>"></label><?php endforeach; ?>
          </fieldset>
          <?php elseif ($c === 'deporte'): ?>
          <label>Qué haces (aparece en el bloque)<input name="texto" maxlength="80" value="<?= h($pr['texto'] ?? '') ?>" placeholder="pesas, bici estática, saco"></label>
          <?php elseif ($c === 'youtube'): ?>
          <div class="dos">
            <label>Grabar exterior (min)<input type="number" name="exterior_min" min="30" max="360" step="15" value="<?= (int)($pr['exterior_min'] ?? 150) ?>"></label>
            <label>Grabar en el estudio (min)<input type="number" name="interior_min" min="30" max="300" step="15" value="<?= (int)($pr['interior_min'] ?? 90) ?>"></label>
          </div>
          <div class="dos">
            <label>Editar (min)<input type="number" name="editar_min" min="15" max="300" step="15" value="<?= (int)($pr['editar_min'] ?? 60) ?>"></label>
            <label>Publicar (min · 0 = no planificar)<input type="number" name="publicar_min" min="0" max="120" step="5" value="<?= (int)($pr['publicar_min'] ?? 15) ?>"></label>
          </div>
          <div class="dos">
            <label>El vídeo mínimo es…<select name="minimo_tipo"><?= opciones(['exterior' => 'el de exterior', 'interior' => 'el de estudio'], $pr['minimo_tipo'] ?? 'exterior') ?></select></label>
            <label>Editar como mucho a los (días)<input type="number" name="editar_en_dias" min="1" max="7" value="<?= (int)($pr['editar_en_dias'] ?? 3) ?>"></label>
          </div>
          <label>Franjas para grabar en exterior (días libres; se recortan solas a la puesta de sol)<input name="exterior_franjas" value="<?= h(franjas_txt($pr['exterior_franjas'] ?? [])) ?>"></label>
          <label>Franjas para grabar en el estudio<input name="interior_franjas" value="<?= h(franjas_txt($pr['interior_franjas'] ?? [])) ?>"></label>
          <label>Lluvia máxima para grabar fuera (%)<input type="number" name="lluvia_max" min="0" max="100" step="5" value="<?= (int)($pr['lluvia_max'] ?? 40) ?>"></label>
          <?php elseif ($c === 'clases'): ?>
          <p class="mini-txt">Se prepara la víspera de cada día con clase (si no cabe, el día anterior). La duración es la suma de los minutos de las materias de ese día (tabla de abajo). <?= $doc ? 'Los días con clase salen del panel docente.' : 'Sin conexión con el panel docente se usan los días de la tabla.' ?></p>
          <label>Franjas preferidas<input name="franjas" value="<?= h(franjas_txt($pr['franjas'] ?? [])) ?>" placeholder="17:00-19:30"></label>
          <?php endif; ?>
          <div class="dos">
            <label>Color<input type="color" name="color" value="<?= h(color_act($c)) ?>"></label>
            <label class="chk abajo"><input type="checkbox" name="activa" value="1" <?= $a['activa'] ? 'checked' : '' ?>> Planificar esta actividad</label>
          </div>
          <button class="btn prim">Guardar</button>
        </form>
      </section>
      <?php endforeach; ?>

      <section class="card">
        <h2>Prioridades</h2>
        <p class="mini-txt">Cuando no cabe todo, se coloca en este orden (antes de todo, preparar clases). Pon el número de orden.</p>
        <?= form_accion_inicio('prioridades', 0, 'mini') ?>
          <?php foreach (ORDEN_DEF as $paso): [$ac, $niv] = explode(':', $paso); $pos = array_search($paso, $orden, true); ?>
            <label class="fila-prio"><input type="number" name="orden[<?= h($paso) ?>]" min="1" max="9" value="<?= $pos === false ? 9 : $pos + 1 ?>" class="num"> <?= h(ACTIVIDADES[$ac]) ?> · <?= $niv === 'min' ? 'mínimo' : 'ideal' ?></label>
          <?php endforeach; ?>
          <button class="btn prim">Guardar</button>
        </form>
      </section>
    </div>

    <section class="card">
      <h2>Materias <small>minutos de preparación y corrección por sesión</small></h2>
      <?= form_accion_inicio('materias_guardar', 0, 'mini') ?>
        <div class="tabla-scroll"><table class="tabla">
          <thead><tr><th>Materia</th><th>Minutos por sesión</th><th>Días con clase<?= $doc ? ' (si falla el panel docente)' : '' ?></th><th>Fin de clases</th><th>Activa</th></tr></thead>
          <tbody>
          <?php foreach ($mats as $m): $ds = explode(',', (string)$m['dias']); ?>
            <tr>
              <td><b><?= h($m['codigo']) ?></b><br><small class="gris"><?= h($m['nombre']) ?></small></td>
              <td><select name="minutos[<?= h($m['codigo']) ?>]"><?= opciones([15 => '15 · muy ligero', 30 => '30 · ligero', 45 => '45', 60 => '60 · normal', 90 => '90', 120 => '120 · pesado', 150 => '150', 180 => '180'], (int)$m['minutos']) ?></select></td>
              <td class="dias-chk"><?php foreach (['1' => 'L', '2' => 'M', '3' => 'X', '4' => 'J', '5' => 'V'] as $k => $v): ?><label><input type="checkbox" name="dias[<?= h($m['codigo']) ?>][]" value="<?= $k ?>" <?= in_array((string)$k, $ds, true) ? 'checked' : '' ?>><?= $v ?></label><?php endforeach; ?></td>
              <td><input type="date" name="fin_clases[<?= h($m['codigo']) ?>]" value="<?= h($m['fin_clases'] ?? '') ?>"></td>
              <td><input type="checkbox" name="activa[<?= h($m['codigo']) ?>]" value="1" <?= $m['activa'] ? 'checked' : '' ?>></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <button class="btn prim">Guardar materias</button>
      </form>
    </section>
    <?php
    layout_fin();
}

/* ---------------- Oposición ---------------- */

function vista_oposicion(): void
{
    layout_inicio('Oposición', 'oposicion');
    $o = oposicion_resumen();
    $temas = filas('SELECT * FROM temas ORDER BY numero');
    $hoy = hoy();
    $l = lunes_de($hoy);
    $estudiados = $o['total_temas'] - $o['temas']['pendiente'];
    // Horas por semana (últimas 8)
    $sem = [];
    for ($i = 7; $i >= 0; $i--) {
        $s = sumar_dias($l, -7 * $i);
        $p = progreso_semana('oposicion', $s);
        $sem[] = [$s, $p['hecho'], $p['min'], $p['ideal']];
    }
    $max = max(1, ...array_map(fn($x) => max($x[1], $x[3]), $sem));
    $pct = actividad('oposicion')['prefs']['partes'] ?? [];
    ?>
    <div class="cab-pag"><h1>Oposición <small>Profesor de Secundaria · Informática</small></h1></div>
    <div class="kpis">
      <div class="kpi"><span>Fecha prevista</span><b class="kpi-txt"><?= $o['fecha'] ? h(fecha_corta($o['fecha'])) : '—' ?></b><small><?= $o['semanas'] !== null ? $o['semanas'] . ' semanas' : 'Ponla abajo' ?></small></div>
      <div class="kpi"><span>Temas estudiados</span><b><?= $estudiados ?> <small>/ <?= $o['total_temas'] ?></small></b><small>Repasados <?= $o['temas']['repasado'] + $o['temas']['dominado'] ?> · dominados <?= $o['temas']['dominado'] ?></small></div>
      <div class="kpi"><span>Ritmo necesario</span><b><?= h(str_replace('.', ',', (string)$o['temas_semana'])) ?></b><small>temas nuevos por semana (deja 2 semanas de repaso al final)</small></div>
      <div class="kpi"><span>Horas hechas</span><b><?= h(horas($o['min_hecho'])) ?></b><small><?php foreach ($o['partes'] as $k => $v): ?><?= h(PARTES_OPOSICION[$k]) ?> <?= h(horas($v)) ?> · <?php endforeach; ?></small></div>
    </div>
    <div class="dos-col">
      <div>
        <section class="card">
          <h2>Temario <small>marca cómo llevas cada tema</small></h2>
          <?= form_accion_inicio('temas_guardar', 0, 'mini') ?>
            <div class="temas">
              <?php foreach ($temas as $t): ?>
                <div class="tema t-<?= h($t['estado']) ?>">
                  <b><?= (int)$t['numero'] ?></b>
                  <input name="titulo[<?= (int)$t['numero'] ?>]" value="<?= h($t['titulo']) ?>" placeholder="Título del tema <?= (int)$t['numero'] ?>" maxlength="250">
                  <select name="estado[<?= (int)$t['numero'] ?>]"><?= opciones(ESTADOS_TEMA, $t['estado']) ?></select>
                </div>
              <?php endforeach; ?>
            </div>
            <button class="btn prim">Guardar el temario</button>
          </form>
        </section>
      </div>
      <div>
        <section class="card">
          <h2>Horas por semana</h2>
          <div class="barras">
            <?php foreach ($sem as [$s, $h, $mn, $id]): ?>
              <div class="barra-v" title="Semana del <?= h(fecha_corta($s)) ?>: <?= h(str_replace('.', ',', (string)round($h, 1))) ?> h">
                <span style="height:<?= round($h / $max * 100) ?>%;--c:<?= h(color_act('oposicion')) ?>"></span>
                <i style="bottom:<?= round($mn / $max * 100) ?>%" title="Mínimo"></i>
                <small><?= (int)substr($s, 8) ?>/<?= (int)substr($s, 5, 2) ?></small>
              </div>
            <?php endforeach; ?>
          </div>
          <p class="mini-txt">La raya marca el mínimo de cada semana.</p>
        </section>
        <section class="card">
          <h2>Plan</h2>
          <?= form_accion_inicio('oposicion_guardar', 0, 'mini') ?>
            <div class="dos">
              <label>Fecha prevista del examen<input type="date" name="fecha" value="<?= h($o['fecha']) ?>"></label>
              <label>Número de temas<input type="number" name="n_temas" min="1" max="200" value="<?= (int)$o['total_temas'] ?>"></label>
            </div>
            <label>Notas (convocatoria, cambios en las listas de interinos…)<textarea name="nota" rows="4" maxlength="3000"><?= h(ajuste('oposicion_nota', '')) ?></textarea></label>
            <p class="mini-txt">Reparto actual: <?php foreach (PARTES_OPOSICION as $k => $v): ?><?= h($v) ?> <?= (int)($pct[$k] ?? 0) ?> % · <?php endforeach; ?><a href="<?= url('objetivos') ?>">cambiar</a></p>
            <button class="btn prim">Guardar</button>
          </form>
        </section>
      </div>
    </div>
    <?php
    layout_fin();
}

/* ---------------- Revisión semanal ---------------- */

function vista_revision(string $s): void
{
    layout_inicio('Revisión', 'revision');
    $l = lunes_de($s);
    $dom = sumar_dias($l, 6);
    $r = fila('SELECT * FROM revisiones WHERE semana = ?', [$l]) ?? [];
    $no = filas("SELECT * FROM bloques WHERE fecha BETWEEN ? AND ? AND estado IN ('no_hecho','pendiente') AND fecha < ? AND actividad NOT IN ('ocio','obligacion','personal') ORDER BY fecha, inicio", [$l, $dom, hoy()]);
    $por_act = filas("SELECT actividad, estado, SUM((CAST(substr(fin,1,2) AS INTEGER)*60+CAST(substr(fin,4,2) AS INTEGER))-(CAST(substr(inicio,1,2) AS INTEGER)*60+CAST(substr(inicio,4,2) AS INTEGER))) m, COUNT(*) n FROM bloques WHERE fecha BETWEEN ? AND ? GROUP BY actividad, estado", [$l, $dom]);
    $tab = [];
    foreach ($por_act as $x) {
        $tab[$x['actividad']][$x['estado']] = (int)$x['m'];
    }
    $hist = filas('SELECT * FROM revisiones ORDER BY semana DESC LIMIT 12');
    ?>
    <div class="cab-pag">
      <a class="btn-sm" href="<?= url('revision', ['s' => sumar_dias($l, -7)]) ?>">←</a>
      <h1>Revisión · semana del <?= h(fecha_corta($l)) ?></h1>
      <a class="btn-sm" href="<?= url('revision', ['s' => sumar_dias($l, 7)]) ?>">→</a>
      <?php if (!empty($r['cerrada_el'])): ?><span class="tag verde">cerrada el <?= h($r['cerrada_el']) ?></span><?php endif; ?>
    </div>
    <div class="dos-col">
      <div>
        <section class="card">
          <h2>Objetivos</h2>
          <?php foreach (['oposicion', 'deporte', 'youtube'] as $a): if (actividad($a)['activa']): ?><?php barra_semana($a, $l); ?><?php endif; endforeach; ?>
        </section>
        <section class="card">
          <h2>Tiempo por actividad</h2>
          <table class="tabla"><thead><tr><th>Actividad</th><th>Hecho</th><th>No hecho</th></tr></thead><tbody>
          <?php foreach (ACTIVIDADES as $k => $v): if (!isset($tab[$k])) { continue; } ?>
            <tr><td><?= chip_act($k) ?></td><td><?= h(horas($tab[$k]['hecho'] ?? 0)) ?></td><td><?= h(horas(($tab[$k]['no_hecho'] ?? 0) + ($tab[$k]['pendiente'] ?? 0))) ?></td></tr>
          <?php endforeach; ?>
          </tbody></table>
        </section>
        <?php if ($no): ?>
        <section class="card">
          <h2>Lo que no salió <small><?= count($no) ?></small></h2>
          <ul class="bl-lista compacta"><?php foreach ($no as $b) { linea_bloque_html($b, true); } ?></ul>
        </section>
        <?php endif; ?>
      </div>
      <div>
        <section class="card">
          <h2>Tu valoración</h2>
          <?= form_accion_inicio('revision_guardar', 0, 'mini') ?>
            <input type="hidden" name="semana" value="<?= h($l) ?>">
            <fieldset class="nota-5"><legend>¿Cómo ha ido la semana?</legend>
              <?php for ($i = 1; $i <= 5; $i++): ?><label><input type="radio" name="valoracion" value="<?= $i ?>" <?= (int)($r['valoracion'] ?? 0) === $i ? 'checked' : '' ?>> <?= $i ?></label><?php endfor; ?>
            </fieldset>
            <label>Qué ha ido bien<textarea name="bien" rows="2" maxlength="2000"><?= h($r['bien'] ?? '') ?></textarea></label>
            <label>Qué ha fallado (y por qué)<textarea name="mal" rows="2" maxlength="2000"><?= h($r['mal'] ?? '') ?></textarea></label>
            <label>Qué cambio para la semana que viene<textarea name="cambios" rows="2" maxlength="2000"><?= h($r['cambios'] ?? '') ?></textarea></label>
            <div class="fila-btn">
              <button class="btn prim" name="cerrar" value="1">Cerrar la revisión y planificar la siguiente</button>
              <button class="btn">Solo guardar</button>
            </div>
          </form>
          <p class="mini-txt">Si quieres que Claude ajuste algo (objetivos, horarios, reglas), díselo con /actualizar-tiempo: leerá esta revisión.</p>
        </section>
        <?php if ($hist): ?>
        <section class="card">
          <h2>Semanas anteriores</h2>
          <ul class="lista-simple"><?php foreach ($hist as $x): ?>
            <li><a href="<?= url('revision', ['s' => $x['semana']]) ?>">Semana del <?= h(fecha_corta($x['semana'])) ?></a> <?= $x['valoracion'] ? '<b>' . (int)$x['valoracion'] . '/5</b>' : '' ?>
              <?php foreach (['oposicion', 'deporte', 'youtube'] as $a): $p = progreso_semana($a, $x['semana']); ?>
                <span class="tag <?= in_array($p['estado'], ['ideal', 'minimo'], true) ? 'verde' : 'rojo' ?>"><?= h(ICONOS[$a]) ?> <?= h(fmt_unidad($p['hecho'], actividad($a)['unidad'])) ?></span>
              <?php endforeach; ?></li>
          <?php endforeach; ?></ul>
        </section>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_fin();
}
