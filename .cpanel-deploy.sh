#!/bin/bash
# Déploiement cPanel : copie l'application vers le dossier du sous-domaine.
# Ne supprime jamais rien sur place ; data/ et config.local.php ne sont jamais écrasés.
set -euo pipefail

SITE="cle.glocal-innov.com"
TARGET="${DEPLOY_TARGET:-}"
if [ -z "$TARGET" ]; then
  for d in "$HOME/$SITE" "$HOME/public_html/$SITE" "$HOME/public_html/cle"; do
    if [ -d "$d" ]; then TARGET="$d"; break; fi
  done
fi
if [ -z "$TARGET" ] || [ ! -d "$TARGET" ]; then
  echo "ERREUR : dossier du sous-domaine introuvable. Définissez DEPLOY_TARGET." >&2
  exit 1
fi

tar -c \
  --exclude='./.git' --exclude='./.github' --exclude='./tests' --exclude='./README.md' \
  --exclude='./.cpanel.yml' --exclude='./.cpanel-deploy.sh' --exclude='./install-from-zip.sh' --exclude='./.gitignore' \
  --exclude='./config.local.php' --exclude='./data/*' \
  . | tar -x -C "$TARGET"

# Droits lisibles par le serveur web (le dépôt cPanel peut créer des fichiers en 600/700).
find "$TARGET" -path "$TARGET/data" -prune -o -type d -exec chmod 755 {} +
find "$TARGET" -path "$TARGET/data" -prune -o -type f ! -name config.local.php -exec chmod 644 {} +
mkdir -p "$TARGET/data"
chmod 700 "$TARGET/data"
echo "Déployé vers $TARGET"
