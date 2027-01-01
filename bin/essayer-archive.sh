#!/usr/bin/env bash
#
# Installe l'archive comme le ferait un club, sur une base VIDE, et vérifie que l'application répond.
# N'appelle ni Composer ni npm : c'est tout l'objet de l'essai.
#
#   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=essai DB_USERNAME=root DB_PASSWORD=… \
#     ./bin/essayer-archive.sh dist/club-o-clock-v1.2.0.zip
#
# Refuse une base qui contient déjà des tables.

set -euo pipefail

ARCHIVE="$(cd "$(dirname "${1:?Usage : $0 <archive.zip>}")" && pwd)/$(basename "$1")"
. "$(dirname "$0")/essai-commun.sh"

WORK="$(mktemp -d)"
SERVER=""
cleanup() {
  [ -z "$SERVER" ] || kill "$SERVER" 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

echo "→ Empreinte"
(cd "$(dirname "$ARCHIVE")" && if command -v sha256sum >/dev/null; then sha256sum -c "$ARCHIVE.sha256"; else shasum -a 256 -c "$ARCHIVE.sha256"; fi)

echo "→ Contenu"
unzip -q "$ARCHIVE" -d "$WORK"
cd "$WORK/club-o-clock"
for f in .htaccess public/.htaccess .env.example artisan cron.php LICENSE vendor/autoload.php bin/mettre-a-jour.sh public/build/manifest.json public/build/.front-stamp.json public/vendor/livewire site/verifier-hebergement.php storage/framework/views; do
  [ -e "$f" ] || fail "Il manque $f"
done
[ -x bin/mettre-a-jour.sh ] || fail "bin/mettre-a-jour.sh n'est pas exécutable"
for f in .env .git .github tests docker node_modules tmp public/storage public/hot vendor/phpunit; do
  [ ! -e "$f" ] || fail "$f ne devrait pas être dans l'archive"
done
[ -z "$(find storage -type f ! -name .gitignore)" ] || fail "storage/ contient des données"

preparer_instance

echo "→ Première installation"
php artisan club:install --no-interaction
php artisan club:create-admin essai@exemple.fr --first-name=Essai --last-name=Archive --password="$(php -r 'echo bin2hex(random_bytes(12));')"

echo "→ Seconde exécution : rien ne doit changer"
cp .env "$WORK/env-avant"
php artisan club:install --no-interaction
cmp .env "$WORK/env-avant" || fail "La seconde exécution a modifié le .env"

php artisan front:check-drift
php artisan migrate:status --pending --no-interaction

echo "→ Page de connexion"
php artisan serve --host=127.0.0.1 --port="$PORT" >"$WORK/serve.log" 2>&1 &
SERVER=$!
for _ in $(seq 1 20); do
  CODE="$(curl -s -o "$WORK/login.html" -w '%{http_code}' "http://127.0.0.1:$PORT/login" || true)"
  [ "$CODE" = "000" ] || break
  sleep 0.5
done
[ "$CODE" = "200" ] || { tail -20 "$WORK/serve.log" storage/logs/*.log 2>/dev/null >&2; fail "/login répond $CODE"; }
grep -q '/build/assets/' "$WORK/login.html" || fail "/login ne charge pas le front compilé"

echo "✓ Archive installable."
