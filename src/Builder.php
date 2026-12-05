<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Assemble le fichier final :
 *   HTML clair tatoué -> deflate -> XSalsa20-Poly1305 (secretbox, clé aléatoire K)
 *   K est « enveloppée » : K xor SHA-512(jeton || signature)[0..32]
 *   => toute modification du jeton signé (date, client…) casse la signature ET le déchiffrement.
 */
final class Builder
{
    public const VARIANT = 'js-nacl-v1';

    /**
     * @param array{lic:string,client:string,product:string,exp:int,blk:string,contact:string,tm:string,tt:string,titulaire:string} $m
     */
    public static function build(array $m, string $plainHtml, array $keys): string
    {
        $claims = [
            'v' => 1,
            'lic' => $m['lic'],
            'cli' => $m['client'],
            'prd' => $m['product'],
            'exp' => $m['exp'],
            'iat' => time(),
            'blk' => $m['blk'],
            'ct' => $m['contact'],
            'tm' => $m['tm'],
            'tt' => $m['tt'],
        ];
        $signed = Lic::signClaims($claims, $keys['sk']);

        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $packed = gzdeflate($plainHtml, 9);
        if ($packed === false) {
            throw new \RuntimeException('Compression impossible.');
        }
        $box = $nonce . sodium_crypto_secretbox($packed, $nonce, $key);
        $mask = substr(hash('sha512', $signed['payload'] . $signed['sig'], true), 0, 32);
        $wrapped = $key ^ $mask;
        sodium_memzero($key);

        $hp = Watermark::honeypots($m['lic'], $keys['secret']);
        $css = Watermark::cssMark($m['lic'], $keys['secret']);
        $zw = Watermark::zw($m['lic']);

        $token = json_encode([
            'p' => base64_encode($signed['payload']),
            's' => base64_encode($signed['sig']),
            'k' => base64_encode($wrapped),
            'pk' => base64_encode($keys['pk']),
        ], JSON_THROW_ON_ERROR);

        $tpl = (string) file_get_contents(APP_ROOT . '/templates/loader.tpl.html');
        $nacl = (string) file_get_contents(APP_ROOT . '/templates/nacl-fast.min.js');
        $loader = (string) file_get_contents(APP_ROOT . '/templates/loader.js');

        return strtr($tpl, [
            '{{LEGAL}}' => Legal::block($m['product'], $m['titulaire'], $m['lic'], $m['contact']),
            '{{TITLE}}' => h($m['product']) . $zw,
            '{{HP_SEED}}' => $hp['seed'],
            '{{HP_BACKUP}}' => $hp['backup'],
            '{{HP_FALLBACK}}' => $hp['fallback'],
            '{{HP_OVERRIDE}}' => $hp['override'],
            '{{WM_ID}}' => $css['id'],
            '{{WM_TINT}}' => $css['tint'],
            '{{NACL}}' => $nacl,
            '{{TOKEN}}' => $token,
            '{{PAYLOAD}}' => base64_encode($box),
            '{{LOADER}}' => $loader,
        ]);
    }
}
