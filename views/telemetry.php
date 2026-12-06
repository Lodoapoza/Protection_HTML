<?php
defined('PW_APP') or exit;

use PW\{Alerts, Db, Settings};

/** @var string $csrf */
$summary = Alerts::summary();
$pings = Db::all('SELECT t.*, l.client FROM telemetry t LEFT JOIN licenses l ON l.lic_id = t.lic_id ORDER BY t.ts DESC, t.id DESC LIMIT 200');
$flagged = array_filter($summary, static fn(array $r): bool => (bool) $r['flagged']);
$alertHist = Db::all('SELECT * FROM alerts ORDER BY ts DESC LIMIT 8');
$total24hPings = 0;
foreach ($summary as $s) {
    $total24hPings += (int) $s['pings'];
}
?>
<?php if ($flagged !== []): ?>
  <div class="flash err" role="alert"><strong><?= count($flagged) ?> licence(s) en anomalie</strong> : plus de <?= Alerts::MAX_COUNTRIES ?> zones géographiques ou de <?= Alerts::MAX_DEVICES ?> appareils en 24 h — partage ou fuite probable.</div>
<?php endif; ?>

<div class="tiles">
  <div class="tile"><span class="tile-l">Licences actives (24 h)</span><span class="tile-n"><?= count($summary) ?></span></div>
  <div class="tile ok"><span class="tile-l">Pings reçus (24 h)</span><span class="tile-n"><?= $total24hPings ?></span></div>
  <div class="tile <?= $flagged !== [] ? 'bad' : '' ?>"><span class="tile-l">Anomalies détectées</span><span class="tile-n"><?= count($flagged) ?></span></div>
</div>

<section class="card">
  <div class="card-head">
    <h2>Activité des dernières 24 h</h2>
    <span class="pill"><?= count($summary) ?></span>
  </div>
  <?php if ($summary === []): ?>
    <p class="muted">Aucun ping reçu sur 24 h.</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Licence</th><th>Client</th><th>Pings</th><th>Zones</th><th>Appareils</th><th>Dernier ping</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($summary as $r): ?>
      <tr class="<?= $r['flagged'] ? 'row-bad' : '' ?>">
        <td data-l="Licence"><code><?= h($r['lic_id']) ?></code></td>
        <td data-l="Client"><strong><?= h($r['client']) ?></strong></td>
        <td data-l="Pings"><?= (int) $r['pings'] ?></td>
        <td data-l="Zones"><span class="badge <?= (int) $r['n_geo'] > Alerts::MAX_COUNTRIES ? 'bad' : 'good' ?>"><?= (int) $r['n_geo'] ?></span> <span class="muted small"><?= h(str_replace(',', ', ', (string) $r['geos'])) ?></span></td>
        <td data-l="Appareils"><span class="badge <?= (int) $r['n_dev'] > Alerts::MAX_DEVICES ? 'bad' : 'good' ?>"><?= (int) $r['n_dev'] ?></span></td>
        <td data-l="Dernier"><?= h(fmt_ts((int) $r['last_ts'])) ?></td>
        <td>
          <?php if ($r['flagged']): ?>
          <form method="post" action="index.php?tab=telemetry"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="send_alert"><input type="hidden" name="lic_id" value="<?= h($r['lic_id']) ?>"><button class="btn small" type="submit">Envoyer l’alerte</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head">
    <h2>Journal des pings</h2>
    <span class="pill"><?= count($pings) ?> derniers</span>
  </div>
  <?php if ($pings === []): ?>
    <p class="muted">Aucun ping reçu.</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Date / heure</th><th>Licence</th><th>Client</th><th>Évén.</th><th>Pays / fuseau</th><th>IP anonymisée</th><th>Empreinte</th></tr></thead>
    <tbody>
    <?php foreach ($pings as $p): ?>
      <tr>
        <td data-l="Date"><?= h(fmt_ts((int) $p['ts'], 'd/m/Y H:i:s')) ?></td>
        <td data-l="Licence"><code><?= h($p['lic_id']) ?></code></td>
        <td data-l="Client"><?= h($p['client'] ?? '—') ?></td>
        <td data-l="Évén."><?= h($p['event']) ?></td>
        <td data-l="Zone"><?= h($p['country'] !== '' ? $p['country'] : ($p['tz'] !== '' ? $p['tz'] : '?')) ?></td>
        <td data-l="IP"><code><?= h($p['ip_anon'] ?: '—') ?></code></td>
        <td data-l="Empreinte"><code><?= h(substr((string) $p['fp'], 0, 10) ?: '—') ?></code></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head">
    <h2>Alertes &amp; paramètres</h2>
    <span class="pill">E-mail / Telegram</span>
  </div>
  <form class="stack" method="post" action="index.php?tab=telemetry" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="save_alerts">
    <div class="grid">
      <label><span>E-mail d’alerte (<code>mail()</code>)</span>
        <input type="email" name="alert_email" value="<?= h(Settings::get('alert_email')) ?>"></label>
      <label>URL publique (facultatif)
        <input type="url" name="public_base_url" value="<?= h(Settings::get('public_base_url')) ?>"></label>
      <label>Telegram — jeton du bot
        <input name="tg_token" value="<?= h(Settings::get('tg_token')) ?>" autocomplete="off"></label>
      <label>Telegram — chat ID
        <input name="tg_chat" value="<?= h(Settings::get('tg_chat')) ?>"></label>
    </div>
    <div class="actions">
      <button class="btn primary" type="submit">Enregistrer</button>
    </div>
  </form>
  <form method="post" action="index.php?tab=telemetry" class="actions"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="test_alert"><button class="btn" type="submit">Envoyer une alerte de test</button></form>
  <?php if ($alertHist !== []): ?>
    <h3>Dernières alertes</h3>
    <ul class="plain"><?php foreach ($alertHist as $a): ?><li><span class="muted"><?= h(fmt_ts((int) $a['ts'])) ?></span> · <code><?= h($a['lic_id']) ?></code> · <?= h($a['detail']) ?> <span class="muted">(<?= h($a['channels'] ?: 'aucun canal') ?>)</span></li><?php endforeach; ?></ul>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head">
    <h2>Contrôle d’exposition</h2>
    <span class="pill">Audit HTTP</span>
  </div>
  <p class="card-desc">Endpoint de télémétrie &amp; révocation embarqué dans les fichiers : <code><?= h(app_base_url() . 'telemetry.php') ?></code></p>
  <p class="card-desc">Vérifie qu’aucun fichier sensible (SQLite, clés Ed25519) n’est accessible publiquement par HTTP.</p>
  <div class="actions"><button class="btn" type="button" id="btn-exposure" data-paths="data/app.sqlite,data/keys.php,src/Keys.php">Lancer le contrôle</button></div>
  <ul class="plain" id="exposure-out"></ul>
</section>
