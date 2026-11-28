<?php
/** Vistas: Ajustes (horario, periodos, festivos, conexiones, copias…) y revisión de paquetes. */
declare(strict_types=1);

function form_periodo(array $p = []): void
{
    $o = json_decode((string)($p['objetivos'] ?? '{}'), true) ?: [];
    echo form_accion_inicio('periodo_guardar', (int)($p['id'] ?? 0), 'mini');
    ?>
      <div class="dos">
        <label>Nombre<input name="nombre" required maxlength="80" value="<?= h($p['nombre'] ?? '') ?>" placeholder="Navidad"></label>
        <label>Tipo<select name="tipo"><?= opciones(TIPOS_PERIODO, $p['tipo'] ?? 'vacaciones') ?></select></label>
      </div>
      <div class="dos">
        <label>Desde<input type="date" name="desde" required value="<?= h($p['desde'] ?? '') ?>"></label>
        <label>Hasta<input type="date" name="hasta" required value="<?= h($p['hasta'] ?? '') ?>"></label>
      </div>
      <p class="mini-txt">Objetivos de la semana durante este periodo (vacío = los de siempre):</p>
      <?php foreach (['oposicion', 'deporte', 'youtube'] as $a): ?>
        <div class="tres fila-obj"><span><?= chip_act($a) ?></span>
          <label>Mínimo<input name="o_<?= $a ?>_min" inputmode="decimal" value="<?= isset($o[$a]) ? h(str_replace('.', ',', (string)$o[$a][0])) : '' ?>"></label>
          <label>Ideal<input name="o_<?= $a ?>_ideal" inputmode="decimal" value="<?= isset($o[$a]) ? h(str_replace('.', ',', (string)$o[$a][1])) : '' ?>"></label>
        </div>
      <?php endforeach; ?>
      <div class="fila-btn">
        <button class="btn prim"><?= empty($p['id']) ? 'Añadir periodo' : 'Guardar' ?></button>
        <?php if (!empty($p['id'])): ?><button class="btn" name="borrar" value="1" data-confirm="¿Borrar este periodo?">Borrar</button><?php endif; ?>
      </div>
    </form>
    <?php
}

