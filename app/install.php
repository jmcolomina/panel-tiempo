<?php
/**
 * Instalador de Mi tiempo. Se ejecuta una sola vez:
 * crea la base de datos, carga los datos de arranque y guarda la configuración.
 */
declare(strict_types=1);

require __DIR__ . '/nucleo/app.php';
require LIB_DIR . '/schema.php';
require LIB_DIR . '/migraciones.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

if (instalado()) {
    http_response_code(403);
    exit('El panel ya está instalado. Borra install.php del servidor si sigue ahí.');
}

$host = $_SERVER['HTTP_HOST'] ?? '';
$https = es_https();
$url_base = ($https ? 'https://' : 'http://') . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');

// Carpeta de datos: fuera de public_html si es posible
$storage = APP_DIR . '/data';
if (preg_match('#^(.*)/public_html(/|$)#', APP_DIR, $mm)) {
    $fuera = $mm[1] . '/panel_tiempo_datos';
    if ((is_dir($fuera) || @mkdir($fuera, 0700, true)) && is_writable($fuera)) {
        $storage = $fuera;
    }
}

$checks = [
    'PHP 8.1 o superior (tienes ' . PHP_VERSION . ')' => version_compare(PHP_VERSION, '8.1.0', '>='),
    'Extensión pdo_sqlite' => extension_loaded('pdo_sqlite'),
    'Extensión mbstring' => extension_loaded('mbstring'),
    'Carpeta de datos escribible (' . $storage . ')' => (is_dir($storage) || @mkdir($storage, 0700, true)) && is_writable($storage),
    'Carpeta nucleo/ escribible (para guardar la configuración)' => is_writable(LIB_DIR),
    'Datos de arranque (seed/seed.json)' => is_file(APP_DIR . '/seed/seed.json'),
];
$todo_ok = !in_array(false, $checks, true);
$errores = [];
$hecho = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $todo_ok) {
    $pass = (string)($_POST['pass'] ?? '');
    if (mb_strlen($pass) < 10) {
        $errores[] = 'La contraseña debe tener al menos 10 caracteres.';
    }
    if ($pass !== (string)($_POST['pass2'] ?? '')) {
        $errores[] = 'Las dos contraseñas no coinciden.';
    }
    if (!$errores) {
        $db_path = $storage . '/panel.sqlite';
        if (is_file($db_path)) {
            rename($db_path, $db_path . '.' . date('Ymd-His') . '.bak');
        }
        $pdo = abrir_db($db_path);
        crear_esquema($pdo);
        cargar_seed($pdo, json_decode(file_get_contents(APP_DIR . '/seed/seed.json'), true));
        $set = $pdo->prepare('INSERT OR REPLACE INTO ajustes (clave, valor) VALUES (?, ?)');
        $set->execute(['password_hash', password_hash($pass, PASSWORD_DEFAULT)]);
        $set->execute(['estado_token', bin2hex(random_bytes(32))]);
        $set->execute(['instalado', date('Y-m-d H:i')]);
        $set->execute(['schema_version', (string)ESQUEMA_VERSION]);
        $set->execute(['ultima_modificacion', date('Y-m-d H:i:s')]);
        $set->execute(['replan', '1']);
        @chmod($db_path, 0600);
        $cfg = ['db_path' => $db_path, 'storage' => $storage, 'url_base' => $url_base];
        $php = "<?php\n// Configuración de Mi tiempo. Generado por install.php el " . date('Y-m-d H:i') . ".\nreturn " . var_export($cfg, true) . ";\n";
        file_put_contents(LIB_DIR . '/config.php', $php, LOCK_EX);
        @chmod(LIB_DIR . '/config.php', 0600);
        $hecho = true;
        $borrado = @unlink(__FILE__);
    }
}
?><!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Instalación · Mi tiempo</title>
<link rel="stylesheet" href="assets/app.css"></head>
<body class="login">
<div class="card login-box ancho-inst">
<img class="login-logo" src="assets/icon-192.png" alt="" width="72" height="72">
<h1>Instalación de Mi tiempo</h1>
<?php if ($hecho): ?>
  <div class="flash ok">¡Instalado! Se han cargado tu horario, tus objetivos, las materias, los festivos y vacaciones del curso y el temario.</div>
  <p><?= !empty($borrado) ? 'El instalador se ha borrado solo.' : '<b>Borra el archivo install.php del servidor</b> (Administrador de archivos).' ?></p>
  <p>Datos guardados en: <code><?= h($storage) ?></code></p>
  <p><a class="btn prim" href="index.php">Entrar →</a></p>
<?php else: ?>
  <h2>Comprobaciones</h2>
  <ul class="checks">
  <?php foreach ($checks as $k => $ok): ?><li class="<?= $ok ? 'ok' : 'mal' ?>"><?= $ok ? '✓' : '✗' ?> <?= h($k) ?></li><?php endforeach; ?>
  <?php if (!$https): ?><li class="mal">✗ No estás entrando por https://. Activa el SSL del subdominio antes de instalar.</li><?php endif; ?>
  </ul>
  <?php if (!$todo_ok): ?>
    <div class="flash error">Hay que resolver lo marcado con ✗. Si falta pdo_sqlite: hPanel → Avanzado → Configuración de PHP → Extensiones PHP → marca «pdo_sqlite» y «sqlite3».</div>
  <?php else: ?>
    <?php foreach ($errores as $e): ?><div class="flash error"><?= h($e) ?></div><?php endforeach; ?>
    <form method="post" class="mini">
      <label>Contraseña (mínimo 10 caracteres)<input type="password" name="pass" required minlength="10" autocomplete="new-password"></label>
      <label>Repite la contraseña<input type="password" name="pass2" required minlength="10" autocomplete="new-password"></label>
      <button class="btn prim">Instalar</button>
    </form>
  <?php endif; ?>
<?php endif; ?>
</div>
</body></html>
