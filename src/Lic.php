<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/** Identifiants, jetons signés et clés de renouvellement (Ed25519 / libsodium). */
final class Lic
{
    public const ID_RE = '/^[A-Z0-9][A-Z0-9-]{3,39}$/';

    public static function newId(): string
    {
        return 'LIC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2)));
    }

    public static function normalizeId(string $s): string
    {
        return strtoupper(trim($s));
    }

    public static function validId(string $s): bool
    {
        return (bool) preg_match(self::ID_RE, $s) && !str_contains($s, '--');
    }

    /** Préfixe de clé (3 lettres) dérivé du produit. */
    public static function prefix(string $product, string $override = ''): string
    {
        $override = strtoupper(trim($override));
        if (preg_match('/^[A-Z0-9]{2,5}$/', $override)) {
            return $override;
        }
        $t = strtr($product, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c',
            'É' => 'E', 'È' => 'E', 'À' => 'A', 'Ç' => 'C']);
        $t = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $t));
        return str_pad(substr($t, 0, 3), 3, 'X');
    }

    /** Jeton de télémétrie : empêche les pings forgés pour des ID devinés. */
    public static function telToken(string $licId, string $secret): string
    {
        return substr(hash_hmac('sha256', 'tel:' . $licId, $secret), 0, 20);
    }

    /**
     * Revendications signées embarquées dans le fichier protégé.
     * @param array<string,mixed> $claims
     * @return array{payload:string,sig:string}
     */
    public static function signClaims(array $claims, string $sk): array
    {
        $payload = json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return ['payload' => $payload, 'sig' => sodium_crypto_sign_detached($payload, $sk)];
    }

    /** Réponse signée du contrôle à distance (verifiée par le fichier protégé). */
    public static function statusReply(string $licId, bool $revoked, int $t, string $sk, string $note = ''): array
    {
        $msg = ($revoked ? 'REVOKE|' : 'OK|') . $licId . '|' . $t . ($revoked ? '|' . $note : '');
        $out = ['r' => $revoked ? 1 : 0, 't' => $t, 's' => base64_encode(sodium_crypto_sign_detached($msg, $sk))];
        if ($revoked) {
            $out['m'] = $note;
        }
        return $out;
    }

    public static function renewalMessage(string $licId, int $exp): string
    {
        return 'RENEW|' . $licId . '|' . $exp;
    }

    /** Clé d'activation : PFX-IDCOMPACT-EXPIRATION-SIGNATURE(base64url). */
    public static function renewalKey(string $licId, int $exp, string $prefix, string $sk): string
    {
        $sig = sodium_crypto_sign_detached(self::renewalMessage($licId, $exp), $sk);
        return $prefix . '-' . str_replace('-', '', $licId) . '-' . $exp . '-' . b64u_encode($sig);
    }

    /** Vérifie une clé (utilisé par les tests et le scanner). */
    public static function verifyRenewalKey(string $key, string $licId, string $pk): ?int
    {
        $key = (string) preg_replace('/\s+/', '', $key);
        $p = explode('-', $key);
        if (count($p) < 4 || $p[1] !== str_replace('-', '', $licId) || !ctype_digit($p[2])) {
            return null;
        }
        $sig = b64u_decode(implode('-', array_slice($p, 3)));
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        $exp = (int) $p[2];
        return sodium_crypto_sign_verify_detached($sig, self::renewalMessage($licId, $exp), $pk) ? $exp : null;
    }
}
