<?php
declare(strict_types=1);
/** Tests unitaires sans framework. Usage : PW_DATA_DIR=/tmp/pwunit php tests/unit.php */
require __DIR__ . '/../src/bootstrap.php';

use PW\{Auth, Bundler, Keys, Lic, Originals, Totp, Watermark, Legal};

$fails = 0;
function t(bool $c, string $m): void { global $fails; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fails++; } }

// --- TOTP : vecteurs officiels RFC 6238 (SHA-1, secret ASCII "12345678901234567890"), 6 derniers chiffres
$s = Totp::b32enc('12345678901234567890');
t($s === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'base32 : encodage du secret RFC');
t(Totp::b32dec($s) === '12345678901234567890', 'base32 : aller-retour');
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
    t(Totp::code($s, $time) === $code, "TOTP RFC 6238 : T=$time -> $code");
}
t(Totp::verify($s, '287082', 0, 59) !== null, 'TOTP : code valide accepté');
t(Totp::verify($s, '287082', 0, 59 + 30) !== null, 'TOTP : tolérance +1 pas');
t(Totp::verify($s, '287082', 0, 59 + 120) === null, 'TOTP : code trop ancien refusé');
$step = Totp::verify($s, '287082', 0, 59);
t(Totp::verify($s, '287082', (int) $step, 59) === null, 'TOTP : rejeu du même code refusé');
t(Totp::verify($s, '12345', 0, 59) === null && Totp::verify($s, 'abcdef', 0, 59) === null, 'TOTP : formats invalides refusés');

Keys::generate();
$sealed = Totp::seal($s);
t(Totp::unseal($sealed) === $s && !str_contains($sealed, $s), 'TOTP : secret chiffré en base et déchiffrable');
t(Totp::unseal(substr($sealed, 0, -4) . 'AAAA') === null, 'TOTP : secret altéré rejeté (authentifié)');
$codes = Totp::newRecoveryCodes();
t(count($codes) === 10 && count(array_unique($codes)) === 10 && preg_match('/^[A-Z2-7]{5}-[A-Z2-7]{5}$/', $codes[0]) === 1, 'Secours : 10 codes uniques bien formés');
t(Totp::hashRecovery($codes[0]) === Totp::hashRecovery(strtolower(str_replace('-', ' ', $codes[0]))), 'Secours : tolérant à la casse / séparateurs');

// --- Clés de renouvellement
$k = Keys::load();
$exp = time() + 1000;
$key = Lic::renewalKey('LIC-2026-AAAA-1111', $exp, 'MOG', $k['sk']);
t(Lic::verifyRenewalKey($key, 'LIC-2026-AAAA-1111', $k['pk']) === $exp, 'Renouvellement : clé valide vérifiée');
t(Lic::verifyRenewalKey($key, 'LIC-2026-AAAA-2222', $k['pk']) === null, 'Renouvellement : refusée pour une autre licence');
$parts = explode('-', $key); $parts[2] = (string) ($exp + 99999);
t(Lic::verifyRenewalKey(implode('-', $parts), 'LIC-2026-AAAA-1111', $k['pk']) === null, 'Renouvellement : date modifiée -> signature invalide');
t(strlen($key) < 140, 'Renouvellement : clé courte (' . strlen($key) . ' car.)');

// --- Filigrane
$zw = Watermark::zw('LIC-2026-AAAA-1111');
t(Watermark::decodeAll("texte $zw suite") === ['LIC-2026-AAAA-1111'], 'Filigrane : encodage/décodage Unicode invisible');
t(Watermark::decodeAll("a {$zw}{$zw} b") === ['LIC-2026-AAAA-1111', 'LIC-2026-AAAA-1111'], 'Filigrane : marques accolées lues séquentiellement');
t(!preg_match('/[^\x{200B}\x{200C}]/u', $zw), 'Filigrane : uniquement des caractères invisibles');
$html = Watermark::injectPlain('<html><head><title>T</title></head><body><p>Un paragraphe assez long pour recevoir une marque invisible ici.</p></body></html>', 'LIC-2026-AAAA-1111', $k['secret']);
t(count(Watermark::decodeAll($html)) >= 2 && str_contains($html, '--wm-id') && str_contains($html, 'FALLBACK_KEY_HEX'), 'Filigrane : titre + texte + CSS + piège injectés');

