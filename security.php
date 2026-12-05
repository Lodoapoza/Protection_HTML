<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

use PW\{Auth, Settings, Totp};

Auth::secureHeaders();
Auth::require();

$tab = 'security';
$title = 'Sécurité du compte';
$self = 'security.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf'] ?? null)) {
        Auth::flash('err', 'Jeton de sécurité invalide : réessayez.');
        header('Location: ' . $self);
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    $pwd = (string) ($_POST['current_password'] ?? '');
    try {
        if (Auth::locked()) {
            throw new InvalidArgumentException('Trop de tentatives. Réessayez dans 15 minutes.');
        }
        switch ($action) {
            case 'change_password':
                $new = (string) ($_POST['new_password'] ?? '');
                if (!Auth::verifyPassword($pwd)) {
                    throw new InvalidArgumentException('Mot de passe actuel incorrect.');
                }
                if (mb_strlen($new) < Auth::MIN_PASSWORD) {
                    throw new InvalidArgumentException('Nouveau mot de passe trop court : ' . Auth::MIN_PASSWORD . ' caractères minimum.');
                }
                if (!hash_equals($new, (string) ($_POST['new_password2'] ?? ''))) {
                    throw new InvalidArgumentException('Les deux nouveaux mots de passe ne correspondent pas.');
                }
                if (hash_equals($pwd, $new)) {
                    throw new InvalidArgumentException('Le nouveau mot de passe doit être différent de l’ancien.');
                }
                Auth::setPassword($new);
                Auth::flash('ok', 'Mot de passe modifié. Tous les autres appareils ont été déconnectés.');
                break;

            case 'totp_begin':
                if (!Auth::verifyPassword($pwd)) {
                    throw new InvalidArgumentException('Mot de passe incorrect.');
                }
                $_SESSION['totp_pending'] = Totp::newSecret();
                break;

            case 'totp_confirm':
                $pending = (string) ($_SESSION['totp_pending'] ?? '');
                if ($pending === '') {
                    throw new InvalidArgumentException('Activation expirée : recommencez.');
                }
                $step = Totp::verify($pending, (string) ($_POST['code'] ?? ''));
                if ($step === null) {
                    Auth::flash('err', 'Code incorrect. Vérifiez l’heure de votre téléphone et réessayez.');
                    break;
                }
                $codes = Totp::newRecoveryCodes();
                Settings::setMany([
                    'totp_secret' => Totp::seal($pending),
                    'totp_enabled' => '1',
                    'totp_last_step' => (string) $step,
                    'recovery_codes' => json_encode(array_map([Totp::class, 'hashRecovery'], $codes)),
                ]);
                unset($_SESSION['totp_pending']);
                Auth::rotateEpoch();
                $_SESSION['show_codes'] = $codes;
                Auth::flash('ok', 'Double authentification activée.');
                break;

            case 'totp_cancel':
                unset($_SESSION['totp_pending']);
                break;

            case 'totp_disable':
                if (!Auth::verifyPassword($pwd)) {
                    throw new InvalidArgumentException('Mot de passe incorrect.');
                }
                if (!Auth::checkSecondFactor((string) ($_POST['code'] ?? ''))) {
                    throw new InvalidArgumentException('Code de vérification incorrect.');
                }
                Settings::setMany(['totp_enabled' => '0', 'totp_secret' => '', 'recovery_codes' => '[]', 'totp_last_step' => '0']);
                Auth::rotateEpoch();
                Auth::flash('ok', 'Double authentification désactivée.');
                break;

            case 'recovery_regen':
                if (!Auth::twoFactorEnabled() || !Auth::verifyPassword($pwd)) {
                    throw new InvalidArgumentException('Mot de passe incorrect.');
                }
                $codes = Totp::newRecoveryCodes();
                Settings::set('recovery_codes', json_encode(array_map([Totp::class, 'hashRecovery'], $codes)));
                $_SESSION['show_codes'] = $codes;
                Auth::flash('ok', 'Nouveaux codes de secours générés ; les anciens sont invalidés.');
                break;

            case 'logout_all':
                if (!Auth::verifyPassword($pwd)) {
                    throw new InvalidArgumentException('Mot de passe incorrect.');
                }
                Auth::rotateEpoch();
                Auth::flash('ok', 'Tous les autres appareils ont été déconnectés.');
                break;

            default:
                throw new InvalidArgumentException('Action inconnue.');
        }
    } catch (InvalidArgumentException $e) {
        Auth::flash('err', $e->getMessage());
    }
    header('Location: ' . $self);
    exit;
}

$csrf = Auth::csrf();
$flash = Auth::takeFlash();
$enabled = Auth::twoFactorEnabled();
$pending = (string) ($_SESSION['totp_pending'] ?? '');
$showCodes = $_SESSION['show_codes'] ?? null;
unset($_SESSION['show_codes']);
$left = $enabled ? count((array) json_decode(Settings::get('recovery_codes', '[]'), true)) : 0;
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'serveur');

