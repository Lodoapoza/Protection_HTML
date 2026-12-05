<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Clé maître Ed25519 (signature des licences) + secret serveur (HMAC pièges à miel,
 * jetons de télémétrie). Stockés dans data/keys.php : même si le dossier était exposé,
 * le fichier est du PHP qui n'affiche rien.
 */
final class Keys
{
    /** @var array{sk:string,pk:string,secret:string}|null */
    private static ?array $cache = null;

    public static function path(): string
    {
        return data_dir() . '/keys.php';
    }

    public static function exists(): bool
    {
        return is_file(self::path());
    }

    public static function generate(): void
    {
        if (self::exists()) {
            return;
        }
        if (!extension_loaded('sodium')) {
            throw new \RuntimeException('Extension PHP sodium absente.');
        }
        $kp = sodium_crypto_sign_keypair();
        $data = [
            'sk' => base64_encode(sodium_crypto_sign_secretkey($kp)),
            'pk' => base64_encode(sodium_crypto_sign_publickey($kp)),
            'secret' => base64_encode(random_bytes(32)),
            'created' => time(),
        ];
        $php = "<?php\ndefined('PW_APP') or exit;\nreturn " . var_export($data, true) . ";\n";
        $tmp = self::path() . '.tmp' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $php, LOCK_EX) === false) {
            throw new \RuntimeException('Écriture des clés impossible.');
        }
        @chmod($tmp, 0600);
        rename($tmp, self::path());
        sodium_memzero($kp);
    }

    /** @return array{sk:string,pk:string,secret:string} valeurs binaires */
    public static function load(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        if (!self::exists()) {
            throw new \RuntimeException('Clés absentes : exécutez l’installation (setup.php).');
        }
        /** @var array<string,mixed> $d */
        $d = require self::path();
        return self::$cache = [
            'sk' => (string) base64_decode((string) $d['sk']),
            'pk' => (string) base64_decode((string) $d['pk']),
            'secret' => (string) base64_decode((string) $d['secret']),
        ];
    }

    /** Empreinte courte de la clé publique (affichage / vérification visuelle). */
    public static function fingerprint(): string
    {
        return strtoupper(substr(hash('sha256', self::load()['pk']), 0, 16));
    }
}
