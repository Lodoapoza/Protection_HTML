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
    /** @var list<string> */
    private array $warnings = [];
    /** @var array<string,string> cache data URI */
    private array $uri = [];
    private int $inlinedBytes = 0;
    private int $inlinedCount = 0;
    /** @var list<string> scripts classiques différés (déplacés en fin de body) */
    private array $deferred = [];

    /** @return array{html:string,warnings:list<string>,files:int,inlined:int} */
    public static function fromHtmlString(string $html): array
    {
        $b = new self();
        $html = self::utf8($html);
        $out = $b->processHtml($html, '');
        if (preg_match('~<(?:link[^>]+href|script[^>]+src|img[^>]+src)\s*=\s*["\'](?!https?:|//|data:|#)[^"\']+~i', $html)) {
            $b->warnings[] = 'Fichier HTML seul : les ressources locales référencées (CSS/JS/images) ne peuvent pas être incluses. Utilisez un ZIP pour un projet complet.';
        }
        return ['html' => $out, 'warnings' => array_values(array_unique($b->warnings)), 'files' => 1, 'inlined' => $b->inlinedCount];
    }

    /** @return array{html:string,warnings:list<string>,files:int,inlined:int} */
    public static function fromZipFile(string $path): array
    {
        $b = new self();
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
        $out = $b->processHtml($html, self::dir($index));
        $files = count($b->files);
        $zip->close();
        return ['html' => $out, 'warnings' => array_values(array_unique($b->warnings)), 'files' => $files, 'inlined' => $b->inlinedCount];
    }

    // ------------------------------------------------------------------ HTML

    private function processHtml(string $html, string $baseDir): string
    {
        $this->deferred = [];
        // Les scripts inline et commentaires sont isolés : ils ne doivent jamais être réécrits.
        $masked = [];
        $html = (string) preg_replace_callback('~<!--.*?-->|<script\b(?![^>]*\bsrc\s*=)[^>]*>.*?</script\s*>~is', static function (array $m) use (&$masked): string {
            $k = "\x00PB" . count($masked) . "\x00";
            $masked[$k] = $m[0];
            return $k;
        }, $html);
        $html = (string) preg_replace('~<base\b[^>]*>~i', '', $html);

        // Blocs <style> et attributs style="" (avant l'injection des scripts).
        $html = (string) preg_replace_callback('~(<style\b[^>]*>)(.*?)(</style>)~is',
            fn(array $m): string => $m[1] . $this->processCss($m[2], $baseDir, 0) . $m[3], $html);
        $html = (string) preg_replace_callback('~(\sstyle\s*=\s*)(["\'])(.*?)\2~is',
            fn(array $m): string => $m[1] . $m[2] . $this->processCss($m[3], $baseDir, 0) . $m[2], $html);

        // Médias : img, source, video, audio, track, embed, input, image(svg).
        $html = (string) preg_replace_callback('~<(img|source|video|audio|track|embed|input|image)\b[^>]*>~i',
            fn(array $m): string => $this->inlineMediaTag($m[0], $baseDir), $html);

        // <link>
        $html = (string) preg_replace_callback('~<link\b[^>]*>~i', fn(array $m): string => $this->processLink($m[0], $baseDir), $html);

        // <script src>
        $html = (string) preg_replace_callback('~<script\b([^>]*?)\bsrc\s*=\s*(["\'])(.*?)\2([^>]*)>\s*</script>~is',
            fn(array $m): string => $this->processScript($m[1] . ' ' . $m[4], $m[3], $baseDir, $m[0]), $html);

        if ($this->deferred !== []) {
            $tail = implode("\n", $this->deferred);
            $pos = strripos($html, '</body>');
            $html = $pos !== false ? substr($html, 0, $pos) . $tail . substr($html, $pos) : $html . $tail;
        }
        if (!preg_match('~<meta[^>]+charset~i', $html)) {
            $html = preg_match('~<head\b[^>]*>~i', $html)
                ? (string) preg_replace_callback('~<head\b[^>]*>~i', static fn(array $m): string => $m[0] . '<meta charset="utf-8">', $html, 1)
                : '<meta charset="utf-8">' . $html;
        }
        if (!preg_match('~<!doctype~i', strtr($html, $masked))) {
            $html = "<!DOCTYPE html>\n" . $html;
        }
        return strtr($html, $masked);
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
                $this->warnUnresolved($href);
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
            $this->warnUnresolved($src);
            return $orig;
        }
        $code = self::utf8((string) $this->read($path));
        $code = str_ireplace(['</script', '<!--'], ['<\/script', '<\!--'], $code);
        $isModule = (bool) preg_match('/\btype\s*=\s*["\']?module/i', $attrs);
        $defer = (bool) preg_match('/\bdefer\b/i', $attrs) && !$isModule;
        if ($isModule && preg_match('/^\s*(?:import|export)\s.+\sfrom\s+[\'"]\.{0,2}\//m', $code)) {
            $this->warnings[] = 'Le module ES « ' . $src . ' » importe d’autres fichiers locaux : les imports relatifs ne sont pas regroupés (utilisez un bundler type Vite/esbuild avant le ZIP).';
        }
        $attrs = (string) preg_replace('/\b(defer|async|integrity|crossorigin|nonce)\b(\s*=\s*(["\']).*?\3|\s*=\s*[^\s>]+)?/i', '', $attrs);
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
            if ($v === null) {
                continue;
            }
            $p = $this->resolve($v, $baseDir);
            if ($p === null) {
                if (!preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#)~i', $v) && $v !== '') {
                    $this->warnUnresolved($v);
                }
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
        if ($depth < 5) {
            $css = (string) preg_replace_callback(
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
        return (string) preg_replace_callback('~url\(\s*(["\']?)(.*?)\1\s*\)~is', function (array $m) use ($baseDir): string {
            $ref = trim($m[2]);
            if ($ref === '' || str_starts_with($ref, 'data:') || $ref[0] === '#') {
                return $m[0];
            }
            $p = $this->resolve($ref, $baseDir);
            if ($p === null) {
                if (!preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $ref)) {
                    $this->warnUnresolved($ref);
                }
                return $m[0];
            }
            $uri = $this->dataUri($p);
            // Sans guillemets : valide en <style> comme dans un attribut style="…" (base64 = pas de ")" ni de quote).
            return $uri !== null ? 'url(' . $uri . ')' : $m[0];
        }, $css);
    }

    // ----------------------------------------------------------- Utilitaires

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
        if (preg_match('~[\s/]' . $q . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $m)) {
            return (string) ($m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? ''));
        }
        return null;
    }

    private function setAttr(string $tag, string $name, string $value): string
    {
        $q = preg_quote($name, '~');
        $esc = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        return (string) preg_replace_callback(
            '~([\s/]' . $q . '\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i',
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
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        }
        return $s;
    }
}