function vista_ajustes(): void
{
    layout_inicio('Ajustes', 'ajustes');
    $h = horario();
    $copias = filas('SELECT * FROM copias ORDER BY id DESC LIMIT 15');
    $imps = filas('SELECT * FROM importaciones ORDER BY id DESC LIMIT 10');
    $tok = ajuste('estado_token', '');
    $hist = filas('SELECT * FROM historial ORDER BY id DESC LIMIT 25');
    $periodos = filas('SELECT * FROM periodos ORDER BY desde');
    $fest = filas('SELECT * FROM festivos WHERE fecha >= ? ORDER BY fecha', [sumar_dias(hoy(), -30)]);
    $u = ajuste_json('ubicacion', ['nombre' => 'Cáceres', 'lat' => 39.4753, 'lon' => -6.3724]);
    $dias = ['1' => 'Lunes', '2' => 'Martes', '3' => 'Miércoles', '4' => 'Jueves', '5' => 'Viernes'];
    ?>
    <h1>Ajustes</h1>
    <div class="dos-col">
      <div>
        <section class="card" id="horario">
          <h2>Tu horario</h2>
          <?= form_accion_inicio('horario_guardar', 0, 'mini') ?>
            <table class="tabla"><thead><tr><th>Día laborable</th><th>Me levanto</th><th>Disponible desde</th></tr></thead><tbody>
            <?php foreach ($dias as $k => $v): ?>
              <tr><td><?= h($v) ?></td>
                <td><input type="time" name="levantarse[<?= $k ?>]" value="<?= h($h['levantarse'][$k] ?? '08:00') ?>"></td>
                <td><input type="time" name="disponible_desde[<?= $k ?>]" value="<?= h($h['disponible_desde'][$k] ?? '17:00') ?>"></td></tr>
            <?php endforeach; ?>
            <tr><td>Días libres</td><td><input type="time" name="levantarse_libre" value="<?= h($h['levantarse_libre']) ?>"></td><td><input type="time" name="empezar_libre" value="<?= h($h['empezar_libre']) ?>"></td></tr>
            </tbody></table>
            <div class="dos">
              <label>Comida en días libres<span class="dos"><input type="time" name="comida_a" value="<?= h($h['comida_libre'][0]) ?>"><input type="time" name="comida_b" value="<?= h($h['comida_libre'][1]) ?>"></span></label>
              <label>Cena (todos los días)<span class="dos"><input type="time" name="cena_a" value="<?= h($h['cena'][0]) ?>"><input type="time" name="cena_b" value="<?= h($h['cena'][1]) ?>"></span></label>
            </div>
            <div class="tres">
              <label>Horas de sueño<input name="sueno_h" inputmode="decimal" value="<?= h(str_replace('.', ',', (string)round($h['sueno_min'] / 60, 2))) ?>"></label>
              <label>A la cama como muy tarde<input type="time" name="acostarse_max" value="<?= h($h['acostarse_max']) ?>"></label>
              <label>Desconexión antes de dormir (min)<input type="number" name="desconexion" min="0" max="120" step="5" value="<?= (int)$h['desconexion'] ?>"></label>
            </div>
            <div class="dos">
              <label>Margen entre bloques (min)<input type="number" name="margen" min="0" max="60" step="5" value="<?= (int)$h['margen'] ?>"></label>
              <label>Tiempo libre protegido cada fin de semana (horas)<input name="libre_finde_h" inputmode="decimal" value="<?= h(str_replace('.', ',', (string)round($h['libre_finde_min'] / 60, 1))) ?>"></label>
            </div>
            <label class="chk"><input type="checkbox" name="plan_auto" value="1" <?= ajuste('plan_auto', '1') === '1' ? 'checked' : '' ?>> Replanificar sola una vez al día (la primera vez que entras)</label>
            <p class="mini-txt">La hora de acostarse sale sola: la de levantarse del día siguiente menos las horas de sueño (sin pasar de la hora máxima). El tiempo disponible termina con la desconexión.</p>
            <button class="btn prim">Guardar y replanificar</button>
          </form>
        </section>
        <section class="card" id="periodos">
          <h2>Vacaciones y periodos especiales</h2>
          <p class="mini-txt">En vacaciones los días son libres (horario de fin de semana) y puedes subir los objetivos. «Trabajo sin clases»: vas al centro pero no hay que preparar clases (finales de junio).</p>
          <ul class="agenda">
          <?php foreach ($periodos as $p): ?>
            <li><div class="ag-f"><b><?= h(fecha_corta($p['desde'])) ?></b><br><small>al <?= h(fecha_corta($p['hasta'])) ?></small></div>
              <div class="ag-t"><b><?= h($p['nombre']) ?></b> <span class="tag"><?= h(TIPOS_PERIODO[$p['tipo']] ?? '') ?></span>
                <?php $ob = json_decode((string)$p['objetivos'], true) ?: []; if ($ob): ?><br><small class="gris"><?php foreach ($ob as $k => $v): ?><?= h(ACTIVIDADES[$k] ?? $k) ?> <?= h(str_replace('.', ',', $v[0] . '/' . $v[1])) ?> · <?php endforeach; ?></small><?php endif; ?></div>
              <details class="pop izq"><summary class="btn-sm">✎</summary><div class="pop-body"><?php form_periodo($p); ?></div></details></li>
          <?php endforeach; ?>
          </ul>
          <details class="plegable"><summary class="btn-sm">+ Periodo</summary><?php form_periodo(); ?></details>
        </section>
        <section class="card" id="festivos">
          <h2>Festivos</h2>
          <p class="mini-txt"><?= ajuste('remoto_docente_url', '') ? 'Se suman los del panel docente.' : 'Cuando conectes el panel docente se suman también los suyos.' ?></p>
          <ul class="lista-simple peq scroll">
            <?php foreach ($fest as $x): ?><li><?= h(fecha_corta($x['fecha'])) ?> · <?= h($x['descripcion']) ?> <?= form_accion_inicio('festivo_borrar') ?><input type="hidden" name="fecha" value="<?= h($x['fecha']) ?>"><button class="btn-link gris" title="Quitar">✕</button></form></li><?php endforeach; ?>
          </ul>
          <?= form_accion_inicio('festivo_guardar', 0, 'inl-form') ?><input type="date" name="fecha" required><input name="descripcion" placeholder="Descripción" maxlength="80"><button class="btn-sm">Añadir</button></form>
        </section>
      </div>
      <div>
        <section class="card" id="conexiones">
          <h2>Conexión con tus otros paneles</h2>
          <p class="mini-txt">Mi tiempo lee de ellos (nunca escribe): del panel docente, los días con clase y los festivos; del de Sketchingterapia, qué vídeo toca grabar. La clave es la de «Sincronización con Claude» de cada panel.</p>
          <?= form_accion_inicio('conexiones_guardar', 0, 'mini') ?>
            <?php foreach (['docente' => ['Panel docente', 'https://panel.ekonomai.com'], 'sketching' => ['Panel Sketchingterapia', 'https://panel.sketchingterapia.com']] as $k => [$n, $def]): ?>
              <h3><?= h($n) ?>
                <?php if (ajuste("remoto_{$k}_ok", '')): ?><span class="tag verde">leído <?= h(ajuste("remoto_{$k}_ok")) ?></span><?php endif; ?>
                <?php if (ajuste("remoto_{$k}_error", '') > ajuste("remoto_{$k}_ok", '')): ?><span class="tag rojo">falló <?= h(ajuste("remoto_{$k}_error")) ?></span><?php endif; ?></h3>
              <div class="dos">
                <label>Dirección<input name="<?= $k ?>_url" value="<?= h(ajuste("remoto_{$k}_url", '')) ?>" placeholder="<?= h($def) ?>"></label>
                <label>Clave<input name="<?= $k ?>_token" type="password" autocomplete="off" placeholder="<?= ajuste("remoto_{$k}_token", '') ? '(guardada; déjala vacía para no cambiarla)' : 'pega aquí la clave' ?>"></label>
              </div>
            <?php endforeach; ?>
            <button class="btn prim">Guardar y probar</button>
          </form>
        </section>
        <section class="card">
          <h2>Tiempo y curso</h2>
          <?= form_accion_inicio('general_guardar', 0, 'mini') ?>
            <div class="tres">
              <label>Lugar para la previsión<input name="ub_nombre" value="<?= h($u['nombre']) ?>"></label>
              <label>Latitud<input name="ub_lat" value="<?= h((string)$u['lat']) ?>"></label>
              <label>Longitud<input name="ub_lon" value="<?= h((string)$u['lon']) ?>"></label>
            </div>
            <div class="dos">
              <label>Inicio de las clases<input type="date" name="curso_inicio" value="<?= h(ajuste('curso_inicio', '')) ?>"></label>
              <label>Fin del contrato<input type="date" name="contrato_fin" value="<?= h(ajuste('contrato_fin', '')) ?>"></label>
            </div>
            <button class="btn prim">Guardar</button>
          </form>
          <p class="mini-txt">Previsión de Open-Meteo, se actualiza cada 3 horas.</p>
        </section>
        <section class="card" id="actualizaciones">
          <h2>Actualizaciones de datos</h2>
          <p class="mini-txt">Los paquetes que te prepara Claude (.json). Primero ves la lista de cambios y luego decides.</p>
          <?= form_accion_inicio('parche_subir', 0, 'mini', true) ?>
            <input type="file" name="parche" accept=".json,application/json" required>
            <button class="btn prim">Revisar el paquete</button>
          </form>
          <?php if ($imps): ?><h3>Aplicados</h3><ul class="lista-simple"><?php foreach ($imps as $i): ?><li><b><?= h($i['titulo']) ?></b> <small class="gris"><?= h($i['creado']) ?></small></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
        <section class="card" id="sincronizacion">
          <h2>Sincronización con Claude (GitHub)</h2>
          <p class="mini-txt">GitHub recoge cada hora el estado de Mi tiempo para que Claude trabaje con datos al día.</p>
          <?php if ($tok): ?><p>Clave (secreto <code>PANEL_TOKEN</code> en GitHub):</p><pre class="copiar"><?= h($tok) ?></pre><?php endif; ?>
          <p class="mini-txt">Última lectura: <?= h(ajuste('estado_ultima_lectura', 'nunca')) ?></p>
          <?= form_accion_inicio('estado_regenerar') ?><button class="btn-sm" data-confirm="La clave actual dejará de valer. ¿Generar otra?"><?= $tok ? 'Generar otra clave' : 'Generar clave' ?></button></form>
        </section>
        <section class="card">
          <h2>Copias automáticas</h2>
          <p class="mini-txt">Se hace una antes de cada paquete, de cada restauración y de cada cambio de versión. Se guardan las 40 últimas.</p>
          <div class="fila-btn">
            <?= form_accion_inicio('copia_crear') ?><button class="btn">Hacer copia ahora</button></form>
            <?= form_accion_inicio('exportar') ?><button class="btn">Descargar copia (.json)</button></form>
          </div>
          <ul class="lista-simple"><?php foreach ($copias as $c): ?>
            <li><?= h($c['creado']) ?> · <small><?= h($c['motivo']) ?></small>
              <?= form_accion_inicio('copia_restaurar', (int)$c['id']) ?><button class="btn-sm" data-confirm="¿Volver al estado de esta copia? Antes se hará otra copia del estado actual.">Restaurar</button></form></li>
          <?php endforeach; ?></ul>
        </section>
        <section class="card">
          <h2>Contraseña</h2>
          <?= form_accion_inicio('password', 0, 'mini') ?>
            <label>Actual<input type="password" name="actual" required autocomplete="current-password"></label>
            <label>Nueva (mínimo 10 caracteres)<input type="password" name="nueva" required minlength="10" autocomplete="new-password"></label>
            <label>Repite la nueva<input type="password" name="nueva2" required minlength="10" autocomplete="new-password"></label>
            <button class="btn">Cambiar</button>
          </form>
        </section>
        <section class="card">
          <h2>Actividad reciente</h2>
          <ul class="lista-simple peq"><?php foreach ($hist as $x): ?><li><small class="gris"><?= h($x['creado']) ?></small> <?= h($x['descripcion']) ?></li><?php endforeach; ?></ul>
        </section>
      </div>
    </div>
    <?php
    layout_fin();
}

