<?php
defined('PW_APP') or exit;

use PW\{Service, Settings};

/** @var string $csrf */
$author = Settings::get('author');
$company = Settings::get('company');
$contact = Settings::get('contact');
$maxUp = ini_get('upload_max_filesize');
?>
<form id="gen-form" class="stack" method="post" action="generate.php" enctype="multipart/form-data" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">

  <section class="card">
    <h2>1 · Éditeur</h2>
    <div class="grid">
      <label>Nom et prénom de l’auteur
        <input name="author" value="<?= h($author) ?>" placeholder="Prénom Nom" maxlength="120"></label>
      <label>Entreprise / titulaire
        <input name="company" value="<?= h($company) ?>" placeholder="Glocal INNOV" maxlength="120"></label>
      <label class="span2">Contact juridique
        <input name="contact" value="<?= h($contact) ?>" placeholder="juridique@exemple.com / +223 …" maxlength="160"></label>
    </div>
  </section>

  <section class="card">
    <h2>2 · Produit &amp; client</h2>
    <div class="grid">
      <label>Nom du logiciel / produit *
        <input name="product" required maxlength="120" placeholder="Mogoya Bulletin"></label>
      <label>Client / société destinataire *
        <input name="client" required maxlength="160" placeholder="École Exemple"></label>
      </div>
    <details><summary>Options avancées</summary>
      <div class="grid">
        <label>Identifiant de licence
          <span class="inline"><input id="lic_id" name="lic_id" maxlength="40" placeholder="Automatique" pattern="[A-Za-z0-9][A-Za-z0-9\-]{3,39}">
          <button type="button" class="btn small" id="btn-genid">Générer</button></span></label>
        <label>Préfixe des clés de renouvellement
          <input name="prefix" maxlength="5" placeholder="Automatique" pattern="[A-Za-z0-9]{2,5}"></label>
      </div>
    </details>
  </section>

  <section class="card">
    <h2>3 · Projet à protéger</h2>
    <label class="drop" id="drop">
      <input type="file" name="project" id="project" accept=".html,.htm,.zip,text/html,application/zip" required>
      <strong>Choisir un fichier .html ou .zip</strong>
      <span class="muted" id="file-name">Max <?= h($maxUp) ?></span>
    </label>
  </section>

  <section class="card">
    <h2>4 · Validité, blocage &amp; télémétrie</h2>
    <label>Date et heure d’expiration *
      <input type="datetime-local" id="expiry" name="expiry" required></label>
    <div class="chips" role="group" aria-label="Raccourcis de durée">
      <button type="button" class="chip" data-months="1">+1 mois</button>
      <button type="button" class="chip" data-months="6">+6 mois</button>
      <button type="button" class="chip" data-months="12">+1 an</button>
    </div>
    <label>Message d’expiration
      <textarea name="block_msg" rows="4" maxlength="1000"><?= h(Service::DEFAULT_BLOCK) ?></textarea></label>
    <label class="check"><input type="checkbox" name="telemetry" value="1" checked>
      <span>Télémétrie &amp; détection d’anomalies</span></label>
  </section>

  <div class="actions sticky">
    <button class="btn primary big" type="submit" id="btn-gen">Générer et télécharger</button>
  </div>
  <div id="gen-status" class="flash" hidden role="status"></div>
</form>
