<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/** Paramètres mémorisés en SQLite (auteur, entreprise, alertes…). */
final class Settings
{
    public static function get(string $key, string $default = ''): string
    {
        $r = Db::one('SELECT v FROM settings WHERE k = ?', [$key]);
        return $r === null ? $default : (string) $r['v'];
    }

    public static function set(string $key, string $value): void
    {
        Db::run('INSERT INTO settings(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$key, $value]);
    }

    /** @param array<string,string> $pairs */
    public static function setMany(array $pairs): void
    {
        foreach ($pairs as $k => $v) {
            self::set($k, $v);
        }
    }
}
