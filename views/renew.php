<?php
defined('PW_APP') or exit;

use PW\Db;

/** @var string $csrf @var array<string,mixed>|null $renewResult */
$lics = Db::all('SELECT lic_id, client, product, exp_current FROM licenses ORDER BY created_at DESC');
$recent = Db::all('SELECT r.*, l.client FROM renewals r LEFT JOIN licenses l ON l.lic_id = r.lic_id ORDER BY r.created_at DESC LIMIT 15');
?>
<?php if (is_array($renewResult)): ?>
<section class="card result">
  <h2>Clé générée</h2>
  <p>Licence <strong><?= h($renewResult['lic']) ?></strong> · <?= h($renewResult['client']) ?> · valide jusqu’au <strong><?= h(fmt_ts($renewResult['exp'])) ?></strong></p>
  <textarea id="renew-key" class="mono" rows="4" readonly><?= h($renewResult['key']) ?></textarea>
  <div class="actions">
    <button type="button" class="btn primary" data-copy="#renew-key">Copier la clé</button>
    <a class="btn" target="_blank" rel="noopener noreferrer" href="https://wa.me/?text=<?= h(rawurlencode("Clé de renouvellement de votre licence {$renewResult['lic']} :\n" . $renewResult['key'])) ?>">Envoyer par WhatsApp</a>
    <a class="btn" href="mailto:?subject=<?= h(rawurlencode('Renouvellement de votre licence ' . $renewResult['lic'])) ?>&amp;body=<?= h(rawurlencode("Voici votre clé de renouvellement :\n\n" . $renewResult['key'])) ?>">Envoyer par e-mail</a>
  </div>
</section>
<?php endif; ?>

<form class="card stack" method="post" action="index.php?tab=renew" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
  <input type="hidden" name="action" value="renew">
  <label>Client / licence
    <select name="lic_id" id="lic-select">
      <option value="">— choisir dans le registre —</option>
      <?php foreach ($lics as $l): ?>
        <option value="<?= h($l['lic_id']) ?>" data-exp="<?= h(ts_to_input((int) $l['exp_current'])) ?>"><?= h($l['client'] . ' · ' . $l['product'] . ' · ' . $l['lic_id'] . ' (exp. ' . fmt_ts((int) $l['exp_current'], 'd/m/Y') . ')') ?></option>
      <?php endforeach; ?>
    </select></label>
  <label>Ou saisir un ID
    <input name="lic_id_manual" maxlength="40" placeholder="LIC-2026-8F4A-91C2"></label>
  <label>Nouvelle date d’expiration *
    <input type="datetime-local" id="new_exp" name="new_exp" required></label>
  <div class="chips" role="group" aria-label="Raccourcis de durée">
    <button type="button" class="chip" data-months="1" data-target="#new_exp">+1 mois</button>
    <button type="button" class="chip" data-months="6" data-target="#new_exp">+6 mois</button>
    <button type="button" class="chip" data-months="12" data-target="#new_exp">+1 an</button>
  </div>
  <div class="actions"><button class="btn primary" type="submit">Générer la clé de renouvellement</button></div>
</form>

<?php if ($recent !== []): ?>
<section class="card">
  <h2>Dernières clés émises</h2>
  <div class="table-wrap"><table>
    <thead><tr><th>Date</th><th>Licence</th><th>Client</th><th>Nouvelle expiration</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $r): ?>
      <tr><td><?= h(fmt_ts((int) $r['created_at'])) ?></td><td><code><?= h($r['lic_id']) ?></code></td><td><?= h($r['client'] ?? '—') ?></td><td><?= h(fmt_ts((int) $r['new_exp'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>
