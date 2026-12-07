<?php
declare(strict_types=1);

namespace PW;

defined('PW_APP') or exit;

/** Archivage et suppression sécurisés des fichiers originaux téléversés. */
final class Originals
{
    public static function baseDir(): string
    {
        $d = rtrim((string) (cfg('ORIGINALS_DIR') ?: APP_ROOT . '/Fichiers Originaux'), '/\\');
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            throw new \RuntimeException('Impossible de créer le dossier des fichiers originaux : ' . $d);
        }
        $ht = $d . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents(
                $ht,
                "Options -Indexes\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
            );
        }
        return $d;
    }

    public static function safeSegment(string $name, string $fallback): string
    {
        $s = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '-', $name);
        $s = (string) preg_replace('/\s+/u', ' ', $s);
        $s = trim($s, " .\t\n\r\0\x0B");
        if ($s === '' || $s === '.' || $s === '..') {
            return $fallback;
        }
        return mb_substr($s, 0, 120);
    }

    public static function save(string $srcPath, string $companyName, string $licId, string $origName): string
    {
        $base = self::baseDir();
        $companyDir = self::safeSegment($companyName, 'client');
        $fileSafe = self::safeSegment(basename($origName), 'source.html');
        $licSafe = self::safeSegment($licId, 'LIC');
        $rel = $companyDir . '/' . $licSafe . '_' . $fileSafe;
        $dirPath = $base . '/' . $companyDir;
        if (!is_dir($dirPath) && !@mkdir($dirPath, 0750, true) && !is_dir($dirPath)) {
            throw new \RuntimeException('Impossible de créer le dossier client : ' . $dirPath);
        }
        $dest = $base . '/' . $rel;
        if (!@copy($srcPath, $dest)) {
            throw new \RuntimeException('Impossible d’archiver le fichier original.');
        }
        @chmod($dest, 0640);
        return $rel;
    }

    public static function resolve(string $relPath): ?string
    {
        $relPath = str_replace('\\', '/', trim($relPath, "/\\ \t\n\r"));
        if ($relPath === '' || str_contains($relPath, "\0")) {
            return null;
        }
        $parts = explode('/', $relPath);
        if (count($parts) !== 2) {
            return null;
        }
        foreach ($parts as $p) {
            if ($p === '' || $p === '.' || $p === '..' || $p === '.htaccess') {
                return null;
            }
        }
        $base = realpath(self::baseDir());
        if ($base === false) {
            return null;
        }
        $full = $base . DIRECTORY_SEPARATOR . $parts[0] . DIRECTORY_SEPARATOR . $parts[1];
        if (!is_file($full)) {
            return null;
        }
        $parentReal = realpath(dirname($full));
        if ($parentReal === false || !str_starts_with($parentReal, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $full;
    }

    public static function exists(string $relPath): bool
    {
        return self::resolve($relPath) !== null;
    }

    public static function delete(string $relPath): bool
    {
        $full = self::resolve($relPath);
        if ($full === null) {
            return false;
        }
        $base = realpath(self::baseDir());
        $parent = realpath(dirname($full));
        $ok = @unlink($full);
        if ($ok && $base !== false && $parent !== false && str_starts_with($parent, $base . DIRECTORY_SEPARATOR)) {
            $items = @scandir($parent);
            if ($items !== false && count(array_diff($items, ['.', '..'])) === 0) {
                @rmdir($parent);
            }
        }
        return $ok;
    }
}
