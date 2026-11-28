<?php
/**
 * Ejecuta el planificador en un entorno de pruebas y muestra el resultado.
 *   php tools/planificar.php <carpeta_entorno> [AAAA-MM-DD HH:MM simulada no admitida: usa la fecha real]
 */
declare(strict_types=1);
[$_, $dir] = $argv + [null, null];
if (!$dir) {
    fwrite(STDERR, "Uso: php tools/planificar.php <carpeta_entorno>\n");
    exit(1);
}
putenv('PANEL_CONFIG=' . realpath($dir) . '/config.php');
putenv('PANEL_SIN_RED=1');
$app = dirname(__DIR__) . '/app';
require "$app/nucleo/app.php";
foreach (['schema', 'logic', 'planificador', 'migraciones', 'parches', 'estado'] as $m) {
    require LIB_DIR . "/$m.php";
}
$r = planificar();
echo "Colocados: {$r['colocados']} · quitados: {$r['quitados']}\n";
foreach ($r['avisos'] as $a) {
    echo "! $a\n";
}
echo "\n" . resumen_md();
