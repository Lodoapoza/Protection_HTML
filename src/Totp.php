<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Double authentification TOTP (RFC 6238 / RFC 4226) : SHA-1, 6 chiffres, pas de 30 s.
 * Compatible Google Authenticator, Microsoft Authenticator, Authy, FreeOTP, 2FAS, Aegis…
 * Le secret est chiffré en base (secretbox) avec une clé dérivée du secret serveur :
 * une fuite de la seule base SQLite ne suffit pas à cloner le second facteur.
 */
final class Totp
{
    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const STEP = 30;
    public const DIGITS = 6;

    public static function newSecret(): string
    {
        return self::b32enc(random_bytes(20)); // 160 bits
    }

    public static function code(string $b32secret, ?int $time = null, int $offsetSteps = 0): string
    {
        $counter = intdiv($time ?? time(), self::STEP) + $offsetSteps;
        $hash = hash_hmac('sha1', pack('J', $counter), self::b32dec($b32secret), true);
        $o = ord($hash[19]) & 0x0F;
        $n = ((ord($hash[$o]) & 0x7F) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);
        return str_pad((string) ($n % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Vérifie un code (tolérance ±1 pas pour le décalage d'horloge).
     * Retourne le numéro de pas accepté, ou null. $lastStep empêche la réutilisation d'un code.
     */
    public static function verify(string $b32secret, string $input, int $lastStep = 0, ?int $time = null): ?int
    {
        $input = (string) preg_replace('/\s+/', '', $input);
        if (!preg_match('/^\d{6}$/', $input)) {
            return null;
        }
        $now = $time ?? time();
        for ($i = -1; $i <= 1; $i++) {
            $step = intdiv($now, self::STEP) + $i;
            if ($step > $lastStep && hash_equals(self::code($b32secret, $now, $i), $input)) {
                return $step;
            }
        }
        return null;
    }

    public static function uri(string $b32secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $b32secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    // --- stockage chiffré du secret ------------------------------------------------

    public static function seal(string $b32secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($b32secret, $nonce, self::boxKey()));
    }

    public static function unseal(string $stored): ?string
    {
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $p = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::boxKey()
        );
        return $p === false ? null : $p;
    }

    private static function boxKey(): string
    {
        return hash('sha256', 'totp-box|' . Keys::load()['secret'], true);
    }

    // --- codes de secours ------------------------------------------------------------

    /** @return list<string> 10 codes en clair (à montrer UNE fois) */
    public static function newRecoveryCodes(): array
    {
        $out = [];
        for ($i = 0; $i < 10; $i++) {
            $c = self::b32enc(random_bytes(7));
            $out[] = substr($c, 0, 5) . '-' . substr($c, 5, 5);
        }
        return $out;
    }

    public static function hashRecovery(string $code): string
    {
        $norm = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        return hash_hmac('sha256', 'recovery|' . $norm, Keys::load()['secret']);
    }

    // --- base32 ---------------------------------------------------------------------

    public static function b32enc(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::B32[(int) bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function b32dec(string $s): string
    {
        $s = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $s));
        $bits = '';
        foreach (str_split($s) as $ch) {
            $bits .= str_pad(decbin((int) strpos(self::B32, $ch)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }
        return $out;
    }
}
