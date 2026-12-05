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
  --exclude='./.cpanel.yml' --exclude='./.cpanel-deploy.sh' --exclude='./.gitignore' \
  --exclude='./config.local.php' --exclude='./data/*' \
  . | tar -x -C "$TARGET"

mkdir -p "$TARGET/data"
chmod 700 "$TARGET/data" 2>/dev/null || true
echo "Déployé vers $TARGET"
