<?php
declare(strict_types=1);
/** Téléchargement authentifié d'un fichier original archivé. */
require __DIR__ . '/src/bootstrap.php';

use PW\{Auth, Db, Lic, Originals};

Auth::secureHeaders();
Auth::require();

$id = Lic::normalizeId((string) ($_GET['lic_id'] ?? ''));
$row = $id !== '' ? Db::one('SELECT original_path, source_name FROM licenses WHERE lic_id = ?', [$id]) : null;
$full = $row !== null ? Originals::resolve((string) ($row['original_path'] ?? '')) : null;

if ($full === null || !is_file($full)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Fichier original introuvable.');
}

$dlName = basename($full);
$dlName = (string) preg_replace('/["\r\n\\\\\x00-\x1F\x7F]+/', '_', $dlName);
if ($dlName === '') {
    $dlName = $id . '.bin';
}

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $dlName . '"');
header('Content-Length: ' . (string) filesize($full));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
readfile($full);
