<?php
defined('PW_APP') or exit;
/** @var string $tab @var string $title @var string $content @var string $csrf @var array $flash */
$icons = ['generate' => 'gen', 'renew' => 'renew', 'registry' => 'reg', 'telemetry' => 'tel'];
$eyebrows = [
    'generate' => 'Atelier de scellement',
    'renew' => 'Gestion des licences',
    'registry' => 'Traçabilité & audit',
    'telemetry' => 'Supervision en ligne',
    'security' => 'Administration',
];
$subtitles = [
    'generate' => 'Chiffrez, filigranez et horodatez une application web autonome en un fichier local.',
    'renew' => 'Émettez des clés d’activation signées Ed25519 utilisables hors-ligne.',
    'registry' => 'Consultez les licences délivrées, révoquez à distance ou identifiez l’origine d’une fuite.',
    'telemetry' => 'Surveillez les ouvertures, détectez les anomalies multi-appareils et configurez vos alertes.',
    'security' => 'Protégez l’accès administrateur par mot de passe fort et double authentification TOTP.',
];
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<meta name="robots" content="noindex,nofollow">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Protection HTML">
<link rel="manifest" href="manifest.webmanifest">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<script src="assets/theme.js"></script>
<link rel="stylesheet" href="assets/app.css">
<title>Protection HTML — Glocal INNOV</title>
</head>
<body data-idle="<?= (int) PW\Auth::idle() ?>">
<svg class="sprite" aria-hidden="true" focusable="false">
  <symbol id="i-gen" viewBox="0 0 24 24"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 16l.7 1.8L21.5 18.5l-1.8.7L19 21l-.7-1.8-1.8-.7 1.8-.7z"/></symbol>
  <symbol id="i-renew" viewBox="0 0 24 24"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></symbol>
  <symbol id="i-reg" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2.5"/><path d="M3 10h18M9 4v16"/></symbol>
  <symbol id="i-tel" viewBox="0 0 24 24"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></symbol>
  <symbol id="i-sec" viewBox="0 0 24 24"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/></symbol>
  <symbol id="i-out" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/></symbol>
  <symbol id="i-moon" viewBox="0 0 24 24"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></symbol>
  <symbol id="i-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></symbol>
  <symbol id="i-up" viewBox="0 0 24 24"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></symbol>
  <symbol id="i-empty" viewBox="0 0 24 24"><path d="M4 7l2-3h12l2 3v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/><path d="M4 7h16M9 12h6"/></symbol>
  <symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.35-4.35"/></symbol>
</svg>
<div class="shell">
  <aside class="side">
    <a class="brand" href="index.php" aria-label="Protection HTML">
      <span class="brand-logo-wrap"><img src="assets/logo.png" alt="Glocal INNOV" width="124" height="40"></span>
      <span class="brand-ver">v<?= h(PW_VERSION) ?></span>
    </a>
    <p class="nav-section">Protection</p>
    <nav class="nav" aria-label="Sections">
      <?php foreach (TABS as $key => [$label]): ?>
        <a href="index.php?tab=<?= h($key) ?>" class="<?= $key === $tab ? 'active' : '' ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>>
          <svg class="ic" aria-hidden="true"><use href="#i-<?= h($icons[$key]) ?>"/></svg><span><?= h($label) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <div class="side-actions">
      <button type="button" class="nav-item" id="theme-toggle" aria-label="Changer de thème" title="Thème clair / sombre"><svg class="ic" aria-hidden="true"><use href="#i-moon"/></svg><span class="lbl">Thème</span></button>
      <a class="nav-item<?= $tab === 'security' ? ' active' : '' ?>" href="security.php" title="Sécurité"<?= $tab === 'security' ? ' aria-current="page"' : '' ?>><svg class="ic" aria-hidden="true"><use href="#i-sec"/></svg><span class="lbl">Sécurité</span></a>
      <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="nav-item" type="submit" title="Déconnexion"><svg class="ic" aria-hidden="true"><use href="#i-out"/></svg><span class="lbl">Déconnexion</span></button></form>
    </div>
  </aside>
  <div class="main-col">
    <main class="wrap">
      <header class="page-head">
        <div>
          <p class="page-eyebrow"><?= h($eyebrows[$tab] ?? 'Glocal INNOV') ?></p>
          <h1><?= h($title) ?></h1>
          <?php if (isset($subtitles[$tab])): ?><p class="page-sub"><?= h($subtitles[$tab]) ?></p><?php endif; ?>
        </div>
        <span class="page-badge"><span class="dot" aria-hidden="true"></span>Ed25519 &amp; XSalsa20</span>
      </header>
      <?php foreach ($flash as $f): ?>
        <div class="flash <?= $f['t'] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= h($f['m']) ?></div>
      <?php endforeach; ?>
      <?= $content ?>
    </main>
  </div>
</div>
<div id="offline-bar" class="offline" hidden>Hors-ligne : la génération nécessite une connexion au serveur.</div>
<script src="assets/app.js" defer></script>
</body>
</html>
