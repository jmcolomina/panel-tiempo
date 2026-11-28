<?php
/**
 * Versiones del esquema de la base de datos y copias de seguridad.
 * Cada versión nueva de la app que cambie tablas añade aquí un paso. Se aplican solas al arrancar.
 */
declare(strict_types=1);

const ESQUEMA_VERSION = 1;

function migrar(): void
{
    $v = (int)(ajuste('schema_version', '1'));
    if ($v >= ESQUEMA_VERSION) {
        return;
    }
    $previa = copia_archivo();
    // if ($v < 2) { ... }  ← siguiente migración (idempotente)
    set_ajuste('schema_version', (string)ESQUEMA_VERSION);
    registrar_copia($previa, 'Antes de actualizar la base de datos a la versión ' . ESQUEMA_VERSION . " (desde la $v)");
}

function dir_copias(): string
{
    $d = config()['storage'] . '/copias';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

/** Copia completa y coherente de la base de datos en un archivo. Devuelve el nombre del archivo. */
function copia_archivo(): string
{
    $archivo = 'tiempo-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
    $ruta = dir_copias() . '/' . $archivo;
    db()->exec('VACUUM INTO ' . db()->quote($ruta));
    @chmod($ruta, 0600);
    return $archivo;
}

function registrar_copia(string $archivo, string $motivo): int
{
    q('INSERT INTO copias (creado, motivo, archivo) VALUES (?,?,?)', [date('Y-m-d H:i'), $motivo, $archivo]);
    $id = (int)db()->lastInsertId();
    // Conserva las 40 copias más recientes
    foreach (filas('SELECT id, archivo FROM copias ORDER BY id DESC LIMIT -1 OFFSET 40') as $old) {
        @unlink(dir_copias() . '/' . basename($old['archivo']));
        q('DELETE FROM copias WHERE id = ?', [$old['id']]);
    }
    return $id;
}

/** Hace una copia y la registra. Devuelve su id. */
function copia_db(string $motivo): int
{
    return registrar_copia(copia_archivo(), $motivo);
}

/** Restaura los datos desde una copia (todas las tablas de datos; no toca ajustes ni el registro de copias). */
function restaurar_copia(int $id): bool
{
    $c = fila('SELECT * FROM copias WHERE id = ?', [$id]);
    if (!$c) {
        return false;
    }
    $ruta = dir_copias() . '/' . basename($c['archivo']);
    if (!is_file($ruta)) {
        return false;
    }
    copia_db('Antes de restaurar la copia del ' . $c['creado']);
    $pdo = db();
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $pdo->exec('ATTACH DATABASE ' . $pdo->quote($ruta) . ' AS cp');
    try {
        $pdo->beginTransaction();
        foreach (TABLAS_DATOS as $t) {
            $cols_main = array_column(filas("PRAGMA main.table_info($t)"), 'name');
            $cols_cp = array_column(filas("PRAGMA cp.table_info($t)"), 'name');
            $cols = array_values(array_intersect($cols_main, $cols_cp));
            if (!$cols) {
                continue;
            }
            $lista = implode(',', $cols);
            $pdo->exec("DELETE FROM main.$t");
            $pdo->exec("INSERT INTO main.$t ($lista) SELECT $lista FROM cp.$t");
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $pdo->exec('DETACH DATABASE cp');
        $pdo->exec('PRAGMA foreign_keys = ON');
        throw $e;
    }
    $pdo->exec('DETACH DATABASE cp');
    $pdo->exec('PRAGMA foreign_keys = ON');
    return true;
}