// --- Non-régression : aucune marque dans le code (bug <\/option> dans un gabarit JS)
$proj = "<!DOCTYPE html><html><head><title>P</title><style>.a{color:red}</style></head><body><h1>Un titre assez long pour recevoir une marque</h1>"
    . "<script>const t = `<optgroup>\${a}<option>un texte assez long pour etre eligible ici</option></optgroup> <span>texte assez long pour etre eligible</span>`;\n"
    . "if (a < b && c > d) { x = '</div> et un texte tres long qui ressemble a du contenu eligible'; }</script>"
    . "<!-- un commentaire assez long pour etre eligible au tatouage unicode --><p>Un paragraphe de texte assez long pour recevoir une marque.</p></body></html>";
$w = Watermark::injectPlain($proj, 'LIC-2026-AAAA-1111', $k['secret']);
preg_match_all('~<script\b[^>]*>.*?</script>~is', $w, $sb);
$bad = 0; foreach ($sb[0] as $blk) { if (preg_match('/[\x{200B}\x{200C}]/u', $blk)) { $bad++; } }
t($bad === 0, 'Filigrane : aucune marque invisible dans les <script> (régression gabarits JS)');
t(str_contains($w, "const t = `<optgroup>\${a}<option>un texte assez long pour etre eligible ici</option></optgroup> <span>texte assez long pour etre eligible</span>`;\nif (a < b && c > d) { x = '</div> et un texte tres long qui ressemble a du contenu eligible'; }"), 'Filigrane : code JS restitué à l’identique');
t(str_contains($w, '<!-- un commentaire assez long pour etre eligible au tatouage unicode -->'), 'Filigrane : commentaires originaux inchangés');
t(count(Watermark::decodeAll($w)) >= 2, 'Filigrane : marques tout de même présentes dans le titre / le texte');
t(str_contains($w, 'addEventListener("contextmenu"') && strpos($w, 'contextmenu') < strpos($w, '<h1>'), 'Anti-copie : garde clic droit injecté en tête');
$b = Bundler::fromHtmlString('<html><head></head><body><script>var s="</body> et <link rel=\'stylesheet\' href=\'a.css\'>";</script><p>x</p></body></html>');
t(str_contains($b['html'], 'var s="</body> et <link rel=\'stylesheet\' href=\'a.css\'>";'), 'Bundler : balises dans une chaîne JS jamais réécrites');

// --- Texte juridique : bloc exact, anti-injection de commentaire
$legal = Legal::block('Mogoya --> Bulletin', 'Prénom Nom - Glocal INNOV', 'LIC-1', "a@b.c\n--><script>", 2026);
t(str_contains($legal, 'LOGICIEL PROTEGE - "Mogoya - Bulletin" (c) 2026 Prénom Nom - Glocal INNOV'), 'Légal : variables injectées');
t(substr_count($legal, '-->') === 1 && !str_contains($legal, '<script>'), 'Légal : impossible de fermer le commentaire HTML');
t(str_contains($legal, 'Accord de Bangui/OAPI - Annexe VII') && str_contains($legal, 'Licence interne : LIC-1'), 'Légal : texte juridique complet');

// --- Bundler : zip-slip & robustesse
$zp = sys_get_temp_dir() . '/pw_slip.zip'; @unlink($zp);
$z = new ZipArchive(); $z->open($zp, ZipArchive::CREATE);
$z->addFromString('index.html', '<html><head><link rel="stylesheet" href="../../etc/passwd"><link rel="stylesheet" href="/a.css"></head><body><img src="img/../../secret.png"></body></html>');
$z->addFromString('a.css', 'body{background:url(../outside.png)}');
$z->addFromString('../evil.txt', 'x');
$z->close();
$r = Bundler::fromZipFile($zp);
t(!str_contains($r['html'], 'root:') && str_contains($r['html'], 'background'), 'Bundler : chemins ../ hors du projet ignorés, CSS absolu résolu');
t(count($r['warnings']) >= 1, 'Bundler : ressources introuvables signalées');
$bad = sys_get_temp_dir() . '/pw_bad.zip'; file_put_contents($bad, 'pas un zip');
try { Bundler::fromZipFile($bad); t(false, 'Bundler : zip corrompu rejeté'); } catch (InvalidArgumentException) { t(true, 'Bundler : zip corrompu rejeté proprement'); }
$z = new ZipArchive(); @unlink($zp); $z->open($zp, ZipArchive::CREATE); $z->addFromString('lisez.txt', 'rien'); $z->close();
try { Bundler::fromZipFile($zp); t(false, 'Bundler : zip sans HTML rejeté'); } catch (InvalidArgumentException) { t(true, 'Bundler : zip sans HTML rejeté proprement'); }
$one = Bundler::fromHtmlString("<p>é</p>\xE9");
t(mb_check_encoding($one['html'], 'UTF-8'), 'Bundler : HTML Windows-1252 converti en UTF-8');

