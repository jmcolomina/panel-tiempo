<?php
/**
 * Estado de Mi tiempo para la sincronización con GitHub (y así con Claude).
 * Acceso solo con la clave de Ajustes en la cabecera X-Panel-Token.
 *   estado.php?formato=json  → datos completos
 *   estado.php?formato=md    → resumen legible
 */
declare(strict_types=1);

require __DIR__ . '/nucleo/app.php';
if (!instalado()) {
    http_response_code(404);
    exit;
}
asegurar_servidor();
require LIB_DIR . '/schema.php';
require LIB_DIR . '/logic.php';
require LIB_DIR . '/planificador.php';
require LIB_DIR . '/migraciones.php';
require LIB_DIR . '/estado.php';
migrar();
mantenimiento(); // replanifica una vez al día aunque no se abra la app

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$clave = (string)ajuste('estado_token', '');
$dada = (string)($_SERVER['HTTP_X_PANEL_TOKEN'] ?? '');
if ($clave === '' || $dada === '' || !hash_equals($clave, $dada)) {
    usleep(300000);
    http_response_code(403);
    exit('Acceso denegado');
}

set_ajuste('estado_ultima_lectura', date('Y-m-d H:i'));
if (($_GET['formato'] ?? 'json') === 'md') {
    header('Content-Type: text/markdown; charset=utf-8');
    echo resumen_md();
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(exportar_datos(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
