<?php
declare(strict_types=1);
/**
 * Génère des fichiers protégés de test dans le dossier passé en argument.
 * Usage : PW_DATA_DIR=/tmp/pwdata php tests/build_fixture.php /tmp/out [telemetry_url]
 */
require __DIR__ . '/../src/bootstrap.php';

use PW\{Db, Keys, Lic, Service, Settings};

$out = $argv[1] ?? sys_get_temp_dir() . '/pw_out';
$telUrl = $argv[2] ?? '';
@mkdir($out, 0777, true);

Keys::generate();
Db::pdo();
Settings::set('admin_hash', password_hash('x', PASSWORD_DEFAULT));

// --- projet ZIP d'exemple
$zipPath = $out . '/sample.zip';
@unlink($zipPath);
$z = new ZipArchive();
$z->open($zipPath, ZipArchive::CREATE);
$img = imagecreatetruecolor(40, 30);
imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
ob_start(); imagepng($img); $png = ob_get_clean();
$z->addFromString('site/index.html', <<<'HTML'
<!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><title>Mogoya Bulletin</title>
<link rel="stylesheet" href="css/main.css">
<link rel="icon" href="img/logo.png">
<link rel="manifest" href="manifest.json">
<script src="js/app.js" defer></script>
</head><body>
<h1 id="hello">Bonjour depuis le projet protégé</h1>
<p>Ceci est un paragraphe suffisamment long pour recevoir un filigrane invisible dans le texte.</p>
<p>Un second paragraphe avec encore assez de texte pour être éligible au tatouage Unicode.</p>
<img id="logo" src="img/logo.png" alt="logo">
<div id="bgbox" style="background-image:url('img/logo.png');width:40px;height:30px"></div>
<script>window.inlineRan = true; document.title += ' ✓';
const tpl = `<optgroup label="x">${'a'}<option>un texte assez long pour etre eligible au tatouage unicode</option></optgroup>
  <span class="badge">${'b'}</span> encore un texte assez long pour etre eligible au tatouage ici`;
window.tplOK = tpl.length > 50 && !/[\u200B\u200C]/.test(tpl);
const re = /<!--x-->/; window.reOK = re.test('<!--x-->');</script>
<template id="t1"><p>Un modele de texte assez long pour etre eligible au tatouage unicode</p></template>
</body></html>
HTML);
$z->addFromString('site/css/main.css', "@import url('theme.css');\nbody{font-family:Fontx,sans-serif}\n#hello{color:rgb(1,2,3)}\n@font-face{font-family:Fontx;src:url('../fonts/x.woff2') format('woff2')}\n.logo{background:url(../img/logo.png)}");
$z->addFromString('site/css/theme.css', "body{background:rgb(10,20,30)}");
$z->addFromString('site/js/app.js', "window.deferRan = !!document.getElementById('hello'); document.getElementById('hello').setAttribute('data-js','ok'); /* </script> piège */");
$z->addFromString('site/img/logo.png', $png);
$z->addFromString('site/fonts/x.woff2', str_repeat("\x00\x01", 64));
$z->addFromString('site/manifest.json', '{}');
$z->addFromString('site/autre.html', '<html></html>');
$z->close();

$base = [
    'author' => 'Lodo Test', 'company' => 'Glocal INNOV', 'contact' => 'legal@example.test / +223 00 00 00 00',
    'product' => 'Mogoya Bulletin', 'client' => 'École Test', 'block_msg' => "Licence expirée.\nContactez Glocal INNOV.",
    'telemetry' => $telUrl !== '', 'tel_url' => $telUrl,
];

$res = [];
foreach (['valid' => time() + 86400 * 90, 'expired' => time() + 3] as $name => $exp) {
    $r = Service::generate($base + ['lic_id' => $name === 'valid' ? 'LIC-2026-AAAA-1111' : 'LIC-2026-BBBB-2222', 'expiry' => $exp], $zipPath, 'sample.zip');
    file_put_contents("$out/$name.html", $r['html']);
    $res[$name] = ['lic' => $r['lic'], 'bytes' => $r['bytes'], 'warnings' => $r['warnings'], 'exp' => $r['exp']];
}
// ajuste l'expiration réelle de "expired" : le jeton signé expire dans 3 s (test réel d'horloge)
// clés de renouvellement
$k = Keys::load();
$renewExp = time() + 86400 * 365;
$res['renewal_for_expired'] = Service::renew('LIC-2026-BBBB-2222', $renewExp)['key'];
$res['renewal_wrong_licence'] = Lic::renewalKey('LIC-2026-AAAA-1111', $renewExp, 'MOG', $k['sk']);
$res['renewal_past'] = Lic::renewalKey('LIC-2026-BBBB-2222', time() - 100, 'MOG', $k['sk']);

// fichier falsifié : on change la date d'expiration dans le jeton sans pouvoir re-signer
$html = file_get_contents("$out/valid.html");
preg_match('~id="pw-tok">(.*?)</script>~s', $html, $m);
$tok = json_decode($m[1], true);
$claims = json_decode(base64_decode($tok['p']), true);
$claims['exp'] += 86400 * 3650;
$tok['p'] = base64_encode(json_encode($claims));
file_put_contents("$out/tampered.html", str_replace($m[1], json_encode($tok), $html));

file_put_contents("$out/meta.json", json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
