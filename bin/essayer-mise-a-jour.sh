#!/usr/bin/env bash
#
# Joue bin/mettre-a-jour.sh de bout en bout sur une installation jetable : refus, échec suivi d'un
# retour en arrière, réussite. Les « versions suivantes » sont fabriquées à partir de l'archive.
#
#   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=essai DB_USERNAME=root DB_PASSWORD=… \
#     ./bin/essayer-mise-a-jour.sh dist/club-o-clock-v1.2.0.zip
#
# Refuse une base qui contient déjà des tables.

set -euo pipefail

ARCHIVE="$(cd "$(dirname "${1:?Usage : $0 <archive.zip>}")" && pwd)/$(basename "$1")"
. "$(dirname "$0")/essai-commun.sh"

WORK="$(cd "$(mktemp -d)" && pwd -P)"
SERVER=""
cleanup() {
  local code=$?
  [ "$code" = 0 ] || tail -n 40 "$WORK/sortie.txt" "$WORK/serve.log" 2>/dev/null >&2 || true
  [ -z "$SERVER" ] || { kill "$SERVER" && wait "$SERVER"; } 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

SITE="$WORK/club-o-clock"
MIGRATION=2099_01_01_000000_essai_mise_a_jour

# --- Versions fabriquées -------------------------------------------------------------------------

publier() { # version, fonction qui modifie club-o-clock/ dans le dossier courant puis l'archive
  local zip="$WORK/releases/$1/club-o-clock-$1.zip"
  mkdir -p "$WORK/releases/$1" "$WORK/plus"
  cp "$ARCHIVE" "$zip"
  (cd "$WORK/plus" && "$2" "$zip")
  rm -rf "$WORK/plus"
  php -r 'echo hash_file("sha256", $argv[1]), "  ", basename($argv[1]), "\n";' "$zip" > "$zip.sha256"
}

# Une migration, un dossier de premier niveau en plus, un fichier en moins.
version_saine() {
  mkdir -p club-o-clock/database/migrations club-o-clock/nouveau-dossier
  cat > "club-o-clock/database/migrations/$MIGRATION.php" <<'PHP'
<?php

return new class extends Illuminate\Database\Migrations\Migration
{
    public function up(): void
    {
        Illuminate\Support\Facades\Schema::create('essai_mise_a_jour', fn ($table) => $table->id());
    }
};
PHP
  echo neuf > club-o-clock/nouveau-dossier/fichier.txt
  zip -qr "$1" club-o-clock
  zip -qd "$1" club-o-clock/README.md
}

version_cassee() {
  version_saine "$1"
  unzip -qo "$1" club-o-clock/routes/web.php
  printf "\nRoute::get('/login', fn () => abort(500))->name('login');\n" >> club-o-clock/routes/web.php
  zip -qr "$1" club-o-clock/routes/web.php
}

version_exigeante() {
  version_saine "$1"
  unzip -qo "$1" club-o-clock/site/verifier-hebergement.php
  sed "s/define('CLUBOCLOCK_PHP_MIN', '[^']*')/define('CLUBOCLOCK_PHP_MIN', '99.0.0')/" club-o-clock/site/verifier-hebergement.php > v
  mv v club-o-clock/site/verifier-hebergement.php
  zip -qr "$1" club-o-clock/site/verifier-hebergement.php
}

# --- Contrôles -----------------------------------------------------------------------------------

maj() { bin/mettre-a-jour.sh "$@" >"$WORK/sortie.txt" 2>&1 </dev/null; }
# Le menu ne s'ouvre que dans un terminal : on lui en donne un, et on tape les réponses à sa place.
menu() { # réponses séparées par des espaces
  printf '%s\n' $1 > "$WORK/reponses"
  python3 - "$WORK/reponses" >"$WORK/sortie.txt" 2>&1 <<'PY'
import os, pty, sys
pid, fd = pty.fork()
if pid == 0:
    os.execvp("bin/mettre-a-jour.sh", ["bin/mettre-a-jour.sh"])
os.write(fd, open(sys.argv[1], "rb").read())
try:
    while True:
        data = os.read(fd, 4096)
        if not data:
            break
        os.write(1, data)
except OSError:
    pass  # Linux signale ainsi la fin du terminal.
sys.exit(os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]))
PY
}
doit_reussir() { maj "$@" || fail "Échec inattendu : $*"; }
doit_echouer() { ! maj "$@" || fail "Aurait dû échouer : $*"; }
dit() { grep -qF -- "$1" "$WORK/sortie.txt" || fail "La sortie ne dit pas : $1"; }

# Tout le site sauf les journaux, les sessions et le travail du script : chemins et contenus.
photo() {
  find . \( -path ./storage/logs -o -path ./storage/framework -o -path ./storage/mise-a-jour -o -path ./storage/backups -o -path ./bootstrap/cache \) -prune \
    -o -type f -print0 | LC_ALL=C sort -z | xargs -0 shasum | shasum
}
intact() { [ "$(photo)" = "$AVANT" ] || fail "Des fichiers ont changé : $1"; }