ob_start();
?>
<?php if (is_array($showCodes)): ?>
<section class="card result">
  <h2>Codes de secours</h2>
  <p class="flash err">Notez-les maintenant : ils ne seront plus affichés. Chaque code sert une seule fois.</p>
  <textarea id="rec-codes" class="mono" rows="6" readonly><?= h(implode("\n", $showCodes)) ?></textarea>
  <div class="actions"><button type="button" class="btn primary" data-copy="#rec-codes">Copier les codes</button></div>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-head">
    <h2>Mot de passe administrateur</h2>
    <span class="pill">Min. <?= Auth::MIN_PASSWORD ?> car.</span>
  </div>
  <form class="stack" method="post" action="security.php" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="change_password">
    <label>Mot de passe actuel<input type="password" name="current_password" required autocomplete="current-password"></label>
    <div class="grid">
      <label>Nouveau mot de passe (<?= Auth::MIN_PASSWORD ?> car. min.)<input type="password" name="new_password" required minlength="<?= Auth::MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <label>Confirmation<input type="password" name="new_password2" required minlength="<?= Auth::MIN_PASSWORD ?>" autocomplete="new-password"></label>
    </div>
    <div class="actions"><button class="btn primary" type="submit">Changer le mot de passe</button></div>
  </form>
</section>

<section class="card">
  <div class="card-head">
    <h2>Double authentification (2FA)</h2>
    <span class="badge <?= $enabled ? 'good' : 'warn' ?>"><?= $enabled ? 'Activée' : 'Désactivée' ?></span>
  </div>

  <?php if (!$enabled && $pending === ''): ?>
    <p class="muted">Un code à 6 chiffres en plus du mot de passe (Google Authenticator, Microsoft Authenticator, Authy…).</p>
    <form class="stack" method="post" action="security.php" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="totp_begin">
      <label>Confirmez avec votre mot de passe<input type="password" name="current_password" required autocomplete="current-password"></label>
      <div class="actions"><button class="btn primary" type="submit">Activer la double authentification</button></div>
    </form>

  <?php elseif (!$enabled && $pending !== ''): ?>
    <ol class="steps">
      <li>Dans votre application d’authentification, ajoutez un compte <strong>par saisie manuelle</strong> (type « basé sur le temps ») avec cette clé :
        <textarea id="totp-secret" class="mono" rows="2" readonly><?= h(trim(chunk_split($pending, 4, ' '))) ?></textarea>
        <div class="actions"><button type="button" class="btn small" data-copy="#totp-secret">Copier la clé</button>
        <a class="btn small" href="<?= h(Totp::uri($pending, 'admin@' . $host, 'Protection HTML')) ?>">Ouvrir dans mon application (mobile)</a></div></li>
      <li>Saisissez le code à 6 chiffres affiché pour confirmer :
        <form class="inline" method="post" action="security.php" autocomplete="off">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="totp_confirm">
          <input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7">
          <button class="btn primary" type="submit">Confirmer</button>
        </form></li>
    </ol>
    <form method="post" action="security.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="totp_cancel"><button class="btn small" type="submit">Annuler</button></form>

  <?php else: ?>
    <p class="muted">Codes de secours restants : <strong><?= $left ?></strong>/10</p>
    <details><summary>Régénérer les codes de secours</summary>
      <form class="stack" method="post" action="security.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="recovery_regen">
        <label>Mot de passe<input type="password" name="current_password" required autocomplete="current-password"></label>
        <div class="actions"><button class="btn" type="submit">Générer 10 nouveaux codes</button></div>
      </form>
    </details>
    <details><summary>Désactiver la double authentification</summary>
      <form class="stack" method="post" action="security.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="totp_disable">
        <div class="grid">
          <label>Mot de passe<input type="password" name="current_password" required autocomplete="current-password"></label>
          <label>Code 2FA ou code de secours<input name="code" required autocomplete="one-time-code"></label>
        </div>
        <div class="actions"><button class="btn" type="submit">Désactiver</button></div>
      </form>
    </details>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head">
    <h2>Sessions actives</h2>
    <span class="pill">Révocation globale</span>
  </div>
  <form class="stack" method="post" action="security.php" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="logout_all">
    <label>Mot de passe<input type="password" name="current_password" required autocomplete="current-password"></label>
    <div class="actions"><button class="btn" type="submit">Déconnecter les autres appareils</button></div>
  </form>
</section>

<section class="card">
  <details><summary>Accès perdu ?</summary>
  <p class="muted">Avec la 2FA : utilisez un code de secours. Sinon, créez un fichier vide <code>reset-admin.flag</code> dans le dossier <code>data/</code> (cPanel), puis ouvrez <code>setup.php</code>.</p></details>
</section>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/views/layout.php';
