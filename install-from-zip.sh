#!/bin/bash
# Installe / met à jour l'application depuis un ZIP déposé sur le serveur.
# Usage : bash install-from-zip.sh [chemin/du/fichier.zip]
# Ne supprime rien sur place ; data/ et config.local.php ne sont jamais écrasés.
set -euo pipefail

SITE="cle.glocal-innov.com"
ZIP="${1:-}"
if [ -z "$ZIP" ]; then
  ZIP=$(ls -t "$HOME"/Protection_HTML/*.zip 2>/dev/null | head -n 1 || true)
fi
if [ -z "$ZIP" ] || [ ! -f "$ZIP" ]; then
  echo "ERREUR : ZIP introuvable. Déposez-le dans ~/Protection_HTML/ ou passez son chemin en argument." >&2
  exit 1
fi

TARGET="${DEPLOY_TARGET:-}"
if [ -z "$TARGET" ]; then
  for d in "$HOME/$SITE" "$HOME/public_html/$SITE" "$HOME/public_html/cle"; do
    if [ -d "$d" ]; then TARGET="$d"; break; fi
  done
fi
if [ -z "$TARGET" ] || [ ! -d "$TARGET" ]; then
  echo "ERREUR : dossier du sous-domaine introuvable. Lancez : DEPLOY_TARGET=/chemin bash $0" >&2
  exit 1
fi

TMP=$(mktemp -d)
trap '[ -n "${TMP:-}" ] && rm -rf -- "$TMP"' EXIT
unzip -q -o "$ZIP" -d "$TMP"

# Le ZIP peut contenir un dossier racine unique (ex. export GitHub).
SRC="$TMP"
if [ ! -f "$SRC/index.php" ]; then
  first=$(find "$TMP" -mindepth 1 -maxdepth 1 -type d | head -n 1)
  if [ -n "$first" ] && [ -f "$first/index.php" ]; then SRC="$first"; fi
fi
if [ ! -f "$SRC/index.php" ] || [ ! -d "$SRC/src" ]; then
  echo "ERREUR : ce ZIP ne ressemble pas à l'application (index.php / src/ absents)." >&2
  exit 1
fi

(cd "$SRC" && tar -c \
  --exclude='./.git' --exclude='./.github' --exclude='./tests' --exclude='./README.md' \
  --exclude='./.cpanel.yml' --exclude='./.cpanel-deploy.sh' --exclude='./install-from-zip.sh' --exclude='./.gitignore' \
  --exclude='./config.local.php' --exclude='./data/*' . ) | tar -x -C "$TARGET"

find "$TARGET" -path "$TARGET/data" -prune -o -type d -exec chmod 755 {} +
find "$TARGET" -path "$TARGET/data" -prune -o -type f ! -name config.local.php -exec chmod 644 {} +
mkdir -p "$TARGET/data"
chmod 700 "$TARGET/data"

echo "OK : application installée dans $TARGET"
echo "Ouvrez https://$SITE/ puis créez votre mot de passe administrateur."
