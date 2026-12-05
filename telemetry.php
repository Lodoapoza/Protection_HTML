<?php
declare(strict_types=1);
/**
 * Réception des pings des fichiers protégés (non bloquant côté client).
 * Public par nature : protégé par jeton HMAC par licence, limitation de débit,
 * IP anonymisée, aucune donnée personnelle stockée.
 */
require __DIR__ . '/src/bootstrap.php';

use PW\{Alerts, Db, Keys, Lic};

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

function anon_ip(string $ip): string
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return '';
    }
    if (strlen($bin) === 4) {
        return implode('.', array_slice(explode('.', $ip), 0, 3)) . '.0';
    }
    return implode(':', array_slice(explode(':', (string) inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10))), 0, 3)) . '::';
}

try {
    $raw = (string) file_get_contents('php://input', false, null, 0, 4096);
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        http_response_code(400);
        exit;
    }
    $lic = Lic::normalizeId((string) ($d['l'] ?? ''));
    $tok = (string) ($d['t'] ?? '');
    if (!Lic::validId($lic) || strlen($tok) < 10) {
        http_response_code(400);
        exit;
    }
    $keys = Keys::load();
    if (!hash_equals(Lic::telToken($lic, $keys['secret']), $tok)) {
        http_response_code(403);
        exit;
    }
    $row = Db::one('SELECT lic_id, telemetry, revoked_at, reinstated_at, revoke_msg FROM licenses WHERE lic_id = ?', [$lic]);
    header('Content-Type: application/json');
    // Jeton valide mais licence absente = licence supprimée -> révoquée ; ou révoquée explicitement.
    if ($row === null || (int) $row['revoked_at'] > 0) {
        if ($row !== null) {
            Db::run('INSERT INTO telemetry(lic_id, ts, event, country, tz, ip_anon, fp, ua) VALUES(?,?,?,?,?,?,?,?)', [$lic, time(), 'blocked', '', '', anon_ip((string) ($_SERVER['REMOTE_ADDR'] ?? '')), '', 'revoked']);
        }
        echo json_encode(Lic::statusReply($lic, true, $row === null ? 1 : (int) $row['revoked_at'], $keys['sk'], $row === null ? '' : (string) $row['revoke_msg']));
        exit;
    }
    if ((int) $row['telemetry'] !== 1) {
        http_response_code(403);
        exit;
    }

    $ip = anon_ip((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $limit = (int) (Db::one('SELECT COUNT(*) AS n FROM telemetry WHERE lic_id = ? AND ip_anon = ? AND ts >= ?', [$lic, $ip, time() - 3600])['n'] ?? 0);
    if ($limit >= 60) {
        http_response_code(429);
        exit;
    }

    // Pays : en-tête CDN/serveur s'il existe (Cloudflare, GeoIP Apache/LiteSpeed), sinon fuseau déclaré.
    $country = '';
    foreach (['HTTP_CF_IPCOUNTRY', 'GEOIP_COUNTRY_CODE', 'HTTP_X_COUNTRY_CODE'] as $k) {
        if (!empty($_SERVER[$k]) && preg_match('/^[A-Za-z]{2}$/', (string) $_SERVER[$k])) {
            $country = strtoupper((string) $_SERVER[$k]);
            break;
        }
    }
    $tz = preg_match('~^[A-Za-z_]+(?:/[A-Za-z0-9_+-]+){0,2}$~', (string) ($d['z'] ?? '')) ? (string) $d['z'] : '';
    $fp = preg_match('/^[0-9a-f]{8,32}$/', (string) ($d['f'] ?? '')) ? (string) $d['f'] : '';
    $ev = in_array($d['e'] ?? '', ['open', 'blocked', 'renew'], true) ? (string) $d['e'] : 'open';
    $ua = mb_substr((string) preg_replace('/[^\x20-\x7E]+/', '', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 160);

    Db::run('INSERT INTO telemetry(lic_id, ts, event, country, tz, ip_anon, fp, ua) VALUES(?,?,?,?,?,?,?,?)', [$lic, time(), $ev, $country, $tz, $ip, $fp, $ua]);
    if (random_int(1, 100) === 1) {
        Db::run('DELETE FROM telemetry WHERE ts < ?', [time() - 180 * 86400]);
    }
    echo json_encode(Lic::statusReply($lic, false, (int) $row['reinstated_at'], $keys['sk']));
    // Répond avant le travail d'alerte (le client n'attend jamais).
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    Alerts::check($lic);
} catch (Throwable $e) {
    error_log('[telemetry] ' . $e->getMessage());
    http_response_code(500);
}
