<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/**
 * Fusion récursive d'un projet web (HTML seul ou ZIP) en un unique document autonome :
 * CSS -> <style>, JS -> <script>, images / polices / médias -> data: URI base64.
 * Rien n'est extrait sur le disque (lecture en mémoire via ZipArchive) : pas de zip-slip.
 */
final class Bundler
{
    private const MAX_ENTRIES = 5000;
    private const MAX_UNCOMPRESSED = 400 * 1024 * 1024;
    private const MAX_FILE = 30 * 1024 * 1024;
    private const MAX_INLINED = 160 * 1024 * 1024;

    private const MIME = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon',
        'bmp' => 'image/bmp', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject', 'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    ];

    /** @var array<string,int|string> chemin ZIP normalisé => index ZIP (int) ou contenu (string) */
    private array $files = [];
    /** @var array<string,string> chemin en minuscules => chemin réel */
    private array $lower = [];
    private ?\ZipArchive $zip = null;
    private bool $hasArchive = false;
    /** @var list<string> */
    private array $warnings = [];
    /** @var array<string,string> cache data URI */
    private array $uri = [];
    private int $inlinedBytes = 0;
    private int $inlinedCount = 0;
    /** @var list<string> scripts classiques différés (déplacés en fin de body) */
    private array $deferred = [];
    private bool $hasLocalRefs = false;

    /** @return array{html:string,warnings:list<string>,files:int,inlined:int} */
    public static function fromHtmlString(string $html): array
    {
        $b = new self();
        $b->hasArchive = false;
        $html = self::utf8($html);
        if (trim($html) === '') {
            throw new \InvalidArgumentException('Le fichier HTML soumis est vide.');
        }
        $out = $b->processHtml($html, '');
        if ($b->hasLocalRefs) {
            $b->warnings[] = 'Fichier HTML seul : certaines ressources locales référencées (CSS/JS/images) n’ont pas pu être intégrées. Utilisez un ZIP si elles sont dans des fichiers séparés.';
        }
        return ['html' => $out, 'warnings' => array_values(array_unique($b->warnings)), 'files' => 1, 'inlined' => $b->inlinedCount];
    }

    /** @return array{html:string,warnings:list<string>,files:int,inlined:int} */
    public static function fromZipFile(string $path): array
    {
        $b = new self();
        $b->hasArchive = true;
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \InvalidArgumentException('Archive ZIP illisible ou corrompue.');
        }
        $b->zip = $zip;
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException('Archive trop volumineuse (trop de fichiers).');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $st['name']);
            if ($name === '' || str_ends_with($name, '/') || str_contains($name, "\0")) {
                continue;
            }
            $norm = self::normalize($name);
            if ($norm === null || str_starts_with($norm, '__MACOSX/') || str_contains('/' . $norm, '/.')) {
                continue;
            }
            $total += (int) $st['size'];
            if ($total > self::MAX_UNCOMPRESSED) {
                throw new \InvalidArgumentException('Archive trop volumineuse une fois décompressée.');
            }
            $b->files[$norm] = $i;
            $b->lower[strtolower($norm)] = $norm;
        }
        $index = null;
        $best = [PHP_INT_MAX, ''];
        $htmlCount = 0;
        foreach (array_keys($b->files) as $p) {
            if (preg_match('/\.html?$/i', $p)) {
                $htmlCount++;
                $depth = substr_count($p, '/');
                $pri = strtolower(basename($p)) === 'index.html' ? 0 : 1;
                $score = [$depth * 2 + $pri, $p];
                if ($score[0] < $best[0] || ($score[0] === $best[0] && strcmp($score[1], $best[1]) < 0)) {
                    $best = $score;
                    $index = $p;
                }
            }
        }
        if ($index === null) {
            $zip->close();
            throw new \InvalidArgumentException('Aucun fichier .html trouvé dans l’archive.');
        }
        if ($htmlCount > 1) {
            $b->warnings[] = ($htmlCount - 1) . ' autre(s) page(s) HTML présentes dans l’archive : seule « ' . $index . ' » est incluse (les liens entre pages ne fonctionneront pas).';
        }
        $html = self::utf8((string) $b->read($index));
        if (trim($html) === '') {
            $zip->close();
            throw new \InvalidArgumentException('La page HTML principale de l’archive est vide.');
        }
        $out = $b->processHtml($html, self::dir($index));
        $files = count($b->files);
        $zip->close();
        return ['html' => $out, 'warnings' => array_values(array_unique($b->warnings)), 'files' => $files, 'inlined' => $b->inlinedCount];
    }

    // ------------------------------------------------------------------ HTML

    private function processHtml(string $html, string $baseDir): string
    {
        @ini_set('pcre.backtrack_limit', '10000000');
        $this->deferred = [];
        $this->hasLocalRefs = false;

        // Masquage O(N) des commentaires et <script> inline (aucun risque de backtrack PCRE sur de gros scripts).
        $masked = [];
        $html = self::maskInlineScriptsAndComments($html, $masked);
        $html = self::safeReplace('~<base\b[^>]*>~i', static fn(): string => '', $html);

        // Blocs <style> (parcours O(N)) et attributs style="...".
        $html = $this->processStyleBlocks($html, $baseDir);
        $html = self::safeReplace(
            '~(\sstyle\s*=\s*)(["\'])(.*?)\2~is',
            fn(array $m): string => $m[1] . $m[2] . $this->processCss($m[3], $baseDir, 0) . $m[2],
            $html
        );

        // Médias : img, source, video, audio, track, embed, input, image(svg).
        $html = self::safeReplace(
            '~<(img|source|video|audio|track|embed|input|image)\b[^>]*>~i',
            fn(array $m): string => $this->inlineMediaTag($m[0], $baseDir),
            $html
        );

        // <link>
        $html = self::safeReplace(
            '~<link\b[^>]*>~i',
            fn(array $m): string => $this->processLink($m[0], $baseDir),
            $html
        );

        // <script src> (avec ou sans guillemets, en excluant data-src)
        $html = self::safeReplace(
            '~<script\b([^>]*?)(?<![a-z0-9_-])src\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))([^>]*)>\s*</script\s*>~is',
            fn(array $m): string => $this->processScript($m[1] . ' ' . $m[5], $m[2] !== '' ? $m[2] : ($m[3] !== '' ? $m[3] : $m[4]), $baseDir, $m[0]),
            $html
        );

        if ($this->deferred !== []) {
            $tail = implode("\n", $this->deferred);
            $pos = strripos($html, '</body>');
            $html = $pos !== false ? substr($html, 0, $pos) . $tail . substr($html, $pos) : $html . $tail;
        }
        if (!preg_match('~<meta[^>]+charset~i', $html)) {
            $html = preg_match('~<head\b[^>]*>~i', $html)
                ? self::safeReplace('~<head\b[^>]*>~i', static fn(array $m): string => $m[0] . '<meta charset="utf-8">', $html, 1)
                : '<meta charset="utf-8">' . $html;
        }
        $unmasked = strtr($html, $masked);
        if (!preg_match('~<!doctype~i', $unmasked)) {
            $unmasked = "<!DOCTYPE html>\n" . $unmasked;
        }
        return $unmasked;
    }

    /** Masque en O(N) les <!-- ... --> et les <script> sans attribut src=. */
    private static function maskInlineScriptsAndComments(string $html, array &$masked): string
    {
        $prefix = "\x01PB" . bin2hex(random_bytes(4)) . '_';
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

            // Commentaire HTML <!-- ... -->
            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                $end = strpos($html, '-->', $lt + 4);
                if ($end === false) {
                    $out .= substr($html, $lt);
                    break;
                }
                $end += 3;
                $k = $prefix . count($masked) . "\x01";
                $masked[$k] = substr($html, $lt, $end - $lt);
                $out .= $k;
                $pos = $end;
                continue;
            }

            // Balise <script ...>
            if ($lt + 7 <= $len && strncasecmp(substr($html, $lt, 7), '<script', 7) === 0) {
                $nextCh = $lt + 7 < $len ? $html[$lt + 7] : '';
                if ($nextCh === '>' || $nextCh === '/' || ctype_space($nextCh)) {
                    $gt = self::findTagEnd($html, $lt + 7);
                    if ($gt === false) {
                        $out .= substr($html, $lt);
                        break;
                    }
                    $openTag = substr($html, $lt, $gt - $lt + 1);
                    if (!preg_match('/(?<![a-z0-9_-])src\s*=/i', $openTag)) {
                        $close = self::findClosingTag($html, 'script', $gt + 1);
                        if ($close !== false) {
                            $k = $prefix . count($masked) . "\x01";
                            $masked[$k] = substr($html, $lt, $close - $lt);
                            $out .= $k;
                            $pos = $close;
                            continue;
                        }
                    }
                    $out .= $openTag;
                    $pos = $gt + 1;
                    continue;
                }
            }

            $out .= '<';
            $pos = $lt + 1;
        }
        return $out;
    }

    /** Traite tous les blocs <style>...</style> en O(N) sans backtracking PCRE. */
    private function processStyleBlocks(string $html, string $baseDir): string
    {
        $len = strlen($html);
        $pos = 0;
        $out = '';

        while ($pos < $len) {
            $lt = stripos($html, '<style', $pos);
            if ($lt === false) {
                $out .= substr($html, $pos);
                break;
            }
            $out .= substr($html, $pos, $lt - $pos);
            $nextCh = $lt + 6 < $len ? $html[$lt + 6] : '';
            if ($nextCh !== '>' && $nextCh !== '/' && !ctype_space($nextCh)) {
                $out .= '<style';
                $pos = $lt + 6;
                continue;
            }
            $gt = self::findTagEnd($html, $lt + 6);
            if ($gt === false) {
                $out .= substr($html, $lt);
                break;
            }
            $closeStart = self::findClosingTagStart($html, 'style', $gt + 1);
            if ($closeStart === false) {
                $out .= substr($html, $lt, $gt - $lt + 1);
                $pos = $gt + 1;
                continue;
            }
            $closeEnd = strpos($html, '>', $closeStart);
            if ($closeEnd === false) {
                $out .= substr($html, $lt);
                break;
            }
            $closeEnd++;
            $openTag = substr($html, $lt, $gt - $lt + 1);
            $cssBody = substr($html, $gt + 1, $closeStart - ($gt + 1));
            $closeTag = substr($html, $closeStart, $closeEnd - $closeStart);
            $out .= $openTag . $this->processCss($cssBody, $baseDir, 0) . $closeTag;
            $pos = $closeEnd;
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

    private static function findClosingTagStart(string $html, string $tag, int $from): int|false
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
                return $idx;
            }
            $pos = $after;
        }
        return false;
    }

    private static function findClosingTag(string $html, string $tag, int $from): int|false
    {
        $start = self::findClosingTagStart($html, $tag, $from);
        if ($start === false) {
            return false;
        }
        $gt = strpos($html, '>', $start);
        return $gt === false ? false : $gt + 1;
    }

    private static function safeReplace(string $pattern, callable $cb, string $subject, int $limit = -1): string
    {
        $res = @preg_replace_callback($pattern, $cb, $subject, $limit);
        return is_string($res) ? $res : $subject;
    }

    private function processLink(string $tag, string $baseDir): string
    {
        $rel = strtolower($this->attr($tag, 'rel') ?? '');
        $href = $this->attr($tag, 'href');
        if ($href === null) {
            return $tag;
        }
        $path = $this->resolve($href, $baseDir);
        if (preg_match('/\b(manifest|preload|modulepreload|prefetch|dns-prefetch|preconnect)\b/', $rel)) {
            return ($path !== null || !preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $href)) && !str_starts_with($href, 'data:') ? '' : $tag;
        }
        if (str_contains($rel, 'stylesheet')) {
            if ($path === null) {
                $this->noteMissingRef($href, true);
                return $tag;
            }
            $css = $this->processCss(self::utf8((string) $this->read($path)), self::dir($path), 0);
            $media = $this->attr($tag, 'media');
            $this->inlinedCount++;
            return '<style' . ($media !== null ? ' media="' . htmlspecialchars($media, ENT_QUOTES) . '"' : '') . ">\n" . $css . "\n</style>";
        }
        if (str_contains($rel, 'icon')) {
            $uri = $path !== null ? $this->dataUri($path) : null;
            return $uri !== null ? $this->setAttr($tag, 'href', $uri) : $tag;
        }
        return $tag;
    }

    private function processScript(string $attrs, string $src, string $baseDir, string $orig): string
    {
        $path = $this->resolve($src, $baseDir);
        if ($path === null) {
            $this->noteMissingRef($src, true);
            return $orig;
        }
        $code = self::utf8((string) $this->read($path));
        $code = str_ireplace(['</script', '<!--'], ['<\/script', '<\!--'], $code);
        $isModule = (bool) preg_match('/\btype\s*=\s*["\']?module/i', $attrs);
        $defer = (bool) preg_match('/\bdefer\b/i', $attrs) && !$isModule;
        if ($isModule && preg_match('/^\s*(?:import|export)\s.+\sfrom\s+[\'"]\.{0,2}\//m', $code)) {
            $this->warnings[] = 'Le module ES « ' . $src . ' » importe d’autres fichiers locaux : les imports relatifs ne sont pas regroupés (utilisez un bundler type Vite/esbuild avant le ZIP).';
        }
        $attrs = self::safeReplace('/\b(defer|async|integrity|crossorigin|nonce)\b(\s*=\s*(["\']).*?\3|\s*=\s*[^\s>]+)?/i', static fn(): string => '', $attrs);
        $attrs = trim((string) preg_replace('/\s+/', ' ', $attrs));
        $this->inlinedCount++;
        $tag = '<script' . ($attrs !== '' ? ' ' . $attrs : '') . ">\n" . $code . "\n</script>";
        if ($defer) {
            $this->deferred[] = $tag;
            return '';
        }
        return $tag;
    }

    private function inlineMediaTag(string $tag, string $baseDir): string
    {
        foreach (['src', 'data-src', 'poster', 'href', 'xlink:href'] as $a) {
            $v = $this->attr($tag, $a);
            if ($v === null || $v === '') {
                continue;
            }
            $p = $this->resolve($v, $baseDir);
            if ($p === null) {
                $this->noteMissingRef($v, $a === 'src');
                continue;
            }
            $uri = $this->dataUri($p);
            if ($uri !== null) {
                $tag = $this->setAttr($tag, $a, $uri);
            }
        }
        $srcset = $this->attr($tag, 'srcset');
        if ($srcset !== null) {
            $items = [];
            foreach (explode(',', $srcset) as $part) {
                $bits = preg_split('/\s+/', trim($part)) ?: [];
                $u = $bits[0] ?? '';
                $p = $u !== '' ? $this->resolve($u, $baseDir) : null;
                $uri = $p !== null ? $this->dataUri($p) : null;
                if ($uri !== null) {
                    $bits[0] = $uri;
                }
                $items[] = implode(' ', $bits);
            }
            $tag = $this->setAttr($tag, 'srcset', implode(', ', $items));
        }
        return $tag;
    }

    // ------------------------------------------------------------------- CSS

    private function processCss(string $css, string $baseDir, int $depth): string
    {
        if ($depth < 5 && $this->hasArchive) {
            $css = self::safeReplace(
                '~@import\s+(?:url\(\s*)?(["\']?)([^"\')\s;]+)\1\s*\)?\s*([^;]*);~i',
                function (array $m) use ($baseDir, $depth): string {
                    $p = $this->resolve($m[2], $baseDir);
                    if ($p === null || !preg_match('/\.css$/i', $p)) {
                        return $m[0];
                    }
                    $inner = $this->processCss(self::utf8((string) $this->read($p)), self::dir($p), $depth + 1);
                    $media = trim($m[3]);
                    $this->inlinedCount++;
                    return $media !== '' ? "@media {$media}{{$inner}}" : $inner;
                },
                $css
            );
        }

        // Sans archive ZIP, aucun chemin relatif CSS ne peut être inliné ; on évite de scanner inutilement de gros base64.
        if (!$this->hasArchive) {
            return $css;
        }

        // Parcours linéaire O(N) de url(...) pour éviter tout backtrack PCRE sur de grosses data: URI.
        $len = strlen($css);
        $pos = 0;
        $out = '';
        while ($pos < $len) {
            $u = stripos($css, 'url(', $pos);
            if ($u === false) {
                $out .= substr($css, $pos);
                break;
            }
            $out .= substr($css, $pos, $u - $pos);
            $i = $u + 4;
            while ($i < $len && ctype_space($css[$i])) {
                $i++;
            }
            $quote = '';
            if ($i < $len && ($css[$i] === '"' || $css[$i] === "'")) {
                $quote = $css[$i];
                $i++;
                $refStart = $i;
                while ($i < $len && $css[$i] !== $quote) {
                    if ($css[$i] === '\\' && $i + 1 < $len) {
                        $i += 2;
                        continue;
                    }
                    $i++;
                }
                $refEnd = $i;
                if ($i < $len) {
                    $i++;
                }
                while ($i < $len && ctype_space($css[$i])) {
                    $i++;
                }
                if ($i >= $len || $css[$i] !== ')') {
                    $out .= substr($css, $u, 4);
                    $pos = $u + 4;
                    continue;
                }
                $closeParen = $i;
            } else {
                $refStart = $i;
                $closeParen = strpos($css, ')', $i);
                if ($closeParen === false) {
                    $out .= substr($css, $u);
                    break;
                }
                $refEnd = $closeParen;
            }

            $origExpr = substr($css, $u, $closeParen - $u + 1);
            $ref = trim(substr($css, $refStart, $refEnd - $refStart));
            $pos = $closeParen + 1;

            if ($ref === '' || str_starts_with($ref, 'data:') || $ref[0] === '#') {
                $out .= $origExpr;
                continue;
            }
            $p = $this->resolve($ref, $baseDir);
            if ($p === null) {
                $this->noteMissingRef($ref, false);
                $out .= $origExpr;
                continue;
            }
            $uri = $this->dataUri($p);
            $out .= $uri !== null ? 'url(' . $uri . ')' : $origExpr;
        }
        return $out;
    }

    // ----------------------------------------------------------- Utilitaires

    private function noteMissingRef(string $ref, bool $markLocalHtmlWarning): void
    {
        $t = trim($ref);
        if ($t === '' || $t[0] === '#' || str_starts_with($t, '//') || preg_match('~^(?:[a-z][a-z0-9+.-]*:|about:|blob:|data:|javascript:|mailto:|tel:)~i', $t)) {
            return;
        }
        // Ignore les gabarits JS / Mustache non évalués (<img src="${url}"> / {{img}})
        if (str_contains($t, '${') || str_contains($t, '{{')) {
            return;
        }
        if ($this->hasArchive) {
            $this->warnUnresolved($t);
        } elseif ($markLocalHtmlWarning) {
            $this->hasLocalRefs = true;
        }
    }

    private function dataUri(string $path): ?string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!isset(self::MIME[$ext])) {
            return null;
        }
        if (isset($this->uri[$path])) {
            return $this->uri[$path];
        }
        $bin = $this->read($path);
        if ($bin === null) {
            return null;
        }
        if (strlen($bin) > self::MAX_FILE || $this->inlinedBytes + strlen($bin) > self::MAX_INLINED) {
            $this->warnings[] = 'Ressource trop volumineuse non incluse : ' . $path;
            return null;
        }
        $this->inlinedBytes += strlen($bin);
        $this->inlinedCount++;
        return $this->uri[$path] = 'data:' . self::MIME[$ext] . ';base64,' . base64_encode($bin);
    }

    private function read(string $path): ?string
    {
        $v = $this->files[$path] ?? null;
        if ($v === null) {
            return null;
        }
        if (is_string($v)) {
            return $v;
        }
        $c = $this->zip?->getFromIndex($v);
        return $c === false || $c === null ? null : $c;
    }

    private function resolve(string $ref, string $baseDir): ?string
    {
        if (!$this->hasArchive) {
            return null;
        }
        $ref = trim(html_entity_decode($ref, ENT_QUOTES | ENT_HTML5));
        if ($ref === '' || $ref[0] === '#' || str_starts_with($ref, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $ref)) {
            return null;
        }
        $ref = (string) (preg_split('/[?#]/', $ref, 2)[0] ?? '');
        $ref = rawurldecode(str_replace('\\', '/', $ref));
        $full = $ref !== '' && $ref[0] === '/' ? ltrim($ref, '/') : ($baseDir !== '' ? $baseDir . '/' : '') . $ref;
        $norm = self::normalize($full);
        if ($norm === null) {
            return null;
        }
        if (isset($this->files[$norm])) {
            return $norm;
        }
        return $this->lower[strtolower($norm)] ?? null;
    }

    private static function normalize(string $p): ?string
    {
        $out = [];
        foreach (explode('/', str_replace('\\', '/', $p)) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($out === []) {
                    return null;
                }
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }
        return $out === [] ? null : implode('/', $out);
    }

    private static function dir(string $p): string
    {
        $d = dirname($p);
        return $d === '.' ? '' : $d;
    }

    private function attr(string $tag, string $name): ?string
    {
        $q = preg_quote($name, '~');
        if (preg_match('~(?:^|[\s/])' . $q . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $m)) {
            return (string) ($m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? ''));
        }
        return null;
    }

    private function setAttr(string $tag, string $name, string $value): string
    {
        $q = preg_quote($name, '~');
        $esc = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        return self::safeReplace(
            '~((?:^|[\s/])' . $q . '\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i',
            static fn(array $m): string => $m[1] . '"' . $esc . '"',
            $tag,
            1
        );
    }

    private function warnUnresolved(string $ref): void
    {
        if (count($this->warnings) < 25) {
            $this->warnings[] = 'Ressource locale introuvable dans le projet : ' . $ref;
        }
    }

    private static function utf8(string $s): string
    {
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        } elseif (str_starts_with($s, "\xFF\xFE")) {
            $s = mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($s, "\xFE\xFF")) {
            $s = mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16BE');
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        }
        return $s;
    }
}
