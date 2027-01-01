#!/usr/bin/env bash
#
# Étapes communes aux essais d'archive (essayer-archive.sh, essayer-mise-a-jour.sh) : à inclure, pas
# à lancer. Attend ARCHIVE et les variables DB_*, et ne travaille que sur une base VIDE.

: "${DB_CONNECTION:?mysql ou mariadb}" "${DB_HOST:?}" "${DB_PORT:?}" "${DB_DATABASE:?}" "${DB_USERNAME:?}" "${DB_PASSWORD?}"
PORT="${PORT_ESSAI:-8123}"

fail() { echo "✗ $1" >&2; exit 1; }

# Contrôle de la base, puis .env d'un club. À jouer depuis le dossier de l'archive décompressée.
preparer_instance() {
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
}