/* ---------------- Paquetes de actualización ---------------- */

function ruta_parche(string $token): ?string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $d = config()['storage'] . '/parches';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    foreach (glob($d . '/*.json') ?: [] as $f) {
        if (filemtime($f) < time() - 86400) {
            @unlink($f);
        }
    }
    return "$d/$token.json";
}

function vista_parche(string $token): void
{
    $ruta = ruta_parche($token);
    if (!$ruta || !is_file($ruta)) {
        flash('No encuentro ese paquete. Vuelve a subirlo.', 'error');
        redirigir(url('ajustes') . '#actualizaciones');
    }
    layout_inicio('Revisar actualización', 'ajustes');
    $datos = json_decode((string)file_get_contents($ruta), true);
    try {
        $r = aplicar_parche($datos, true);
        $error = null;
    } catch (Throwable $e) {
        $r = null;
        $error = $e->getMessage();
    }
    ?>
    <h1>Revisar actualización</h1>
    <section class="card">
      <h2><?= h($datos['titulo'] ?? 'Actualización') ?></h2>
      <?php if (!empty($datos['descripcion'])): ?><p><?= nl2br(h($datos['descripcion'])) ?></p><?php endif; ?>
      <?php if ($error): ?>
        <div class="flash error">No se puede aplicar: <?= h($error) ?></div>
      <?php else: ?>
        <?php foreach ($r['avisos'] as $a): ?><div class="banner"><?= h($a) ?></div><?php endforeach; ?>
        <p><b><?= count($r['cambios']) ?> cambios:</b></p>
        <ul class="cambios"><?php foreach ($r['cambios'] as $c): ?><li><?= h($c) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
      <div class="fila-btn">
        <?php if (!$error): ?><?= form_accion_inicio('parche_aplicar') ?><input type="hidden" name="t" value="<?= h($token) ?>"><button class="btn prim">Aplicar los cambios</button></form><?php endif; ?>
        <?= form_accion_inicio('parche_descartar') ?><input type="hidden" name="t" value="<?= h($token) ?>"><button class="btn">Descartar</button></form>
      </div>
      <p class="mini-txt">Antes de aplicar se hace una copia automática.</p>
    </section>
    <?php
    layout_fin();
}