// --- Régression : gros HTML (> 1.5 Mo) avec gros <script>, gros <svg> et data: URI ne doit jamais être vidé
$bigJs = str_repeat("var item = \"donnees application\";\n", 45000); // ~1.48 Mo
$bigSvg = '<svg viewBox="0 0 100 100">' . str_repeat('<path d="M0 0 L10 10"/>', 12000) . '</svg>';
$bigCss = 'body{background:url("data:image/png;base64,' . str_repeat('ABCD', 30000) . '")}';
$bigHtml = "<!DOCTYPE html><html><head><title>BigApp</title><style>{$bigCss}</style></head><body><h1>Application</h1><p>Paragraphe suffisamment long pour le tatouage invisible sans casser.</p>{$bigSvg}<script>{$bigJs}</script></body></html>";
$bigBundled = Bundler::fromHtmlString($bigHtml);
t(strlen($bigBundled['html']) > strlen($bigHtml) - 100 && $bigBundled['warnings'] === [], 'Bundler : gros HTML (>1.5 Mo) préservé intégralement sans avertissement ZIP');
$bigWatermarked = Watermark::injectPlain($bigBundled['html'], 'LIC-2026-BIG1-0001', 'secret');
t(strlen($bigWatermarked) > strlen($bigBundled['html']), 'Watermark : gros HTML + gros SVG préservé intégralement');

// --- Régression : HTML autonome avec chaînes JS <img src>, favicon, blob: et CDN ne doit pas réclamer de ZIP
$selfHtml = '<!DOCTYPE html><html><head><title>Self</title><link rel="icon" href="favicon.ico"><script src="https://cdn.example.test/lib.js"></script></head><body><img src="blob:https://example.test/1"><script>const tpl = `<img src="local.png"><link rel="stylesheet" href="a.css">`;</script></body></html>';
$selfBundled = Bundler::fromHtmlString($selfHtml);
t($selfBundled['warnings'] === [], 'Bundler : HTML autonome sans ressources externes locales ne déclenche pas l’alerte ZIP');

// --- Régression : HTML avec vraie ressource locale manquante signale bien l'avertissement une fois
$missingLocal = Bundler::fromHtmlString('<!DOCTYPE html><html><head><link rel="stylesheet" href="styles/app.css"></head><body></body></html>');
t(count($missingLocal['warnings']) === 1, 'Bundler : HTML avec CSS local séparé signale un avertissement clair');

// --- Limitation progressive par IP : 5 échecs -> 15 min, +3 -> 1 h, +1 -> 5 h
$ipA = '203.0.113.10';
$ipB = '203.0.113.20';
$t0 = 1_800_000_000;
Auth::clearLock($ipA);
Auth::clearLock($ipB);
for ($i = 0; $i < 4; $i++) {
    Auth::recordFail($t0 + $i, $ipA, false);
}
t(!Auth::locked($t0 + 4, $ipA), 'Auth IP : 4 échecs ne verrouillent pas encore');
Auth::recordFail($t0 + 5, $ipA, false);
t(Auth::lockRemaining($t0 + 5, $ipA) === 900, 'Auth IP : 5e échec -> blocage 15 min (900 s)');
t(!Auth::locked($t0 + 5, $ipB), 'Auth IP : une autre IP reste libre');

