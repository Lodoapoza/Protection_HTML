<?php
declare(strict_types=1);

/**
 * Protection HTML avec Licence — bootstrap commun.
 * Aucune dépendance Composer : autoload maison + helpers globaux.
 */

if (!defined('PW_APP')) {
    define('PW_APP', true);
}
define('APP_ROOT', dirname(__DIR__));
const PW_VERSION = '1.0.0';
const PW_AUTHOR = 'Louis SAMAKE';
const PW_COMPANY = 'Glocal INNOV';
const PW_CONTACT = 'contact@glocal-innov.com';

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('PHP 8.1 minimum requis.');
}

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'PW\\', 3) === 0) {
        $file = APP_ROOT . '/src/' . str_replace('\\', '/', substr($class, 3)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

/** Lit une valeur de config.local.php (facultatif) ou de l'environnement. */
function cfg(string $key, mixed $default = null): mixed
{
    static $c = null;
    if ($c === null) {
        $f = APP_ROOT . '/config.local.php';
        $c = is_file($f) ? (array) (require $f) : [];
    }
    $env = getenv('PW_' . $key);
    if ($env !== false && $env !== '') {
        return $env;
    }
    return $c[$key] ?? $default;
}

date_default_timezone_set((string) cfg('TIMEZONE', 'Africa/Bamako'));

/** Dossier de données (SQLite + clés). Idéalement HORS de public_html. */
function data_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $d = (string) (cfg('DATA_DIR') ?: APP_ROOT . '/data');
    if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
        throw new RuntimeException('Impossible de créer le dossier de données : ' . $d);
    }
    if (!is_writable($d)) {
        throw new RuntimeException('Dossier de données non inscriptible : ' . $d);
    }
    // Garde-fou : refuse l'accès web si le dossier est dans l'application.
    $ht = $d . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    return $dir = rtrim($d, '/\\');
}

function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_ts(?int $ts, string $format = 'd/m/Y H:i'): string
{
    return $ts ? date($format, $ts) : '—';
}

/** Découpe un timestamp en valeur pour <input type="datetime-local">. */
function ts_to_input(int $ts): string
{
    return date('Y-m-d\TH:i', $ts);
}

/** Interprète une valeur datetime-local dans le fuseau de l'application. */
function input_to_ts(string $v): ?int
{
    $v = trim($v);
    if ($v === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($v, new DateTimeZone(date_default_timezone_get()));
    } catch (Throwable) {
        return null;
    }
    return $dt->getTimestamp();
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on')
        || (strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https')
        || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"https"')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** URL absolue du dossier de l'application (se termine par /). */
function app_base_url(): string
{
    $over = trim((string) PW\Settings::get('public_base_url', ''));
    if ($over !== '') {
        return rtrim($over, '/') . '/';
    }
    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return (is_https() ? 'https' : 'http') . '://' . $host . $dir . '/';
}

function slug(string $s, int $max = 40): string
{
    $s = strtr($s, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        'À' => 'A', 'Â' => 'A', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Î' => 'I', 'Ô' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ç' => 'C']);
    $s = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $s), '_');
    return substr($s !== '' ? $s : 'fichier', 0, $max);
}

function b64u_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64u_decode(string $s): string|false
{
    return base64_decode(strtr($s, '-_', '+/'), true);
}

const TABS = [
    'generate' => ['Générer', 'Générer un fichier HTML protégé'],
    'renew' => ['Renouveler', 'Renouveler une licence'],
    'registry' => ['Registre', 'Registre & investigation de fuites'],
    'telemetry' => ['Télémétrie', 'Télémétrie & alertes d’anomalies'],
];
