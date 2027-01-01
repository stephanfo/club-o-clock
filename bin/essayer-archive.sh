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
: "${DB_CONNECTION:?mysql ou mariadb}" "${DB_HOST:?}" "${DB_PORT:?}" "${DB_DATABASE:?}" "${DB_USERNAME:?}" "${DB_PASSWORD?}"
PORT="${PORT_ESSAI:-8123}"

WORK="$(mktemp -d)"
SERVER=""
cleanup() {
  [ -z "$SERVER" ] || kill "$SERVER" 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

fail() { echo "✗ $1" >&2; exit 1; }

echo "→ Empreinte"
(cd "$(dirname "$ARCHIVE")" && if command -v sha256sum >/dev/null; then sha256sum -c "$ARCHIVE.sha256"; else shasum -a 256 -c "$ARCHIVE.sha256"; fi)

echo "→ Contenu"
unzip -q "$ARCHIVE" -d "$WORK"
cd "$WORK/club-o-clock"
for f in .htaccess public/.htaccess .env.example artisan cron.php LICENSE vendor/autoload.php public/build/manifest.json public/build/.front-stamp.json public/vendor/livewire site/verifier-hebergement.php storage/framework/views; do
  [ -e "$f" ] || fail "Il manque $f"
done
for f in .env .git .github tests docker node_modules tmp public/storage public/hot vendor/phpunit; do
  [ ! -e "$f" ] || fail "$f ne devrait pas être dans l'archive"
done
[ -z "$(find storage -type f ! -name .gitignore)" ] || fail "storage/ contient des données"

echo "→ Base vide"
TABLES="$(php -r '
  $p = new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
  echo $p->query("select count(*) from information_schema.tables where table_schema = database()")->fetchColumn();')"
[ "$TABLES" = "0" ] || fail "La base $DB_DATABASE contient déjà $TABLES table(s) : essai refusé."

sed -e "s|^APP_ENV=.*|APP_ENV=production|" -e "s|^APP_DEBUG=.*|APP_DEBUG=false|" \
    -e "s|^APP_URL=.*|APP_URL=http://127.0.0.1:$PORT|" \
    -e '/^DB_\(HOST\|PORT\|DATABASE\|USERNAME\|PASSWORD\|CONNECTION\)=/d' .env.example > .env
{
  echo
  echo "DB_CONNECTION=$DB_CONNECTION"
  echo "DB_HOST=$DB_HOST"
  echo "DB_PORT=$DB_PORT"
  echo "DB_DATABASE=$DB_DATABASE"
  echo "DB_USERNAME=$DB_USERNAME"
  echo "DB_PASSWORD=\"$DB_PASSWORD\""
} >> .env
# Une variable d'environnement l'emporterait sur le .env : l'essai ne prouverait plus rien.
unset DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD APP_ENV APP_KEY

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