ouvert() {
  local code
  code="$(curl -s -o "$WORK/login.html" -w '%{http_code}' "http://127.0.0.1:$PORT/login")"
  [ "$code" = 200 ] || fail "/login répond $code ($1)"
  grep -q '/build/assets/' "$WORK/login.html" || fail "/login ne charge pas le front compilé ($1)"
}
ferme() { [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/login")" = 503 ] || fail "Le site devrait être en maintenance ($1)"; }

sql() {
  (cd "$SITE" && php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo json_encode(Illuminate\Support\Facades\DB::select($argv[1]));' "$1")
}
table_presente() { [ "$(sql "show tables like 'essai_mise_a_jour'")" != "[]" ]; }
adherents() { sql "select count(*) as n from users"; }
creer_compte() {
  php artisan club:create-admin "$1" --first-name=Essai --last-name=Archive --password="$(php -r 'echo bin2hex(random_bytes(12));')" >/dev/null
}

# --- Installation de départ ----------------------------------------------------------------------

unzip -q "$ARCHIVE" -d "$WORK"
cd "$SITE"
preparer_instance
php artisan club:install --no-interaction >/dev/null
creer_compte essai@exemple.fr
echo "ajouté par le club" > public/fichier-du-club.txt
echo "donnée du club" > storage/app/public/logo.txt
cp .env "$WORK/env-avant"

echo "→ Fabrication des versions suivantes"
publier v9.0.0 version_saine
publier v9.0.1 version_cassee
publier v9.0.2 version_exigeante
mkdir -p "$WORK/releases/v9.0.3"
cp "$WORK/releases/v9.0.0/club-o-clock-v9.0.0.zip" "$WORK/releases/v9.0.3/club-o-clock-v9.0.3.zip"
echo "$(printf '0%.0s' $(seq 64))  club-o-clock-v9.0.3.zip" > "$WORK/releases/v9.0.3/club-o-clock-v9.0.3.zip.sha256"
export CLUBOCLOCK_RELEASES="file://$WORK/releases"

# Serveur lancé hors du site : ses dossiers vont changer de place.
cat > "$WORK/routeur.php" <<PHP
<?php
\$f = '$SITE/public'.parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_file(\$f)) { readfile(\$f); return; }
\$_SERVER['SCRIPT_NAME'] = '/index.php';
\$_SERVER['SCRIPT_FILENAME'] = '$SITE/public/index.php';
require '$SITE/public/index.php';
PHP
(cd "$WORK" && exec php -d opcache.enable=0 -S "127.0.0.1:$PORT" "$WORK/routeur.php") >"$WORK/serve.log" 2>&1 &
SERVER=$!
for _ in $(seq 1 20); do
  curl -s -o /dev/null "http://127.0.0.1:$PORT/login" && break
  sleep 0.5
done
ouvert "installation de départ"
AVANT="$(photo)"

# --- Ce qui doit être refusé sans rien toucher ---------------------------------------------------

echo "→ Empreinte fausse"
doit_echouer --oui v9.0.3
dit "L'empreinte ne correspond pas"
intact "empreinte fausse"; ouvert "empreinte fausse"

echo "→ Version introuvable"
doit_echouer --oui v9.9.9
dit "Téléchargement impossible"

echo "→ Serveur insuffisant pour la nouvelle version"
doit_echouer --oui v9.0.2
dit "ne remplit pas les conditions"
intact "serveur insuffisant"; ouvert "serveur insuffisant"

echo "→ Sans terminal ni --oui"
doit_echouer v9.0.0
dit "Confirmation impossible"
intact "sans confirmation"

echo "→ Menu : quitter, choix impossible, refus à la confirmation, essai à blanc"
menu "3 q" || fail "Quitter le menu devrait réussir"
dit "Choix inconnu."
! grep -qF "Revenir à la version d'avant" "$WORK/sortie.txt" || fail "Le menu propose un retour impossible"
! menu "1 v9.0.0 n" || fail "Un refus devrait arrêter la mise à jour"
dit "Rien n'a été modifié."
menu "2 v9.0.0" || fail "Essai à blanc par le menu"
dit "Essai terminé"
doit_echouer
dit "ouvre un menu"
intact "menu"; ouvert "menu"

echo "→ Essai à blanc"
doit_reussir --essai v9.0.0
dit "public/fichier-du-club.txt"
dit "README.md"
intact "essai à blanc"; ouvert "essai à blanc"

echo "→ Sauvegarde impossible"
mv storage/backups "$WORK/backups" 2>/dev/null || true
: > storage/backups
doit_echouer --oui v9.0.0
dit "mise à jour abandonnée"
dit "Le site est rouvert"
rm storage/backups
[ ! -d "$WORK/backups" ] || mv "$WORK/backups" storage/backups
intact "sauvegarde impossible"; ouvert "sauvegarde impossible"
! table_presente || fail "Migration jouée sans sauvegarde"

