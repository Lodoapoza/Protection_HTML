<?php
defined('PW_APP') or exit;

use PW\Db;

/** @var string $csrf @var array<string,mixed>|null $scanResult @var string $scanName */
$rows = Db::all('SELECT * FROM licenses ORDER BY created_at DESC LIMIT 1000');
$now = time();
$activeCount = 0;
$alertCount = 0;
foreach ($rows as $r) {
    $isRev = (int) $r['revoked_at'] > 0;
    $isExp = (int) $r['exp_current'] < $now;
    if ($isRev || $isExp) {
        $alertCount++;
    } else {
        $activeCount++;
    }
}
?>
<div class="tiles">
  <div class="tile"><span class="tile-l">Total licences</span><span class="tile-n"><?= count($rows) ?></span></div>
  <div class="tile ok"><span class="tile-l">Actives</span><span class="tile-n"><?= $activeCount ?></span></div>
  <div class="tile <?= $alertCount > 0 ? 'warn' : '' ?>"><span class="tile-l">Expirées / révoquées</span><span class="tile-n"><?= $alertCount ?></span></div>
</div>

<section class="card">
  <div class="toolbar">
    <h2>Licences émises <span class="pill"><?= count($rows) ?></span></h2>
    <?php if ($rows !== []): ?>
    <div class="toolbar-search">
      <svg class="ic" aria-hidden="true"><use href="#i-search"/></svg>
      <input type="search" id="reg-filter" placeholder="Filtrer par client, produit ou ID…" aria-label="Filtrer les licences">
    </div>
    <?php endif; ?>
  </div>
  <?php if ($rows === []): ?>
    <div class="empty">
      <svg class="ic big" aria-hidden="true"><use href="#i-empty"/></svg>
      <p class="muted">Aucune licence pour l’instant. Générez un premier fichier dans l’onglet « Générer ».</p>
    </div>
  <?php else: ?>
  <div class="table-wrap"><table id="reg-table">
    <thead><tr><th>Date</th><th>Client</th><th>Produit</th><th>ID licence</th><th>Expiration actuelle</th><th>Variante</th><th>Télém.</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $exp = (int) $r['exp_current']; $revoked = (int) $r['revoked_at'] > 0; ?>
      <tr<?= $revoked ? ' class="row-bad"' : '' ?>>
        <td data-l="Date"><?= h(fmt_ts((int) $r['created_at'])) ?></td>
        <td data-l="Client"><strong><?= h($r['client']) ?></strong><?= $revoked ? ' <span class="badge bad">Révoquée</span>' : '' ?></td>
        <td data-l="Produit"><?= h($r['product']) ?></td>
        <td data-l="ID"><code><?= h($r['lic_id']) ?></code></td>
        <td data-l="Expiration"><span class="badge <?= $exp < $now ? 'bad' : ($exp < $now + 30 * 86400 ? 'warn' : 'good') ?>"><?= h(fmt_ts($exp)) ?></span></td>
        <td data-l="Variante"><code><?= h($r['variant']) ?></code></td>
        <td data-l="Télémétrie"><?= (int) $r['telemetry'] ? 'oui' : 'non' ?></td>
        <td>
          <div class="td-actions">
            <?php if ((int) $r['telemetry']): ?>
            <?php if ($revoked): ?>
            <form method="post" action="index.php?tab=registry" class="rev">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="lic_id" value="<?= h($r['lic_id']) ?>">
              <p class="small muted">Message : <?= h($r['revoke_msg']) ?></p>
              <button class="btn small" name="action" value="reinstate_license" type="submit">Rétablir</button>
            </form>
            <?php else: ?>
            <details class="rev"><summary>Révoquer</summary>
              <form method="post" action="index.php?tab=registry" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="revoke_license"><input type="hidden" name="lic_id" value="<?= h($r['lic_id']) ?>">
                <textarea name="message" rows="3" maxlength="400" required placeholder="Message affiché au client"></textarea>
                <button class="btn small danger" type="submit">Révoquer la licence</button>
              </form>
            </details>
            <?php endif; ?>
            <?php endif; ?>
            <details class="del"><summary>Supprimer</summary>
              <form method="post" action="index.php?tab=registry" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="delete_license"><input type="hidden" name="lic_id" value="<?= h($r['lic_id']) ?>">
                <p class="small">Le fichier déjà livré continuera de s’ouvrir jusqu’à son expiration. Cette licence ne pourra plus être renouvelée ni identifiée en cas de fuite.</p>
                <input name="confirm" required placeholder="Tapez <?= h($r['lic_id']) ?>">
                <button class="btn small danger" type="submit">Supprimer définitivement</button>
              </form>
            </details>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head">
    <h2>Scanner de fuite</h2>
    <span class="pill">Analyse forensique</span>
  </div>
  <p class="card-desc">Importez une copie suspecte (.html, .htm ou extrait .txt) pour retrouver les filigranes Unicode, marqueurs CSS et pièges à miel HMAC.</p>
  <form class="stack" method="post" action="index.php?tab=registry" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="scan">
    <label class="drop">
      <input type="file" name="suspect" accept=".html,.htm,.txt,text/html" required>
      <span class="drop-icon" aria-hidden="true"><svg class="ic big"><use href="#i-search"/></svg></span>
      <strong>Choisir le fichier suspect</strong>
      <span class="muted small">HTML protégé, DOM copié ou texte extrait</span>
    </label>
    <div class="actions"><button class="btn primary" type="submit">Analyser le fichier</button></div>
  </form>

  <?php if (is_array($scanResult)): ?>
    <div class="scan">
      <h3>Résultat pour « <?= h($scanName) ?> » <span class="muted small">(<?= h(number_format($scanResult['bytes'] / 1024, 0, ',', ' ')) ?> Ko)</span></h3>
      <?php if ($scanResult['matches'] === [] && $scanResult['unknown_ids'] === []): ?>
        <div class="flash ok">Aucun filigrane de vos licences détecté dans ce fichier. Il peut avoir été nettoyé, ou ne pas provenir de cette application.</div>
      <?php endif; ?>
      <?php foreach ($scanResult['matches'] as $i => $m): $l = $m['lic']; ?>
        <article class="leak <?= $i === 0 && $m['score'] >= 5 ? 'top' : '' ?>">
          <div class="leak-head">
            <div>
              <div class="leak-who"><?= $i === 0 && $m['score'] >= 5 ? '⚠ Source probable de la fuite : ' : '' ?><strong><?= h($l['client']) ?></strong></div>
              <div class="muted small"><?= h($l['product']) ?> · <code><?= h($l['lic_id']) ?></code> · émise le <?= h(fmt_ts((int) $l['created_at'], 'd/m/Y')) ?> · contact : <?= h($l['contact'] ?: '—') ?></div>
            </div>
            <span class="badge <?= $m['confidence'] === 'Faible' ? 'warn' : 'bad' ?>">Confiance <?= h($m['confidence']) ?> · <?= (int) $m['score'] ?> pts</span>
          </div>
          <ul><?php foreach ($m['evidence'] as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
        </article>
      <?php endforeach; ?>
      <?php if ($scanResult['unknown_ids'] !== []): ?>
        <div class="flash err">Filigrane(s) invisible(s) décodé(s) mais absents du registre : <?= h(implode(', ', $scanResult['unknown_ids'])) ?>. Registre d’une autre installation, ou ID forgé.</div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>
