<?php
/**
 * Mi tiempo · núcleo: configuración, base de datos, sesión, seguridad y utilidades.
 * Planificador personal de José María Colomina Plasencia (clases, oposición, YouTube, deporte y ocio).
 * Basado en el núcleo del panel docente y del panel de Sketchingterapia.
 */
declare(strict_types=1);

const APP_NOMBRE = 'Mi tiempo';
const APP_VERSION = '1.0.0';

date_default_timezone_set('Europe/Madrid');
mb_internal_encoding('UTF-8');

define('APP_DIR', dirname(__DIR__));
define('LIB_DIR', __DIR__);

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $f = ruta_config();
        if (!is_file($f)) {
            return [];
        }
        $cfg = require $f;
    }
    return $cfg;
}

function instalado(): bool
{
    return is_file(ruta_config());
}

/**
 * Ruta del archivo de configuración. PANEL_CONFIG permite usar otra (pruebas locales con tools/).
 */
function ruta_config(): string
{
    $env = getenv('PANEL_CONFIG');
    if ($env) {
        return $env;
    }
    return LIB_DIR . '/config.php';
}

const HTACCESS_PRIVADO = "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n";
const HTACCESS_RAIZ = <<<'HT'
# Mi tiempo · reglas de seguridad para Apache (Hostinger) · generado por el panel
Options -Indexes
DirectoryIndex index.php

<IfModule mod_rewrite.c>
  RewriteEngine On
  # Siempre por HTTPS
  RewriteCond %{HTTPS} !=on
  RewriteCond %{HTTP:X-Forwarded-Proto} !=https
  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
  # Carpetas internas: prohibidas desde la web
  RewriteRule ^(lib|nucleo|seed|data)(/|$) - [F,L]
  # Archivos ocultos, bases de datos y estado del despliegue
  RewriteRule (^|/)\. - [F,L]
  RewriteRule \.(sqlite|sqlite-wal|sqlite-shm|bak|md)$ - [F,L]
</IfModule>

<IfModule mod_headers.c>
  Header always set X-Robots-Tag "noindex, nofollow"
</IfModule>

<IfModule mod_mime.c>
  AddType application/manifest+json .webmanifest
</IfModule>

HT;

/**
 * El FTP de Hostinger no deja subir archivos que empiezan por punto, así que el propio panel
 * se asegura de que existan sus .htaccess de protección.
 */
function asegurar_servidor(): void
{
    if (getenv('PANEL_CONFIG')) {
        return;
    }
    foreach (['nucleo', 'seed', 'data'] as $d) {
        $f = APP_DIR . "/$d/.htaccess";
        if (is_dir(APP_DIR . "/$d") && !is_file($f)) {
            @file_put_contents($f, HTACCESS_PRIVADO);
        }
    }
    $raiz = APP_DIR . '/.htaccess';
    if (!is_file($raiz) || !str_contains((string)file_get_contents($raiz), 'nucleo')) {
        @file_put_contents($raiz, HTACCESS_RAIZ);
    }
}

function borrar_carpeta(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = abrir_db(config()['db_path']);
    }
    return $pdo;
}