# --- Échange des fichiers interrompu --------------------------------------------------------------

# Un faux « mv » qui, au 12e appel, échoue une fois ou tue le script.
mkdir "$WORK/faux"
cat > "$WORK/faux/mv" <<'MV'
#!/bin/sh
n=$(($(cat "$COMPTEUR") + 1))
echo "$n" > "$COMPTEUR"
if [ "$n" = 12 ]; then
  [ "$PANNE" = tuer ] && kill -9 "$PPID"
  exit 1
fi
exec /bin/mv "$@"
MV
chmod +x "$WORK/faux/mv"
export COMPTEUR="$WORK/compteur"

echo "→ Un fichier ne peut pas être remplacé : retour automatique"
echo 0 > "$COMPTEUR"
! PANNE=echec PATH="$WORK/faux:$PATH" maj --oui v9.0.0 || fail "Aurait dû échouer : mv en panne"
dit "Les anciens ont été remis"
dit "Le site est rouvert"
intact "échange impossible"; ouvert "échange impossible"

echo "→ Script tué au milieu de l'échange"
echo 0 > "$COMPTEUR"
! PANNE=tuer PATH="$WORK/faux:$PATH" maj --oui v9.0.0 || fail "Aurait dû être tué"
[ ! -e artisan ] || fail "L'échange n'a pas été interrompu au milieu : l'essai ne prouve rien"
bash storage/mise-a-jour/ancien/bin/mettre-a-jour.sh --annuler --oui >"$WORK/sortie.txt" 2>&1 </dev/null || fail "Retour impossible après un arrêt brutal"
intact "arrêt brutal"; ouvert "arrêt brutal"

# --- Échec après l'échange, puis retour ----------------------------------------------------------

echo "→ Nouvelle version cassée : le site reste fermé"
doit_echouer --oui v9.0.1
dit "répond 500"
dit "--annuler"
ferme "version cassée"
table_presente || fail "La migration de v9.0.1 n'a pas été jouée"
doit_echouer --oui v9.0.0
dit "n'est pas terminée"

echo "→ Reprise, toujours cassée, puis retour en arrière"
! menu 1 || fail "La reprise aurait dû échouer"
dit "n'est pas terminée"
dit "Reprendre la mise à jour interrompue"
echo "après la sauvegarde" > storage/app/public/trop-tard.txt
doit_reussir --annuler --oui
ouvert "retour en arrière"
! table_presente || fail "La base n'est pas revenue en arrière"
intact "retour en arrière"
[ "$(readlink public/storage)" = ../storage/app/public ] || fail "Lien public/storage perdu"
php artisan migrate:status --pending --no-interaction >/dev/null

# --- Réussite ------------------------------------------------------------------------------------

echo "→ Mise à jour réussie"
doit_reussir --oui --garder=public/fichier-du-club.txt 9.0.0
dit "Version v9.0.0 en place"
dit "Page de connexion : 200."
ouvert "mise à jour"
table_presente || fail "Migration non jouée"
cmp .env "$WORK/env-avant" || fail "Le .env a changé"
[ -f nouveau-dossier/fichier.txt ] || fail "Nouveau dossier absent"
[ ! -e README.md ] || fail "Un fichier retiré de la version est resté"
[ "$(cat public/fichier-du-club.txt)" = "ajouté par le club" ] || fail "--garder n'a rien gardé"
[ "$(cat public/storage/logo.txt)" = "donnée du club" ] || fail "Fichiers du club perdus"

echo "→ Version plus ancienne refusée"
mkdir -p "$WORK/releases/v1.0.0"
cp "$ARCHIVE" "$WORK/releases/v1.0.0/club-o-clock-v1.0.0.zip"
php -r 'echo hash_file("sha256", $argv[1]), "\n";' "$ARCHIVE" > "$WORK/releases/v1.0.0/club-o-clock-v1.0.0.zip.sha256"
doit_echouer --oui v1.0.0
dit "plus ancienne"
ouvert "version plus ancienne"

echo "→ Retour en arrière après une mise à jour réussie"
UN="$(adherents)"
creer_compte second@exemple.fr
[ "$(adherents)" != "$UN" ] || fail "Second compte non créé"
menu "3 o" || fail "Retour en arrière par le menu"
ouvert "second retour"
intact "second retour"
[ "$(adherents)" = "$UN" ] || fail "La base n'est pas celle de la sauvegarde"
[ ! -e nouveau-dossier ] || fail "Un dossier de la version annulée est resté"
doit_echouer --annuler --oui
dit "Aucune mise à jour à annuler"

echo "✓ Mise à jour, échec et retour en arrière conformes."
