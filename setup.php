<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

use PW\{Auth, Keys, Settings};

Auth::secureHeaders();

$resetFlag = data_dir() . '/reset-admin.flag';
$resetMode = Auth::installed() && is_file($resetFlag);
if (Auth::installed() && !$resetMode) {
    header('Location: login.php');
    exit;
}

$checks = [
    'PHP ≥ 8.1' => PHP_VERSION_ID >= 80100,
    'ext-sodium (Ed25519, secretbox)' => extension_loaded('sodium'),
    'ext-zip (import des projets)' => extension_loaded('zip'),
    'ext-pdo_sqlite (registre)' => extension_loaded('pdo_sqlite'),
    'ext-mbstring' => extension_loaded('mbstring'),
    'ext-zlib (compression)' => function_exists('gzdeflate'),
];
$dirOk = true;
try {
    data_dir();
} catch (Throwable $e) {
    $dirOk = false;
}
$checks['Dossier de données inscriptible'] = $dirOk;
$ready = !in_array(false, $checks, true);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    Auth::start();
    $pw = (string) ($_POST['password'] ?? '');
    if (!Auth::verifyCsrf($_POST['csrf'] ?? null)) {
        $error = 'Session expirée, rechargez la page.';
    } elseif (mb_strlen($pw) < Auth::MIN_PASSWORD) {
        $error = 'Mot de passe trop court : ' . Auth::MIN_PASSWORD . ' caractères minimum.';
    } elseif (!hash_equals($pw, (string) ($_POST['password2'] ?? ''))) {
        $error = 'Les deux mots de passe ne correspondent pas.';
    } else {
        Keys::generate();
        if ($resetMode) {
            Settings::setMany(['totp_enabled' => '0', 'totp_secret' => '', 'recovery_codes' => '[]', 'totp_last_step' => '0']);
            @unlink($resetFlag);
        }
        Auth::setPassword($pw);
        Auth::attempt($pw);
        header('Location: index.php');
        exit;
    }
}
$csrf = Auth::csrf();
?><!DOCTYPE html>
<html lang="fr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#ffffff"><meta name="robots" content="noindex,nofollow">
<link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<script src="assets/theme.js"></script><link rel="stylesheet" href="assets/app.css"><title>Protection HTML — Glocal INNOV</title></head>
<body class="auth">
<main class="card narrow">
  <span class="logo-frame"><img class="logo" src="assets/logo.png" alt="Glocal INNOV" width="160" height="52"></span>
  <div class="auth-pill"><?= $resetMode ? 'Récupération' : 'Premier démarrage' ?></div>
  <h1><?= $resetMode ? 'Réinitialisation du mot de passe' : 'Installation' ?></h1>
  <p class="muted"><?= $resetMode ? 'Choisissez un nouveau mot de passe (la 2FA sera désactivée).' : 'Créez votre mot de passe administrateur.' ?></p>
  <ul class="checks">
    <?php foreach ($checks as $label => $okc): ?>
      <li class="<?= $okc ? 'ok' : 'ko' ?>"><?= $okc ? '✔' : '✘' ?> <?= h($label) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($error !== ''): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <?php if ($ready): ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label>Mot de passe (12 caractères min.)
      <input type="password" name="password" required minlength="<?= Auth::MIN_PASSWORD ?>" autocomplete="new-password"></label>
    <label>Confirmation
      <input type="password" name="password2" required minlength="<?= Auth::MIN_PASSWORD ?>" autocomplete="new-password"></label>
    <button class="btn primary" type="submit"><?= $resetMode ? 'Réinitialiser' : 'Installer' ?></button>
  </form>
  <?php else: ?>
  <div class="flash err">Corrigez les points en rouge (PHP → « Sélecteur de version PHP » de cPanel) puis rechargez.</div>
  <?php endif; ?>
</main>
</body></html>
