<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

use PW\Auth;

Auth::secureHeaders();
if (!Auth::installed()) {
    header('Location: setup.php');
    exit;
}
if (Auth::check()) {
    header('Location: index.php');
    exit;
}
$error = '';
$step2 = Auth::pending2fa();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf'] ?? null)) {
        $error = 'Session expirée, réessayez.';
    } elseif (Auth::locked()) {
        $error = 'Trop de tentatives. Réessayez dans 15 minutes.';
    } elseif (isset($_POST['cancel'])) {
        Auth::logout();
        header('Location: login.php');
        exit;
    } elseif ($step2) {
        if (Auth::attempt2fa((string) ($_POST['code'] ?? ''))) {
            header('Location: index.php');
            exit;
        }
        $error = Auth::pending2fa() ? 'Code incorrect ou déjà utilisé.' : 'Délai dépassé, recommencez.';
        $step2 = Auth::pending2fa();
    } else {
        $r = Auth::attempt((string) ($_POST['password'] ?? ''));
        if ($r === 'ok') {
            header('Location: index.php');
            exit;
        }
        if ($r === '2fa') {
            $step2 = true;
        } else {
            $error = 'Mot de passe incorrect.';
        }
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
  <div class="auth-pill">Console sécurisée</div>
  <h1>Protection HTML</h1>
  <?php if (isset($_GET['idle']) && $error === ''): ?><div class="flash warn" role="status">Session verrouillée après 5 minutes d’inactivité.</div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="flash err" role="alert"><?= h($error) ?></div><?php endif; ?>
  <?php if ($step2): ?>
  <p class="muted">Double authentification : saisissez le code à 6 chiffres de votre application, ou un code de secours.</p>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label>Code de vérification
      <input name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="14" placeholder="000000"></label>
    <button class="btn primary" type="submit">Valider</button>
    <button class="btn" type="submit" name="cancel" value="1" formnovalidate>Annuler</button>
  </form>
  <?php else: ?>
  <p class="muted">Accès administrateur</p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label>Mot de passe
      <input type="password" name="password" required autofocus autocomplete="current-password" placeholder="••••••••••••"></label>
    <button class="btn primary" type="submit">Se connecter</button>
  </form>
  <?php endif; ?>
</main>
<script src="assets/app.js" defer></script>
</body></html>
