<?php
/**
 * Prueba un paquete de actualización contra un entorno de pruebas.
 *   php tools/probar_parche.php <carpeta_entorno> <parche.json> [--aplicar]
 */
declare(strict_types=1);
[$_, $dir, $f] = $argv + [null, null, null];
if (!$dir || !$f) {
    fwrite(STDERR, "Uso: php tools/probar_parche.php <carpeta_entorno> <parche.json> [--aplicar]\n");
    exit(1);
}
putenv('PANEL_CONFIG=' . realpath($dir) . '/config.php');
$app = dirname(__DIR__) . '/app';
require "$app/nucleo/app.php";
foreach (['schema', 'logic', 'planificador', 'migraciones', 'parches'] as $m) {
    require LIB_DIR . "/$m.php";
}
$aplicar = in_array('--aplicar', $argv, true);
try {
    $r = aplicar_parche(json_decode(file_get_contents($f), true), !$aplicar);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
echo ($aplicar ? 'APLICADO' : 'SIMULACIÓN') . ': ' . $r['titulo'] . "\n";
foreach ($r['avisos'] as $a) {
    echo "! $a\n";
}
foreach ($r['cambios'] as $c) {
    echo "- $c\n";
}
