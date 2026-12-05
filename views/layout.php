<?php
defined('PW_APP') or exit;
/** @var string $tab @var string $title @var string $content @var string $csrf @var array $flash */
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#0b1320">
<meta name="robots" content="noindex,nofollow">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Protection HTML">
<link rel="manifest" href="manifest.webmanifest">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="stylesheet" href="assets/app.css">
<title><?= h($title) ?> — Protection HTML</title>
</head>
<body>
<header class="top">
  <div class="brand"><img src="assets/icons/icon-192.png" alt="" width="32" height="32"><span>Protection HTML <small>avec licence</small></span></div>
  <div class="top-actions">
    <a class="btn ghost" href="security.php"<?= $tab === 'security' ? ' aria-current="page"' : '' ?>>Sécurité</a>
    <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="btn ghost" type="submit">Déconnexion</button></form>
  </div>
</header>
<nav class="tabs" aria-label="Sections">
  <?php foreach (TABS as $key => [$label]): ?>
    <a href="index.php?tab=<?= h($key) ?>" class="<?= $key === $tab ? 'active' : '' ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
  <?php endforeach; ?>
</nav>
<main class="wrap">
  <h1><?= h($title) ?></h1>
  <?php foreach ($flash as $f): ?>
    <div class="flash <?= $f['t'] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= h($f['m']) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
<div id="offline-bar" class="offline" hidden>Hors-ligne : la génération nécessite une connexion au serveur.</div>
<script src="assets/app.js" defer></script>
</body>
</html>
