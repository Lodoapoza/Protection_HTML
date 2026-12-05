<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

use PW\{Alerts, Auth, Db, Keys, Lic, Scanner, Service, Settings};

Auth::secureHeaders();
Auth::require();
@ini_set('memory_limit', '512M');

$tab = (string) ($_GET['tab'] ?? 'generate');
if (!isset(TABS[$tab])) {
    $tab = 'generate';
}

$renewResult = null;
$scanResult = null;
$scanName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf'] ?? null)) {
        Auth::flash('err', 'Jeton de sécurité invalide : réessayez.');
        header('Location: index.php?tab=' . $tab);
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'renew':
                $tab = 'renew';
                $licId = Lic::normalizeId((string) ($_POST['lic_id_manual'] ?? '') ?: (string) ($_POST['lic_id'] ?? ''));
                $exp = input_to_ts((string) ($_POST['new_exp'] ?? ''));
                if ($exp === null) {
                    throw new InvalidArgumentException('Date d’expiration invalide.');
                }
                $renewResult = Service::renew($licId, $exp);
                break;

            case 'scan':
                $tab = 'registry';
                $f = $_FILES['suspect'] ?? null;
                if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                    throw new InvalidArgumentException('Sélectionnez le fichier suspect à analyser.');
                }
                if ((int) $f['size'] > 80 * 1024 * 1024) {
                    throw new InvalidArgumentException('Fichier trop volumineux (80 Mo max).');
                }
                $scanName = mb_substr((string) $f['name'], 0, 120);
                $scanResult = Scanner::scan((string) file_get_contents((string) $f['tmp_name']));
                break;

            case 'delete_license':
                $tab = 'registry';
                $id = Lic::normalizeId((string) ($_POST['lic_id'] ?? ''));
                if ($id === '' || Lic::normalizeId((string) ($_POST['confirm'] ?? '')) !== $id) {
                    throw new InvalidArgumentException('Confirmation incorrecte : tapez exactement l’ID de la licence.');
                }
                $pdo = Db::pdo();
                $pdo->beginTransaction();
                $n = Db::run('DELETE FROM licenses WHERE lic_id = ?', [$id])->rowCount();
                foreach (['renewals', 'telemetry', 'alerts'] as $t) {
                    Db::run("DELETE FROM {$t} WHERE lic_id = ?", [$id]);
                }
                $pdo->commit();
                if ($n === 0) {
                    throw new InvalidArgumentException('Licence introuvable.');
                }
                Auth::flash('ok', 'Licence ' . $id . ' supprimée.');
                header('Location: index.php?tab=registry');
                exit;

            case 'revoke_license':
            case 'reinstate_license':
                $tab = 'registry';
                $id = Lic::normalizeId((string) ($_POST['lic_id'] ?? ''));
                $rev = $action === 'revoke_license';
                $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['message'] ?? '')));
                if ($rev && mb_strlen($note) < 3) {
                    throw new InvalidArgumentException('Saisissez le message que le client verra (3 caractères minimum).');
                }
                $note = mb_substr($note, 0, 400);
                $n = Db::run($rev ? 'UPDATE licenses SET revoked_at = ?, revoke_msg = ? WHERE lic_id = ?' : 'UPDATE licenses SET reinstated_at = MAX(CAST(? AS INTEGER), revoked_at + 1, reinstated_at + 1), revoked_at = 0, revoke_msg = \'\' WHERE lic_id = ?', $rev ? [time(), $note, $id] : [time(), $id])->rowCount();
                if ($n === 0) {
                    throw new InvalidArgumentException('Licence introuvable.');
                }
                Auth::flash('ok', $rev ? 'Licence ' . $id . ' révoquée : elle sera bloquée à la prochaine ouverture du fichier en ligne.' : 'Licence ' . $id . ' rétablie.');
                header('Location: index.php?tab=registry');
                exit;

            case 'save_alerts':
                Settings::setMany([
                    'alert_email' => trim((string) ($_POST['alert_email'] ?? '')),
                    'tg_token' => trim((string) ($_POST['tg_token'] ?? '')),
                    'tg_chat' => trim((string) ($_POST['tg_chat'] ?? '')),
                    'public_base_url' => trim((string) ($_POST['public_base_url'] ?? '')),
                ]);
                Auth::flash('ok', 'Paramètres d’alerte enregistrés.');
                header('Location: index.php?tab=telemetry');
                exit;

            case 'test_alert':
                $used = Alerts::send('[Protection HTML] Test d’alerte', 'Ceci est un message de test envoyé depuis votre serveur.');
                Auth::flash($used ? 'ok' : 'err', $used ? 'Test envoyé via : ' . implode(', ', $used) . '.' : 'Aucun canal n’a pu envoyer le message (vérifiez e-mail / Telegram).');
                header('Location: index.php?tab=telemetry');
                exit;

            case 'send_alert':
                $rows = Alerts::summary(Lic::normalizeId((string) ($_POST['lic_id'] ?? '')));
                if ($rows === []) {
                    throw new InvalidArgumentException('Aucune activité sur 24 h pour cette licence.');
                }
                $used = Alerts::fire($rows[0]);
                Auth::flash($used ? 'ok' : 'err', $used ? 'Alerte envoyée via : ' . implode(', ', $used) . '.' : 'Alerte enregistrée, mais aucun canal n’est configuré ou joignable.');
                header('Location: index.php?tab=telemetry');
                exit;

            default:
                throw new InvalidArgumentException('Action inconnue.');
        }
    } catch (InvalidArgumentException $e) {
        Auth::flash('err', $e->getMessage());
        if ($action === 'scan' || $action === 'renew') {
            $renewResult = null;
            $scanResult = null;
        } else {
            header('Location: index.php?tab=' . $tab);
            exit;
        }
    } catch (Throwable $e) {
        error_log('[index] ' . $e);
        Auth::flash('err', 'Erreur interne. Consultez le journal d’erreurs PHP.');
    }
}

$csrf = Auth::csrf();
$flash = Auth::takeFlash();
$title = TABS[$tab][1];

ob_start();
require __DIR__ . '/views/' . $tab . '.php';
$content = (string) ob_get_clean();
require __DIR__ . '/views/layout.php';
