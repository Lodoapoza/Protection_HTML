<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Tatouage multi-couches, unique par licence :
 *  1. stéganographie Unicode (U+200B = 0, U+200C = 1), ID préfixé de sa longueur ;
 *  2. variations CSS fantômes (variables --wm-*) ;
 *  3. pièges à miel (fausses clés) déterministes : HMAC(secret serveur, type|ID).
 * Le scanner recalcule tout cela pour chaque licence connue.
 */
final class Watermark
{
    public const ZW0 = "\u{200B}";
    public const ZW1 = "\u{200C}";
    public const KINDS = ['seed', 'backup', 'fallback', 'override', 'legacy'];

    /** Encode un ID en caractères invisibles : [longueur][octets…] en binaire. */
    public static function zw(string $id): string
    {
        $bytes = chr(min(255, strlen($id))) . $id;
        $out = '';
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $out .= strtr(str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT), ['0' => self::ZW0, '1' => self::ZW1]);
        }
        return $out;
    }

    /** @return list<string> tous les IDs retrouvés dans les suites de caractères invisibles. */
    public static function decodeAll(string $text): array
    {
        $ids = [];
        if (!preg_match_all('/[\x{200B}\x{200C}]{24,}/u', $text, $m)) {
            return $ids;
        }
        foreach ($m[0] as $run) {
            $bits = strtr($run, [self::ZW0 => '0', self::ZW1 => '1']);
            $bits = substr($bits, 0, intdiv(strlen($bits), 8) * 8);
            $bytes = '';
            for ($i = 0, $n = strlen($bits); $i < $n; $i += 8) {
                $bytes .= chr((int) bindec(substr($bits, $i, 8)));
            }
            // Peut contenir plusieurs marques accolées : on lit séquentiellement.
            $pos = 0;
            while ($pos < strlen($bytes)) {
                $len = ord($bytes[$pos]);
                if ($len < 4 || $pos + 1 + $len > strlen($bytes)) {
                    break;
                }
                $cand = substr($bytes, $pos + 1, $len);
                if (preg_match('/^[\x20-\x7E]+$/', $cand)) {
                    $ids[] = $cand;
                }
                $pos += 1 + $len;
            }
        }
        return $ids;
    }

    /** @return array<string,string> kind => 64 hex */
    public static function honeypots(string $licId, string $secret): array
    {
        $out = [];
        foreach (self::KINDS as $k) {
            $out[$k] = hash_hmac('sha256', 'hp:' . $k . ':' . $licId, $secret);
        }
        return $out;
    }

    /** @return array{id:string,tint:string} marqueur CSS fantôme. */
    public static function cssMark(string $licId, string $secret): array
    {
        $h = hash_hmac('sha256', 'css:' . $licId, $secret);
        return [
            'id' => substr($h, 0, 12),
            'tint' => sprintf('rgb(%d,%d,%d)', 250 + (hexdec(substr($h, 12, 2)) % 6), 250 + (hexdec(substr($h, 14, 2)) % 6), 250 + (hexdec(substr($h, 16, 2)) % 6)),
        ];
    }

    /** Blocs jamais modifiés : le code et les données ne doivent contenir aucune marque. */
    private const RAW = '~<!--.*?-->|<(script|style|textarea|pre|code|noscript|option|select|svg|template)\b[^>]*>.*?</\1\s*>~is';

    /**
     * Tatoue le HTML clair (avant chiffrement) : ZW dans <title> et dans quelques
     * nœuds texte, bloc CSS fantôme, commentaires, script-leurre et protections anti-copie.
     * Les blocs <script>/<style>/commentaires… sont isolés d'abord puis restaurés à l'identique.
     */
    public static function injectPlain(string $html, string $licId, string $secret): string
    {
        $zw = self::zw($licId);
        $hp = self::honeypots($licId, $secret);
        $css = self::cssMark($licId, $secret);

        $blocks = [];
        $html = (string) preg_replace_callback(self::RAW, static function (array $m) use (&$blocks): string {
            $k = "\x00PW" . count($blocks) . "\x00";
            $blocks[$k] = $m[0];
            return $k;
        }, $html);

        // 1. <title>
        $html = (string) preg_replace_callback(
            '~(<title\b[^>]*>)(.*?)(</title>)~is',
            static fn(array $m): string => $m[1] . $m[2] . $zw . $m[3],
            $html,
            1
        );

        // 2. quelques nœuds texte du <body> (jamais dans le code ni dans les attributs).
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (is_array($parts)) {
            $eligible = [];
            $inBody = stripos($html, '<body') === false;
            foreach ($parts as $i => $p) {
                if ($i % 2 === 1) {
                    if (preg_match('~^<body\b~i', $p)) {
                        $inBody = true;
                    }
                    continue;
                }
                if ($inBody && strlen(trim($p)) >= 30 && preg_match('/\S\s+\S/u', $p) && !preg_match('/[\x00{};="<>`$]/', $p)) {
                    $eligible[] = $i;
                }
            }
            $want = min(6, count($eligible));
            for ($k = 0; $k < $want; $k++) {
                $idx = $eligible[(int) floor($k * count($eligible) / max(1, $want))];
                $txt = $parts[$idx];
                $space = strpos($txt, ' ', (int) min(10, max(0, strlen($txt) - 12)));
                if ($space !== false) {
                    $parts[$idx] = substr($txt, 0, $space) . $zw . substr($txt, $space);
                }
            }
            $html = implode('', $parts);
        }

        // 3. CSS fantôme + piège à miel CSS
        $style = '<style>/* FALLBACK_KEY_HEX: ' . $hp['fallback'] . ' */:root{--wm-id:"' . $css['id'] . '";--wm-tint:' . $css['tint'] . ';}</style>';
        $html = self::insertBefore($html, '</head>', $style, false) ?? $style . $html;

        // 4. commentaire leurre après <body>, script leurre avant </body>
        $bait = '<!-- LEGACY_API_KEY: ' . $hp['legacy'] . ' -->';
        if (preg_match('~<body\b[^>]*>~i', $html, $bm, PREG_OFFSET_CAPTURE)) {
            $at = $bm[0][1] + strlen($bm[0][0]);
            $html = substr($html, 0, $at) . $bait . substr($html, $at);
        } else {
            $html .= $bait;
        }
        $js = '<script>/* ADMIN_OVERRIDE_TOKEN=' . $hp['override'] . ' */</script>';
        $html = self::insertBefore($html, '</body>', $js, true) ?? $html . $js;

        // 5. protections anti-copie (clic droit, glisser, raccourcis développeur) placées en tête
        if (preg_match('~<head\b[^>]*>~i', $html, $hm, PREG_OFFSET_CAPTURE)) {
            $at = $hm[0][1] + strlen($hm[0][0]);
            $html = substr($html, 0, $at) . self::GUARD . substr($html, $at);
        } else {
            $html = self::GUARD . $html;
        }

        return strtr($html, $blocks);
    }

    /** Bloque clic droit, glisser-déposer et raccourcis d'inspection / enregistrement / code source. */
    public const GUARD = '<script>(function(){var b=function(e){e.preventDefault();e.stopPropagation();return false};'
        . 'document.addEventListener("contextmenu",b,true);document.addEventListener("dragstart",b,true);'
        . 'document.addEventListener("keydown",function(e){var k=(e.key||"").toLowerCase(),c=e.ctrlKey||e.metaKey;'
        . 'if(e.keyCode===123||k==="f12"||(c&&(k==="u"||k==="s"))||(c&&e.shiftKey&&(k==="i"||k==="j"||k==="c"))||(e.metaKey&&e.altKey&&(k==="i"||k==="j"||k==="u"||k==="c"))){b(e)}},true)})();</script>';

    /** Insère $ins avant la première (ou dernière) occurrence de $tag ; null si absente. */
    private static function insertBefore(string $html, string $tag, string $ins, bool $last): ?string
    {
        $pos = $last ? strripos($html, $tag) : stripos($html, $tag);
        return $pos === false ? null : substr($html, 0, $pos) . $ins . substr($html, $pos);
    }
}
