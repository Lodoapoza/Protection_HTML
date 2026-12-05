<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/** Détection d'anomalies de télémétrie + alertes e-mail / Telegram. */
final class Alerts
{
    public const MAX_COUNTRIES = 3;
    public const MAX_DEVICES = 5;
    public const WINDOW = 86400;

    private const GEO = "COALESCE(NULLIF(t.country, ''), CASE WHEN t.tz <> '' THEN 'TZ:' || t.tz END, '?')";

    /**
     * Synthèse 24 h par licence ayant émis des pings.
     * @return list<array<string,mixed>>
     */
    public static function summary(?string $licId = null): array
    {
        $since = time() - self::WINDOW;
        $sql = 'SELECT t.lic_id, l.client, l.product, COUNT(*) AS pings,
                       COUNT(DISTINCT ' . self::GEO . ') AS n_geo,
                       COUNT(DISTINCT NULLIF(t.fp, \'\')) AS n_dev,
                       MAX(t.ts) AS last_ts,
                       GROUP_CONCAT(DISTINCT ' . self::GEO . ') AS geos
                FROM telemetry t JOIN licenses l ON l.lic_id = t.lic_id
                WHERE t.ts >= ?' . ($licId !== null ? ' AND t.lic_id = ?' : '') . '
                GROUP BY t.lic_id ORDER BY last_ts DESC';
        $rows = Db::all($sql, $licId !== null ? [$since, $licId] : [$since]);
        foreach ($rows as &$r) {
            $r['flagged'] = (int) $r['n_geo'] > self::MAX_COUNTRIES || (int) $r['n_dev'] > self::MAX_DEVICES;
        }
        return $rows;
    }

    /** Évalue une licence après un ping ; alerte au plus une fois par 24 h. */
    public static function check(string $licId): void
    {
        $rows = self::summary($licId);
        if ($rows === [] || !$rows[0]['flagged']) {
            return;
        }
        $r = $rows[0];
        $recent = Db::one('SELECT 1 FROM alerts WHERE lic_id = ? AND ts >= ?', [$licId, time() - self::WINDOW]);
        if ($recent !== null) {
            return;
        }
        self::fire($r);
    }

    /** @param array<string,mixed> $r @return list<string> canaux utilisés */
    public static function fire(array $r): array
    {
        $detail = sprintf('%d zone(s) (%s) et %d appareil(s) sur 24 h', (int) $r['n_geo'], str_replace(',', ', ', (string) $r['geos']), (int) $r['n_dev']);
        $subject = '[Protection HTML] Anomalie licence ' . $r['lic_id'];
        $body = "Licence : {$r['lic_id']}\nClient : {$r['client']}\nProduit : {$r['product']}\nConstat : {$detail}\n"
            . 'Seuils : > ' . self::MAX_COUNTRIES . ' pays ou > ' . self::MAX_DEVICES . " appareils / 24 h.\nPartage ou fuite probable de la licence.";
        $channels = self::send($subject, $body);
        Db::run('INSERT INTO alerts(lic_id, ts, detail, channels) VALUES(?,?,?,?)', [$r['lic_id'], time(), $detail, implode(',', $channels)]);
        return $channels;
    }

    /** @return list<string> */
    public static function send(string $subject, string $body): array
    {
        $used = [];
        $to = trim(Settings::get('alert_email'));
        if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
            $headers = "From: noreply@{$host}\r\nContent-Type: text/plain; charset=UTF-8\r\n";
            if (@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers)) {
                $used[] = 'email';
            }
        }
        $tok = trim(Settings::get('tg_token'));
        $chat = trim(Settings::get('tg_chat'));
        if ($tok !== '' && $chat !== '' && preg_match('/^[0-9]{5,}:[A-Za-z0-9_-]{20,}$/', $tok)) {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/x-www-form-urlencoded',
                'content' => http_build_query(['chat_id' => $chat, 'text' => $subject . "\n\n" . $body]),
                'timeout' => 5,
                'ignore_errors' => true,
            ]]);
            $res = @file_get_contents('https://api.telegram.org/bot' . $tok . '/sendMessage', false, $ctx);
            if ($res !== false && str_contains($res, '"ok":true')) {
                $used[] = 'telegram';
            }
        }
        return $used;
    }
}