function abrir_db(string $ruta): PDO
{
    $pdo = new PDO('sqlite:' . $ruta, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st;
}

function filas(string $sql, array $p = []): array
{
    return q($sql, $p)->fetchAll();
}

function fila(string $sql, array $p = []): ?array
{
    $r = q($sql, $p)->fetch();
    return $r === false ? null : $r;
}

function valor(string $sql, array $p = [])
{
    $r = q($sql, $p)->fetchColumn();
    return $r === false ? null : $r;
}

function ajuste(string $clave, ?string $def = null): ?string
{
    $v = valor('SELECT valor FROM ajustes WHERE clave = ?', [$clave]);
    return $v === null ? $def : (string)$v;
}

function set_ajuste(string $clave, string $valor): void
{
    q('INSERT INTO ajustes (clave, valor) VALUES (?, ?) ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor', [$clave, $valor]);
}

/* ---------------- Sesión y seguridad ---------------- */

function iniciar_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $dir = config()['storage'] . '/sesiones';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    ini_set('session.use_strict_mode', '1');
    session_name('tiempo_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => es_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function es_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

function cabeceras_seguridad(): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; font-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if (es_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_campo(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function csrf_comprobar(): void
{
    $t = $_POST['_csrf'] ?? '';
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        http_response_code(400);
        exit('Petición no válida (token CSRF). Vuelve atrás y recarga la página.');
    }
}

function ip_cliente(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 64);
}

function login_bloqueado(): bool
{
    $desde = time() - 15 * 60;
    q('DELETE FROM login_intentos WHERE momento < ?', [time() - 24 * 3600]);
    $n = (int)valor('SELECT COUNT(*) FROM login_intentos WHERE ip = ? AND momento >= ?', [ip_cliente(), $desde]);
    return $n >= 5;
}

function intentar_login(string $pass, bool $recordar): bool
{
    if (login_bloqueado()) {
        return false;
    }
    $hash = ajuste('password_hash', '');
    if ($hash !== '' && password_verify($pass, $hash)) {
        q('DELETE FROM login_intentos WHERE ip = ?', [ip_cliente()]);
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            set_ajuste('password_hash', password_hash($pass, PASSWORD_DEFAULT));
        }
        session_regenerate_id(true);
        $_SESSION['ok'] = true;
        $_SESSION['desde'] = time();
        if ($recordar) {
            // Alarga la cookie de sesión a 30 días
            setcookie(session_name(), session_id(), [
                'expires' => time() + 60 * 60 * 24 * 30,
                'path' => '/',
                'secure' => es_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        return true;
    }
    q('INSERT INTO login_intentos (ip, momento) VALUES (?, ?)', [ip_cliente(), time()]);
    usleep(400000);
    return false;
}

function autenticado(): bool
{
    return !empty($_SESSION['ok']);
}

function cerrar_sesion(): void
{
    $_SESSION = [];
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => '/']);
    session_destroy();
}

/* ---------------- Utilidades ---------------- */

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $p, array $params = []): string
{
    $params = array_merge(['p' => $p], $params);
    return 'index.php?' . http_build_query($params);
}

function redirigir(string $u): never
{
    header('Location: ' . $u);
    exit;
}

function flash(string $msg, string $tipo = 'ok'): void
{
    $_SESSION['flash'][] = [$tipo, $msg];
}

function tomar_flash(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function hoy(): string
{
    return date('Y-m-d');
}

function url_segura(?string $u): string
{
    $u = trim((string)$u);
    if ($u === '') {
        return '';
    }
    return preg_match('~^https?://~i', $u) ? $u : '';
}

const DIAS = ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
const DIAS_C = ['', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
const MESES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const MESES_C = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

function fecha_larga(string $f): string
{
    $t = strtotime($f);
    return DIAS[(int)date('N', $t)] . ' ' . (int)date('j', $t) . ' de ' . MESES[(int)date('n', $t)];
}

function fecha_corta(string $f): string
{
    $t = strtotime($f);
    return DIAS_C[(int)date('N', $t)] . ' ' . (int)date('j', $t) . ' ' . MESES_C[(int)date('n', $t)];
}

function hora_de(?string $dt): string
{
    if (!$dt || strlen($dt) < 16) {
        return '';
    }
    return substr($dt, 11, 5);
}

function dias_entre(string $a, string $b): int
{
    return (int)round((strtotime(substr($b, 0, 10)) - strtotime(substr($a, 0, 10))) / 86400);
}

function sumar_dias(string $f, int $n): string
{
    return date('Y-m-d', strtotime(substr($f, 0, 10) . " $n days"));
}

function lunes_de(string $f): string
{
    $n = (int)date('N', strtotime($f));
    return sumar_dias($f, 1 - $n);
}

function relativo(string $f): string
{
    $d = dias_entre(hoy(), $f);
    return match (true) {
        $d === 0 => 'hoy',
        $d === 1 => 'mañana',
        $d === -1 => 'ayer',
        $d > 1 => "en $d días",
        default => 'hace ' . (-$d) . ' días',
    };
}


function ahora(): string
{
    return date('Y-m-d H:i');
}

function es_fecha(?string $v): bool
{
    return is_string($v) && (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
}

/** Primer día del mes de una fecha. */
function mes_de(string $f): string
{
    return substr($f, 0, 7) . '-01';
}

/* ---------------- Horas ---------------- */

/** "HH:MM" → minutos desde las 00:00 (admite 24:00 y más). */
function amin(string $h): int
{
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $h, $m)) {
        return 0;
    }
    return (int)$m[1] * 60 + (int)$m[2];
}

/** minutos → "HH:MM" */
function hm(int $m): string
{
    $m = max(0, $m);
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

function es_hora(?string $v): bool
{
    return is_string($v) && (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v);
}

/** Duración legible: 90 → "1 h 30 min" */
function dur(int $min): string
{
    if ($min < 60) {
        return $min . ' min';
    }
    $h = intdiv($min, 60);
    $r = $min % 60;
    return $h . ' h' . ($r ? " $r min" : '');
}

/** Horas con un decimal: 330 → "5,5 h" */
function horas(int $min): string
{
    $v = round($min / 60, 1);
    return str_replace('.', ',', (string)($v == (int)$v ? (int)$v : $v)) . ' h';
}

/* ---------------- Catálogos ---------------- */

/** Actividades que planifica la app. unidad: horas | sesiones | videos */
const ACTIVIDADES = [
    'clases' => 'Preparar clases',
    'oposicion' => 'Oposición',
    'youtube' => 'YouTube',
    'deporte' => 'Deporte',
    'ocio' => 'Ocio',
    'obligacion' => 'Obligación',
    'personal' => 'Personal',
    'libre' => 'Tiempo libre',
];

const ICONOS = [
    'clases' => '✎', 'oposicion' => '◆', 'youtube' => '▶', 'deporte' => '●', 'ocio' => '☀', 'obligacion' => '■', 'personal' => '·', 'libre' => '○',
];

/** Partes de la oposición (Informática, secundaria) */
const PARTES_OPOSICION = [
    'practica' => 'Parte práctica',
    'temario' => 'Temario',
    'programacion' => 'Programación didáctica',
];

/** Pasos de un vídeo de YouTube */
const PASOS_VIDEO = [
    'exterior' => 'Grabar exterior',
    'interior' => 'Grabar en el estudio',
    'editar' => 'Editar',
    'publicar' => 'Publicar',
];

const ESTADOS_BLOQUE = ['pendiente' => 'Pendiente', 'hecho' => 'Hecho', 'no_hecho' => 'No hecho', 'cancelado' => 'Cancelado'];

const CATEGORIAS_FIJO = ['ocio' => 'Ocio', 'obligacion' => 'Obligación', 'personal' => 'Personal'];

const ESTADOS_TEMA = ['pendiente' => 'Pendiente', 'estudiado' => 'Estudiado', 'repasado' => 'Repasado', 'dominado' => 'Dominado'];

const TIPOS_PERIODO = ['vacaciones' => 'Vacaciones', 'sin_clases' => 'Trabajo sin clases'];
