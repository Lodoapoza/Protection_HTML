<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Authentification administrateur :
 *  - mot de passe (password_hash / Argon2id ou bcrypt selon l'hébergeur) ;
 *  - seconde étape TOTP facultative (+ codes de secours) ;
 *  - session durcie, CSRF, limitation des tentatives (mot de passe ET code 2FA) ;
 *  - « epoch » de session : changer le mot de passe déconnecte tous les autres appareils.
 */
final class Auth
{
    /** Verrouillage automatique après inactivité (secondes), 300 par défaut. */
    public static function idle(): int
    {
        return max(1, (int) cfg('IDLE_TIMEOUT', 300));
    }
    private const MAX_FAILS = 5;
    private const LOCK = 900;
    private const PENDING_TTL = 300;
    public const MIN_PASSWORD = 12;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
        session_name('pw_sess');
        session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict']);
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    public static function installed(): bool
    {
        return Keys::exists() && Settings::get('admin_hash') !== '';
    }

    public static function twoFactorEnabled(): bool
    {
        return Settings::get('totp_enabled') === '1' && Settings::get('totp_secret') !== '';
    }

    public static function check(): bool
    {
        self::start();
        if (empty($_SESSION['uid'])) {
            return false;
        }
        if (time() - (int) ($_SESSION['seen'] ?? 0) > self::idle()
            || (string) ($_SESSION['epoch'] ?? '') !== self::epoch()) {
            self::logout();
            return false;
        }
        $_SESSION['seen'] = time();
        return true;
    }

    /** Redirige vers login/setup si nécessaire. */
    public static function require(): void
    {
        if (!self::installed()) {
            header('Location: setup.php');
            exit;
        }
        if (!self::check()) {
            header('Location: login.php');
            exit;
        }
    }

    public static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function locked(): bool
    {
        Db::run('DELETE FROM login_attempts WHERE ts < ?', [time() - self::LOCK]);
        $n = (int) (Db::one('SELECT COUNT(*) AS n FROM login_attempts WHERE ip = ? AND ts >= ?', [self::ip(), time() - self::LOCK])['n'] ?? 0);
        return $n >= self::MAX_FAILS;
    }

    private static function fail(): void
    {
        Db::run('INSERT INTO login_attempts(ip, ts) VALUES(?, ?)', [self::ip(), time()]);
        usleep(400000);
    }

    /** Vérifie le mot de passe courant sans ouvrir de session (pour les actions sensibles). */
    public static function verifyPassword(string $password): bool
    {
        if (self::locked()) {
            return false;
        }
        $hash = Settings::get('admin_hash');
        if ($hash !== '' && password_verify($password, $hash)) {
            return true;
        }
        self::fail();
        return false;
    }

    /**
     * Étape 1 : mot de passe. 'ok' = connecté, '2fa' = code requis, false = refus.
     * @return 'ok'|'2fa'|false
     */
    public static function attempt(string $password): string|false
    {
        if (!self::verifyPassword($password)) {
            return false;
        }
        Db::run('DELETE FROM login_attempts WHERE ip = ?', [self::ip()]);
        $hash = Settings::get('admin_hash');
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Settings::set('admin_hash', password_hash($password, PASSWORD_DEFAULT));
        }
        self::start();
        if (self::twoFactorEnabled()) {
            session_regenerate_id(true);
            $_SESSION = ['p2fa' => time(), 'csrf' => bin2hex(random_bytes(24))];
            return '2fa';
        }
        self::open();
        return 'ok';
    }

    public static function pending2fa(): bool
    {
        self::start();
        return !empty($_SESSION['p2fa']) && time() - (int) $_SESSION['p2fa'] <= self::PENDING_TTL && self::twoFactorEnabled();
    }

    /** Étape 2 : code TOTP à 6 chiffres ou code de secours. */
    public static function attempt2fa(string $code): bool
    {
        if (!self::pending2fa() || self::locked()) {
            return false;
        }
        if (self::checkSecondFactor($code)) {
            Db::run('DELETE FROM login_attempts WHERE ip = ?', [self::ip()]);
            self::open();
            return true;
        }
        self::fail();
        return false;
    }

    /** TOTP (anti-rejeu) ou code de secours à usage unique. */
    public static function checkSecondFactor(string $code): bool
    {
        $secret = Totp::unseal(Settings::get('totp_secret'));
        if ($secret !== null) {
            $step = Totp::verify($secret, $code, (int) Settings::get('totp_last_step', '0'));
            if ($step !== null) {
                Settings::set('totp_last_step', (string) $step);
                return true;
            }
        }
        $codes = json_decode(Settings::get('recovery_codes', '[]'), true);
        if (is_array($codes) && preg_match('/[A-Za-z0-9]{10}/', (string) preg_replace('/[^A-Za-z0-9]/', '', $code))) {
            $h = Totp::hashRecovery($code);
            foreach ($codes as $i => $stored) {
                if (is_string($stored) && hash_equals($stored, $h)) {
                    unset($codes[$i]);
                    Settings::set('recovery_codes', json_encode(array_values($codes)));
                    return true;
                }
            }
        }
        return false;
    }

    private static function open(): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION = ['uid' => 1, 'seen' => time(), 'csrf' => bin2hex(random_bytes(24)), 'epoch' => self::epoch()];
    }

    /** Change à chaque changement de mot de passe / « déconnecter partout ». */
    public static function epoch(): string
    {
        $e = Settings::get('sess_epoch');
        if ($e === '') {
            $e = bin2hex(random_bytes(8));
            Settings::set('sess_epoch', $e);
        }
        return $e;
    }

    public static function rotateEpoch(): void
    {
        Settings::set('sess_epoch', bin2hex(random_bytes(8)));
        self::start();
        if (!empty($_SESSION['uid'])) {
            $_SESSION['epoch'] = self::epoch(); // la session courante reste valide
        }
    }

    public static function setPassword(string $password): void
    {
        Settings::set('admin_hash', password_hash($password, PASSWORD_DEFAULT));
        self::rotateEpoch();
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        session_destroy();
    }

    public static function csrf(): string
    {
        self::start();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
        return (string) $_SESSION['csrf'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::start();
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $token);
    }

    public static function flash(string $type, string $msg): void
    {
        self::start();
        $_SESSION['flash'][] = ['t' => $type, 'm' => $msg];
    }

    /** @return list<array{t:string,m:string}> */
    public static function takeFlash(): array
    {
        self::start();
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }

    /** En-têtes de sécurité communs aux pages d'administration. */
    public static function secureHeaders(): void
    {
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; manifest-src 'self'; worker-src 'self'");
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        if (is_https()) {
            header('Strict-Transport-Security: max-age=15552000');
        }
    }
}
