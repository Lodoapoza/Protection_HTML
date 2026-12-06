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

    /** Balises dont le contenu interne (code, styles, SVG, modèles) ne reçoit jamais de tatouage texte. */
    private const RAW_TAGS = ['script', 'style', 'textarea', 'pre', 'code', 'noscript', 'option', 'select', 'svg', 'template'];
    private const RAWTEXT_TAGS = ['script', 'style', 'textarea'];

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

    /**
     * Tatoue le HTML clair (avant chiffrement) : ZW dans <title> et dans quelques
     * nœuds texte, bloc CSS fantôme, commentaires, script-leurre et protections anti-copie.
     * Les blocs <script>/<style>/<svg>/commentaires… sont isolés en O(N) (sans backtrack PCRE) puis restaurés à l'identique.
     */
    public static function injectPlain(string $html, string $licId, string $secret): string
    {
        $zw = self::zw($licId);
        $hp = self::honeypots($licId, $secret);
        $css = self::cssMark($licId, $secret);

        $blocks = [];
        $html = self::maskRawBlocks($html, $blocks);

        // 1. <title>
        $titled = @preg_replace_callback(
            '~(<title\b[^>]*>)(.*?)(</title>)~is',
            static fn(array $m): string => $m[1] . $m[2] . $zw . $m[3],
            $html,
            1
        );
        if (is_string($titled)) {
            $html = $titled;
        }

        // 2. quelques nœuds texte du <body> (parcours linéaire O(N), jamais dans le code ni dans les attributs).
        $parts = self::splitHtmlTags($html);
        $eligible = [];
        $inBody = stripos($html, '<body') === false;
        foreach ($parts as $i => $p) {
            if ($i % 2 === 1) {
                if (preg_match('~^<body\b~i', $p)) {
                    $inBody = true;
                }
                continue;
            }
            if ($inBody && strlen(trim($p)) >= 30 && preg_match('/\S\s+\S/u', $p) && !preg_match('/[\x00\x01{};="<>`$]/', $p)) {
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

        // 5. protections anti-copie (clic droit, glisser, raccourcis développeur) placées en tête sans casser le DOCTYPE
        if (preg_match('~<head\b[^>]*>~i', $html, $hm, PREG_OFFSET_CAPTURE)) {
            $at = $hm[0][1] + strlen($hm[0][0]);
            $html = substr($html, 0, $at) . self::GUARD . substr($html, $at);
        } elseif (preg_match('~<!doctype[^>]*>~i', $html, $dm, PREG_OFFSET_CAPTURE)) {
            $at = $dm[0][1] + strlen($dm[0][0]);
            $html = substr($html, 0, $at) . self::GUARD . substr($html, $at);
        } else {
            $html = self::GUARD . $html;
        }

        return strtr($html, $blocks);
    }

    /** Isolateur O(N) de commentaires HTML et blocs bruts (sans backtracking PCRE). */
    private static function maskRawBlocks(string $html, array &$blocks): string
    {
        $prefix = "\x01PW" . bin2hex(random_bytes(4)) . '_';
        $len = strlen($html);
        $pos = 0;
        $out = '';

        while ($pos < $len) {
            $lt = strpos($html, '<', $pos);
            if ($lt === false) {
                $out .= substr($html, $pos);
                break;
            }
            $out .= substr($html, $pos, $lt - $pos);

            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                $end = strpos($html, '-->', $lt + 4);
                if ($end === false) {
                    $out .= substr($html, $lt);
                    break;
                }
                $end += 3;
                $k = $prefix . count($blocks) . "\x01";
                $blocks[$k] = substr($html, $lt, $end - $lt);
                $out .= $k;
                $pos = $end;
                continue;
            }

            // Lit le nom de la balise ouvrante
            $nameStart = $lt + 1;
            $nameEnd = $nameStart;
            while ($nameEnd < $len && (ctype_alnum($html[$nameEnd]) || $html[$nameEnd] === '-' || $html[$nameEnd] === '_')) {
                $nameEnd++;
            }
            $tagName = strtolower(substr($html, $nameStart, $nameEnd - $nameStart));
            if ($tagName !== '' && in_array($tagName, self::RAW_TAGS, true)
                && ($nameEnd >= $len || $html[$nameEnd] === '>' || $html[$nameEnd] === '/' || ctype_space($html[$nameEnd]))) {
                $gt = self::findTagEnd($html, $nameEnd);
                if ($gt === false) {
                    $out .= substr($html, $lt);
                    break;
                }
                $openTag = substr($html, $lt, $gt - $lt + 1);
                // Balise auto-fermante (ex: <svg .../>)
                if (substr(rtrim(substr($openTag, 0, -1)), -1) === '/') {
                    $k = $prefix . count($blocks) . "\x01";
                    $blocks[$k] = $openTag;
                    $out .= $k;
                    $pos = $gt + 1;
                    continue;
                }
                $closeEnd = in_array($tagName, self::RAWTEXT_TAGS, true)
                    ? self::findRawClose($html, $tagName, $gt + 1)
                    : self::findNestedClose($html, $tagName, $gt + 1);
                if ($closeEnd !== false) {
                    $k = $prefix . count($blocks) . "\x01";
                    $blocks[$k] = substr($html, $lt, $closeEnd - $lt);
                    $out .= $k;
                    $pos = $closeEnd;
                    continue;
                }
            }

            $out .= '<';
            $pos = $lt + 1;
        }
        return $out;
    }

    private static function findTagEnd(string $html, int $from): int|false
    {
        $len = strlen($html);
        $quote = '';
        for ($i = $from; $i < $len; $i++) {
            $c = $html[$i];
            if ($quote !== '') {
                if ($c === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '>') {
                return $i;
            }
        }
        return false;
    }

    private static function findRawClose(string $html, string $tag, int $from): int|false
    {
        $needle = '</' . $tag;
        $nlen = strlen($needle);
        $len = strlen($html);
        $pos = $from;
        while ($pos < $len) {
            $idx = stripos($html, $needle, $pos);
            if ($idx === false) {
                return false;
            }
            $after = $idx + $nlen;
            if ($after < $len && ($html[$after] === '>' || ctype_space($html[$after]))) {
                $gt = strpos($html, '>', $after);
                return $gt === false ? false : $gt + 1;
            }
            $pos = $after;
        }
        return false;
    }

    private static function findNestedClose(string $html, string $tag, int $from): int|false
    {
        $tlen = strlen($tag);
        $len = strlen($html);
        $depth = 1;
        $pos = $from;
        while ($pos < $len) {
            $lt = strpos($html, '<', $pos);
            if ($lt === false) {
                return false;
            }
            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                $end = strpos($html, '-->', $lt + 4);
                if ($end === false) {
                    return false;
                }
                $pos = $end + 3;
                continue;
            }
            if ($lt + 2 + $tlen <= $len && $html[$lt + 1] === '/'
                && strncasecmp(substr($html, $lt + 2, $tlen), $tag, $tlen) === 0
                && ($lt + 2 + $tlen === $len || $html[$lt + 2 + $tlen] === '>' || ctype_space($html[$lt + 2 + $tlen]))) {
                $gt = strpos($html, '>', $lt + 2 + $tlen);
                if ($gt === false) {
                    return false;
                }
                $depth--;
                if ($depth === 0) {
                    return $gt + 1;
                }
                $pos = $gt + 1;
                continue;
            }
            if ($lt + 1 + $tlen <= $len
                && strncasecmp(substr($html, $lt + 1, $tlen), $tag, $tlen) === 0
                && ($lt + 1 + $tlen === $len || $html[$lt + 1 + $tlen] === '>' || $html[$lt + 1 + $tlen] === '/' || ctype_space($html[$lt + 1 + $tlen]))) {
                $gt = self::findTagEnd($html, $lt + 1 + $tlen);
                if ($gt === false) {
                    return false;
                }
                if (substr(rtrim(substr($html, $lt, $gt - $lt)), -1) !== '/') {
                    $depth++;
                }
                $pos = $gt + 1;
                continue;
            }
            $pos = $lt + 1;
        }
        return false;
    }

    /** Découpe en O(N) un HTML masqué en alternant [texte, balise, texte, ...]. @return list<string> */
    private static function splitHtmlTags(string $html): array
    {
        $parts = [];
        $len = strlen($html);
        $pos = 0;
        while ($pos < $len) {
            $lt = strpos($html, '<', $pos);
            if ($lt === false) {
                $parts[] = substr($html, $pos);
                break;
            }
            $gt = self::findTagEnd($html, $lt + 1);
            if ($gt === false) {
                $parts[] = substr($html, $pos);
                break;
            }
            $parts[] = substr($html, $pos, $lt - $pos);
            $parts[] = substr($html, $lt, $gt - $lt + 1);
            $pos = $gt + 1;
        }
        if ($parts === []) {
            $parts[] = '';
        }
        return $parts;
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
