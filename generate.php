<?php
declare(strict_types=1);
/** Endpoint de génération (appelé en fetch par l'onglet 1). Retourne le HTML protégé en pièce jointe. */
require __DIR__ . '/src/bootstrap.php';

use PW\{Auth, Service, Settings};

Auth::secureHeaders();

function fail(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

@ini_set('memory_limit', '768M');
@set_time_limit(180);

if (!Auth::installed() || !Auth::check()) {
    fail(401, 'Session expirée : reconnectez-vous.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}
if (!Auth::verifyCsrf($_POST['csrf'] ?? null)) {
    fail(403, 'Jeton de sécurité invalide : rechargez la page.');
}
$f = $_FILES['project'] ?? null;
if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $code = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
    $msg = match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux pour la configuration PHP (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').',
        UPLOAD_ERR_NO_FILE => 'Sélectionnez un fichier .html ou une archive .zip.',
        default => 'Échec du transfert (code ' . $code . ').',
    };
    fail(422, $msg);
}
if (!is_uploaded_file((string) $f['tmp_name'])) {
    fail(400, 'Fichier invalide.');
}
$name = (string) $f['name'];
if (!preg_match('/\.(html?|zip)$/i', $name)) {
    fail(422, 'Format non pris en charge : utilisez .html, .htm ou .zip.');
}

$expiry = input_to_ts((string) ($_POST['expiry'] ?? ''));
if ($expiry === null) {
    fail(422, 'Date d’expiration invalide.');
}

$in = [
    'author' => $_POST['author'] ?? '', 'company' => $_POST['company'] ?? '', 'contact' => $_POST['contact'] ?? '',
    'product' => $_POST['product'] ?? '', 'client' => $_POST['client'] ?? '', 'lic_id' => $_POST['lic_id'] ?? '',
    'expiry' => $expiry, 'block_msg' => $_POST['block_msg'] ?? '', 'telemetry' => !empty($_POST['telemetry']),
    'prefix' => $_POST['prefix'] ?? '', 'tel_url' => app_base_url() . 'telemetry.php',
];

try {
    $r = Service::generate($in, (string) $f['tmp_name'], $name);
} catch (InvalidArgumentException $e) {
    fail(422, $e->getMessage());
} catch (Throwable $e) {
    error_log('[generate] ' . $e);
    fail(500, 'Erreur interne lors de la génération. Consultez le journal d’erreurs PHP.');
}

// Paramètres de l'éditeur mémorisés pour les prochaines générations.
Settings::setMany([
    'author' => mb_substr(trim((string) $in['author']), 0, 120),
    'company' => mb_substr(trim((string) $in['company']), 0, 120),
    'contact' => mb_substr(trim((string) $in['contact']), 0, 160),
]);

$info = json_encode([
    'lic' => $r['lic'], 'bytes' => $r['bytes'], 'exp' => $r['exp'], 'files' => $r['files'],
    'warnings' => array_slice($r['warnings'], 0, 12), 'filename' => $r['filename'],
], JSON_UNESCAPED_UNICODE);

header('Content-Type: text/html; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $r['filename'] . '"');
header('Content-Length: ' . strlen($r['html']));
header('X-PW-Info: ' . base64_encode((string) $info));
header('Access-Control-Expose-Headers: X-PW-Info');
echo $r['html'];
