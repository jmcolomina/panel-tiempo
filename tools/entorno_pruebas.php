<?php
/**
 * Crea un entorno de pruebas local con los datos de Mi tiempo.
 *   php tools/entorno_pruebas.php <copia.json | --seed> <carpeta>
 * <copia.json>: estado/panel.json o la copia de Ajustes → «Descargar copia». Con --seed, los datos de arranque.
 * Después:  PANEL_CONFIG=<carpeta>/config.php php -S 127.0.0.1:8090 -t app
 * Contraseña del entorno de pruebas: prueba12345. Con PANEL_SIN_RED=1 no se conecta a nada (tiempo ni otros paneles).
 */
declare(strict_types=1);
if ($argc < 3) {
    fwrite(STDERR, "Uso: php tools/entorno_pruebas.php <copia.json|--seed> <carpeta>\n");
    exit(1);
}
[$_, $origen, $dir] = $argv;
@mkdir($dir, 0700, true);
$dir = realpath($dir);
$cfg = ['db_path' => "$dir/panel.sqlite", 'storage' => $dir, 'url_base' => 'http://127.0.0.1:8090'];
file_put_contents("$dir/config.php", "<?php\nreturn " . var_export($cfg, true) . ";\n");
putenv("PANEL_CONFIG=$dir/config.php");
$app = dirname(__DIR__) . '/app';
require "$app/nucleo/app.php";
require LIB_DIR . '/schema.php';
require LIB_DIR . '/migraciones.php';
@unlink($cfg['db_path']);
$pdo = db();
crear_esquema($pdo);
$ultima = '';
if ($origen === '--seed') {
    cargar_seed($pdo, json_decode(file_get_contents("$app/seed/seed.json"), true));
    set_ajuste('instalado', date('Y-m-d H:i'));
} else {
    $c = json_decode(file_get_contents($origen), true);
    if (($c['formato'] ?? '') !== 'tiempo-copia') {
        fwrite(STDERR, "No parece una copia de Mi tiempo.\n");
        exit(1);
    }
    $pdo->beginTransaction();
    foreach (TABLAS_DATOS as $t) {
        $cols = array_column(filas("PRAGMA table_info($t)"), 'name');
        foreach ($c[$t] ?? [] as $r) {
            $r = array_intersect_key($r, array_flip($cols));
            q("INSERT INTO $t (" . implode(',', array_keys($r)) . ') VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')', array_values($r));
        }
    }
    $pdo->commit();
    foreach ($c['ajustes'] ?? [] as $k => $v) {
        set_ajuste($k, is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v);
    }
    $ultima = (string)($c['ultima_modificacion'] ?? '');
}
set_ajuste('password_hash', password_hash('prueba12345', PASSWORD_DEFAULT));
set_ajuste('estado_token', 'pruebas');
set_ajuste('schema_version', (string)ESQUEMA_VERSION);
set_ajuste('ultima_modificacion', $ultima ?: date('Y-m-d H:i:s'));
set_ajuste('mant_fecha', date('Y-m-d')); // no replanificar al entrar: así se ve el estado tal cual
echo "Entorno listo en $dir (contraseña prueba12345). Base de los paquetes («basado_en»): " . ajuste('ultima_modificacion') . "\n";