$t1 = $t0 + 5 + 900; // fin des 15 min
t(!Auth::locked($t1, $ipA), 'Auth IP : débloqué après 15 min');
Auth::recordFail($t1 + 1, $ipA, false);
Auth::recordFail($t1 + 2, $ipA, false);
t(!Auth::locked($t1 + 2, $ipA), 'Auth IP : 2 nouveaux échecs après palier 1 ne verrouillent pas encore');
Auth::recordFail($t1 + 3, $ipA, false);
t(Auth::lockRemaining($t1 + 3, $ipA) === 3600, 'Auth IP : 3e échec suivant -> blocage 1 h (3600 s)');

$t2 = $t1 + 3 + 3600; // fin de l'heure
Auth::recordFail($t2 + 1, $ipA, false);
t(Auth::lockRemaining($t2 + 1, $ipA) === 18000, 'Auth IP : 1 échec suivant -> blocage 5 h (18000 s)');

$t3 = $t2 + 1 + 18000; // fin des 5 h
Auth::recordFail($t3 + 1, $ipA, false);
t(Auth::lockRemaining($t3 + 1, $ipA) === 18000, 'Auth IP : récidive suivante -> maintenu à 5 h (18000 s)');

Auth::clearLock($ipA);
t(Auth::lockRemaining($t3 + 1, $ipA) === 0, 'Auth IP : succès réinitialise le compteur');

// --- Archivage des fichiers originaux dans "Fichiers Originaux/<Entreprise>/"
$origBase = sys_get_temp_dir() . '/pwunit_orig_' . bin2hex(random_bytes(4));
putenv('PW_ORIGINALS_DIR=' . $origBase);
$src1 = sys_get_temp_dir() . '/pw_orig_src1.html';
$src2 = sys_get_temp_dir() . '/pw_orig_src2.html';
file_put_contents($src1, '<!doctype html><html><body><h1>Original 1</h1></body></html>');
file_put_contents($src2, '<!doctype html><html><body><h1>Original 2</h1></body></html>');

$r1 = PW\Service::generate([
    'product' => 'Prod A', 'client' => 'Entreprise Alpha / Mali',
    'expiry' => time() + 86400, 'telemetry' => false,
], $src1, 'app.html');
$r2 = PW\Service::generate([
    'product' => 'Prod B', 'client' => 'Entreprise Alpha / Mali',
    'expiry' => time() + 86400, 'telemetry' => false,
], $src2, 'app.html');

$row1 = PW\Db::one('SELECT original_path FROM licenses WHERE lic_id = ?', [$r1['lic']]);
$row2 = PW\Db::one('SELECT original_path FROM licenses WHERE lic_id = ?', [$r2['lic']]);
$p1 = (string) ($row1['original_path'] ?? '');
$p2 = (string) ($row2['original_path'] ?? '');
$compDir = $origBase . '/Entreprise Alpha - Mali';

t(is_file($origBase . '/.htaccess') && str_contains((string) file_get_contents($origBase . '/.htaccess'), 'Deny from all'), 'Originaux : .htaccess bloque l’accès HTTP');
t($p1 !== '' && $p2 !== '' && $p1 !== $p2, 'Originaux : deux fichiers pour la même entreprise ont des chemins distincts');
t(Originals::exists($p1) && Originals::exists($p2) && is_dir($compDir), 'Originaux : fichiers archivés dans le sous-dossier entreprise');
t(file_get_contents((string) Originals::resolve($p1)) === file_get_contents($src1), 'Originaux : contenu conservé à l’identique');
t(Originals::resolve('../etc/passwd') === null && !Originals::delete('../../x'), 'Originaux : traversal bloqué');

t(Originals::delete($p1) && !Originals::exists($p1) && is_dir($compDir), 'Originaux : suppression du 1er fichier conserve le dossier client (non vide)');
t(Originals::delete($p2) && !Originals::exists($p2) && !is_dir($compDir), 'Originaux : suppression du dernier fichier supprime aussi le dossier client vide');
@unlink($src1); @unlink($src2); @unlink($origBase . '/.htaccess'); @rmdir($origBase);

echo $fails === 0 ? "\nTOUS LES TESTS UNITAIRES PASSENT\n" : "\n$fails ÉCHEC(S)\n";
exit($fails ? 1 : 0);
