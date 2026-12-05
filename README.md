# Protection HTML avec Licence

Transforme un projet web (`.html` ou `.zip`) en **un seul fichier HTML chiffré, filigrané et daté**, ouvrable par double-clic. Application PHP 8.1+ pour cPanel / O2switch, installable comme PWA.

## Installation (O2switch)

1. cPanel → **Sélecteur de version PHP** : PHP 8.1+ avec `sodium`, `zip`, `pdo_sqlite`, `mbstring`.
2. Envoyez le contenu du dépôt dans un dossier, par ex. `public_html/protection/` (Gestionnaire de fichiers ou FTP).
3. Ouvrez `https://votre-domaine/protection/` : créez le mot de passe administrateur.
4. Activez la HTTPS (certificat SSL cPanel) puis, dans **Sécurité**, la double authentification.

Recommandé : copier `config.local.example.php` en `config.local.php` et définir `DATA_DIR` hors de `public_html` (base SQLite et clés). Le bouton « Contrôle d’exposition » de l’onglet Télémétrie vérifie que rien n’est téléchargeable.

## Onglets

| Onglet | Rôle |
|---|---|
| Générer | Upload, paramètres, expiration, message de blocage, télémétrie → fichier protégé |
| Renouveler | Clé de renouvellement signée Ed25519, à envoyer par WhatsApp ou e-mail |
| Registre | Licences émises + scanner de fuite (identifie le client à l’origine d’une copie) |
| Télémétrie | Pings, anomalies (> 3 zones ou > 5 appareils / 24 h), alertes e-mail / Telegram |
| Sécurité | Changement de mot de passe, 2FA TOTP, codes de secours, déconnexion des autres appareils |

## Mot de passe ou téléphone perdu

Avec la 2FA : un code de secours. Sans aucun code : créez un fichier vide `reset-admin.flag` dans le dossier de données, puis ouvrez `setup.php`.

## Limites à connaître

Un fichier qui doit s’ouvrir hors-ligne contient forcément sa clé de déchiffrement : la protection **décourage, retarde et rend traçable**, elle n’est pas infaillible. Le filigrane et les pièges à miel servent à identifier la source d’une fuite ; l’avertissement juridique sert de preuve de mauvaise foi. Pour des données réellement secrètes, gardez-les côté serveur.

Les modules ES qui importent d’autres fichiers locaux ne sont pas regroupés (utilisez Vite/esbuild avant le ZIP). Seule la page d’index d’un site multi-pages est incluse.

## Tests

```bash
PW_DATA_DIR=/tmp/pwunit php tests/unit.php
PW_DATA_DIR=/tmp/pwdata php tests/build_fixture.php /tmp/pwout && node tests/browser.test.js /tmp/pwout
node tests/web.test.js
```

Les deux derniers nécessitent Node et Playwright.

## Verrouillage automatique

Après **5 minutes d'inactivité**, la session est détruite côté serveur et l'écran retourne à la page de connexion (le délai peut être changé avec `'IDLE_TIMEOUT' => 300` dans `config.local.php`, en secondes).

## Révocation à distance

Dans **Registre**, « Révoquer » (message obligatoire, affiché au client) bloque la licence dès que le fichier du client détecte Internet ; « Rétablir » la réactive. Le contrôle est silencieux et ne retarde jamais l'ouverture : le fichier s'affiche aussitôt, puis se verrouille si le serveur répond « révoquée ». Le verdict est signé (Ed25519) et mémorisé : hors-ligne, le fichier reste bloqué. La suppression d'une licence la révoque aussi. Nécessite l'option « Télémétrie » à la génération ; un client qui n'est jamais en ligne n'est pas atteint.
