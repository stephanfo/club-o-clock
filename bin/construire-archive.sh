#!/usr/bin/env bash
#
# Construit l'archive prête à déployer : code, dépendances PHP et front compilé, sans rien à
# installer sur le poste du club.
#
#   ./bin/construire-archive.sh v1.2.0          depuis le tag v1.2.0
#   ./bin/construire-archive.sh essai HEAD      depuis une autre révision, pour un essai
#
# Produit dist/club-o-clock-<version>.zip et son empreinte .sha256. Demande git, PHP, Composer,
# Node et zip. Le workflow .github/workflows/release.yml joue CE script : ce qui sort d'ici est ce
# que les clubs téléchargent.
#
# L'arbre part de `git archive`, jamais du dossier de travail : ni .env, ni données de storage/, ni
# dump de tmp/ ne peuvent donc entrer dans l'archive.

set -euo pipefail

cd "$(dirname "$0")/.."

VERSION="${1:?Usage : $0 <version> [révision git]}"
REVISION="${2:-$VERSION}"

if [[ ! "$VERSION" =~ ^[A-Za-z0-9._-]+$ ]]; then
  echo "Version refusée : $VERSION" >&2
  exit 1
fi

OUT="$PWD/dist"
NAME="club-o-clock-$VERSION"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
TREE="$WORK/club-o-clock"

echo "→ Export de $REVISION"
mkdir "$TREE"
git archive --format=tar "$REVISION" | tar -x -C "$TREE"

cd "$TREE"

echo "→ Dépendances PHP, sans les outils de développement"
composer install --no-dev --optimize-autoloader --prefer-dist --no-interaction --no-progress

# Servis en statique : sur OVH, la route PHP de Livewire casse en HTTP/2 (INSTALL §5.3).
echo "→ Fichiers publics de Livewire"
php artisan vendor:publish --tag=livewire:assets --force

# `npm run build` tamponne le bundle : front:check-drift reste jouable une fois sur le serveur.
echo "→ Compilation du front"
npm ci --no-audit --no-fund
npm run build
php artisan front:check-drift

# vite.config.js, package.json, package-lock.json et resources/ RESTENT : l'empreinte du front se
# calcule sur eux. site/verifier-hebergement.php aussi, club:install réutilise ses contrôles.
echo "→ Retrait de ce qui ne sert qu'à développer"
rm -rf node_modules tests docker .github
# bin/mettre-a-jour.sh RESTE : c'est lui qui installera la version suivante.
find bin -mindepth 1 ! -name mettre-a-jour.sh -delete
rm -f .editorconfig .gitattributes .npmrc CLAUDE.md phpstan.neon phpstan-baseline.neon phpunit.xml
find doc -mindepth 1 -maxdepth 1 ! -name INSTALL.md -exec rm -rf {} +
find site -mindepth 1 -maxdepth 1 ! -name verifier-hebergement.php -exec rm -rf {} +
# Journaux et caches écrits par les commandes ci-dessus.
find storage -type f ! -name .gitignore -delete

chmod -R u=rwX,go=rX .

echo "→ Compression"
mkdir -p "$OUT"
rm -f "$OUT/$NAME.zip" "$OUT/$NAME.zip.sha256"
cd "$WORK"
zip -qr -X "$OUT/$NAME.zip" club-o-clock

# Chemin nu dans l'empreinte, pour que `sha256sum -c` marche dans n'importe quel dossier.
cd "$OUT"
if command -v sha256sum >/dev/null; then
  sha256sum "$NAME.zip" > "$NAME.zip.sha256"
else
  shasum -a 256 "$NAME.zip" > "$NAME.zip.sha256"
fi

echo "→ dist/$NAME.zip ($(du -h "$NAME.zip" | cut -f1 | tr -d ' '))"
