<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/** Accès SQLite (PDO) + migrations. */
final class Db
{
    private static ?\PDO $pdo = null;

    public static function pdo(): \PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $pdo = new \PDO('sqlite:' . data_dir() . '/app.sqlite', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL;');
        self::migrate($pdo);
        return self::$pdo = $pdo;
    }

    /** @param array<int|string,mixed> $args */
    public static function run(string $sql, array $args = []): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** @param array<int|string,mixed> $args @return array<int,array<string,mixed>> */
    public static function all(string $sql, array $args = []): array
    {
        return self::run($sql, $args)->fetchAll();
    }

    /** @param array<int|string,mixed> $args @return array<string,mixed>|null */
    public static function one(string $sql, array $args = []): ?array
    {
        $r = self::run($sql, $args)->fetch();
        return $r === false ? null : $r;
    }

    public static function lastId(): int
    {
        return (int) self::pdo()->lastInsertId();
    }

    private static function migrate(\PDO $pdo): void
    {
        $v = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v < 1) {
            $pdo->exec(<<<'SQL'
CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE licenses (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  lic_id TEXT NOT NULL UNIQUE,
  client TEXT NOT NULL,
  product TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  exp_initial INTEGER NOT NULL,
  exp_current INTEGER NOT NULL,
  variant TEXT NOT NULL DEFAULT 'js-nacl-v1',
  author TEXT NOT NULL DEFAULT '',
  company TEXT NOT NULL DEFAULT '',
  contact TEXT NOT NULL DEFAULT '',
  telemetry INTEGER NOT NULL DEFAULT 0,
  block_msg TEXT NOT NULL DEFAULT '',
  prefix TEXT NOT NULL DEFAULT 'LIC',
  tel_token TEXT NOT NULL DEFAULT '',
  source_name TEXT NOT NULL DEFAULT '',
  out_bytes INTEGER NOT NULL DEFAULT 0,
  warnings TEXT NOT NULL DEFAULT ''
);
CREATE TABLE renewals (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  lic_id TEXT NOT NULL,
  new_exp INTEGER NOT NULL,
  created_at INTEGER NOT NULL,
  key_text TEXT NOT NULL
);
CREATE INDEX idx_renewals_lic ON renewals(lic_id);
CREATE TABLE telemetry (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  lic_id TEXT NOT NULL,
  ts INTEGER NOT NULL,
  event TEXT NOT NULL DEFAULT 'open',
  country TEXT NOT NULL DEFAULT '',
  tz TEXT NOT NULL DEFAULT '',
  ip_anon TEXT NOT NULL DEFAULT '',
  fp TEXT NOT NULL DEFAULT '',
  ua TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_tel_lic_ts ON telemetry(lic_id, ts);
CREATE INDEX idx_tel_ts ON telemetry(ts);
CREATE TABLE alerts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  lic_id TEXT NOT NULL,
  ts INTEGER NOT NULL,
  detail TEXT NOT NULL DEFAULT '',
  channels TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_alerts_lic_ts ON alerts(lic_id, ts);
CREATE TABLE login_attempts (ip TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX idx_login_ip ON login_attempts(ip, ts);
PRAGMA user_version = 1;
SQL);
            $v = 1;
        }
        if ($v < 2) {
            $pdo->exec("ALTER TABLE licenses ADD COLUMN revoked_at INTEGER NOT NULL DEFAULT 0; ALTER TABLE licenses ADD COLUMN reinstated_at INTEGER NOT NULL DEFAULT 0; ALTER TABLE licenses ADD COLUMN revoke_msg TEXT NOT NULL DEFAULT ''; PRAGMA user_version = 2;");
            $v = 2;
        }
        if ($v < 3) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_locks (ip TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0, stage INTEGER NOT NULL DEFAULT 0, locked_until INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0); PRAGMA user_version = 3;");
            $v = 3;
        }
        if ($v < 4) {
            $pdo->exec("ALTER TABLE licenses ADD COLUMN original_path TEXT NOT NULL DEFAULT ''; PRAGMA user_version = 4;");
        }
    }
}
