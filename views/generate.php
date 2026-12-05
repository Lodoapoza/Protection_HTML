<?php
defined('PW_APP') or exit;

use PW\Service;

/** @var string $csrf */
$maxUp = ini_get('upload_max_filesize');
?>
<form id="gen-form" method="post" action="generate.php" enctype="multipart/form-data" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">

  <div class="gen-layout">
    <div class="gen-col">
      <section class="card">
        <div class="card-head">
          <h2><span class="step">1</span>Produit &amp; client</h2>
          <span class="pill">Identité</span>
        </div>
        <div class="grid">
          <label>Nom du logiciel / produit *
            <input name="product" required maxlength="120" placeholder="Ex : Mogoya Bulletin"></label>
          <label>Client / société destinataire *
            <input name="client" required maxlength="160" placeholder="Ex : Entreprise Durand"></label>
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
        <div class="card-head">
          <h2><span class="step">2</span>Projet à protéger</h2>
          <span class="pill">.html / .zip</span>
        </div>
        <p class="card-desc">Importez un fichier HTML autonome ou une archive ZIP contenant le site à sceller.</p>
        <label class="drop" id="drop">
          <input type="file" name="project" id="project" accept=".html,.htm,.zip,text/html,application/zip" required>
          <span class="drop-icon" aria-hidden="true"><svg class="ic big"><use href="#i-up"/></svg></span>
          <strong>Glissez ou choisissez un fichier .html ou .zip</strong>
          <span class="muted small" id="file-name">Taille maximale : <?= h($maxUp) ?></span>
        </label>
      </section>
    </div>

    <div class="gen-col">
      <section class="card">
        <div class="card-head">
          <h2><span class="step">3</span>Validité &amp; blocage</h2>
          <span class="pill" id="expiry-pill">+1 an</span>
        </div>
        <label>Date et heure d’expiration *
          <input type="datetime-local" id="expiry" name="expiry" required></label>
        <div class="chips" role="group" aria-label="Raccourcis de durée">
          <button type="button" class="chip" data-months="1">+1 mois</button>
          <button type="button" class="chip" data-months="6">+6 mois</button>
          <button type="button" class="chip" data-months="12">+1 an</button>
        </div>
        <label>Message d’expiration
          <textarea name="block_msg" rows="4" maxlength="1000"><?= h(Service::DEFAULT_BLOCK) ?></textarea></label>
        <label class="check"><input type="checkbox" name="telemetry" value="1">
          <span>Télémétrie, anomalies &amp; révocation à distance (aucun trafic si décoché)</span></label>
      </section>

      <section class="card">
        <div class="card-head">
          <h2><span class="step">4</span>Scellement</h2>
          <span class="badge good">Prêt</span>
        </div>
        <div class="actions sticky">
          <button class="btn primary big" type="submit" id="btn-gen">Générer et télécharger</button>
        </div>
        <div id="gen-status" class="flash" hidden role="status"></div>
        <ul class="shield-list">
          <li>Chiffrement XSalsa20-Poly1305</li>
          <li>Signature Ed25519</li>
          <li>Filigrane invisible Unicode</li>
          <li>Pièges à miel anti-fuite</li>
        </ul>
      </section>
    </div>
  </div>
</form>
