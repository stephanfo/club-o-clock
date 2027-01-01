#!/usr/bin/env bash
#
# Met à jour l'instance depuis l'archive d'une release (INSTALL §9.2).
#
#   bin/mettre-a-jour.sh                     ouvre un menu
#   bin/mettre-a-jour.sh v1.3.0              met à jour
#   bin/mettre-a-jour.sh --essai v1.3.0      montre ce qui changerait, sans rien modifier
#   bin/mettre-a-jour.sh --reprendre         relance la fin d'une mise à jour interrompue
#   bin/mettre-a-jour.sh --annuler           revient à la version d'avant, base comprise
#
# Options :
#   --oui                 ne demande pas de confirmation
#   --garder=CHEMIN       conserve un fichier ou un dossier ajouté par le club (répétable)
#   --archive=FICHIER     utilise une archive déjà téléchargée, avec son .sha256 à côté
#   PHP=/chemin/vers/php  PHP à utiliser, si `php` n'est pas le bon
#
# Partage du travail : ce script est celui de la version EN PLACE. Il vérifie, sauvegarde et échange
# les fichiers, puis passe la main à `php artisan club:update`, celui de la NOUVELLE version.
#
# Il se remplace lui-même en cours de route. Tout est donc dans des fonctions, lues en entier avant
# l'appel de la dernière ligne. Compatible bash 3.2. Ne demande que PHP, et curl ou wget.

set -u

# Entrées de premier niveau qui appartiennent au club ou à l'hébergeur : jamais déplacées.
GARDES=".env .git .ovhconfig .user.ini .well-known storage"

usage() { sed -n '3,15p' "$RACINE/bin/mettre-a-jour.sh" | sed 's/^# \{0,1\}//'; }
dire() { printf '%s\n' "$*"; }
etape() { printf '\n→ %s\n' "$*"; }
echouer() { printf '\n✗ %s\n' "$*" >&2; exit 1; }
existe() { [ -e "$1" ] || [ -L "$1" ]; }

confirmer() {
  [ "$OUI" = 1 ] && return 0
  [ -t 0 ] || echouer "Confirmation impossible sans terminal. Ajoute --oui pour accepter d'avance."
  printf '\n%s [o/N] ' "$1"
  local reponse=""
  read -r reponse || true
  case "$reponse" in
    o | O | oui | Oui | OUI) ;;
    *) dire "Rien n'a été modifié."; exit 1 ;;
  esac
}

verrouiller() {
  mkdir -p "$TRAVAIL" && chmod 700 "$TRAVAIL" || echouer "Impossible d'écrire dans storage/."
  [ -f "$TRAVAIL/.htaccess" ] || echo 'Require all denied' > "$TRAVAIL/.htaccess"

  if ! mkdir "$TRAVAIL/verrou" 2>/dev/null; then
    local pid
    pid="$(cat "$TRAVAIL/verrou/pid" 2>/dev/null || true)"
    if [ -z "$pid" ] || kill -0 "$pid" 2>/dev/null; then
      echouer "Une mise à jour est déjà en cours. Si ce n'est pas le cas, supprime le dossier storage/mise-a-jour/verrou."
    fi
  fi
  echo $$ > "$TRAVAIL/verrou/pid"
  VERROU=1
}

# Joué à toute sortie, prévue ou non. PHASE dit ce que le site a subi.
a_la_sortie() {
  local code=$?
  trap - EXIT
  if [ "$PHASE" = avant ]; then
    rm -rf "$TRAVAIL/nouveau" "$TRAVAIL/telechargement"
    if [ "$FERME_ICI" = 1 ]; then
      "$PHP" artisan up >/dev/null 2>&1 && dire "Le site est rouvert, dans sa version d'avant."
    fi
  elif [ "$PHASE" = apres ]; then
    dire ""
    dire "Le site reste en maintenance. Deux sorties possibles :"
    dire "  bin/mettre-a-jour.sh --annuler      revient à la version d'avant, base comprise"
    dire "  bin/mettre-a-jour.sh --reprendre    relance la fin, une fois la cause corrigée"
  elif [ "$PHASE" = annulation ]; then
    dire ""
    dire "Le retour en arrière n'est pas terminé, et le site reste en maintenance."
    dire "Corrige la cause ci-dessus, puis relance : bin/mettre-a-jour.sh --annuler"
  fi
  [ "$VERROU" = 1 ] && rm -rf "$TRAVAIL/verrou"
  exit "$code"
}

verifier_poste() {
  # Pour --annuler, artisan peut manquer : un arrêt brutal pendant l'échange l'a laissé dans ancien/.
  [ -f .env ] && { [ -f artisan ] || [ "$ACTION" = annuler ]; } \
    || echouer "Aucune instance installée dans $RACINE (artisan ou .env manquant)."
  command -v "$PHP" >/dev/null 2>&1 || echouer "PHP introuvable ($PHP). Indique-le : PHP=/chemin/vers/php bin/mettre-a-jour.sh …"
  "$PHP" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' \
    || echouer "$PHP est trop ancien : il faut PHP 8.3. Indique le bon : PHP=/chemin/vers/php bin/mettre-a-jour.sh …"
  "$PHP" -r 'exit(class_exists("ZipArchive") ? 0 : 1);' || echouer "L'extension PHP zip manque en ligne de commande."
  local outil
  for outil in comm cp find grep mkdir mktemp mv rm sed sort; do
    command -v "$outil" >/dev/null 2>&1 || echouer "La commande $outil manque sur ce serveur."
  done
}

telecharger() { # url, fichier
  if command -v curl >/dev/null 2>&1; then
    curl -fsSL --retry 2 -o "$2" "$1"
  elif command -v wget >/dev/null 2>&1; then
    wget -q -O "$2" "$1"
  else
    echouer "Ni curl ni wget sur ce serveur. Transfère l'archive et son .sha256, puis ajoute --archive=FICHIER."
  fi
}

obtenir_archive() {
  local nom="club-o-clock-$VERSION.zip"
  rm -rf "$TRAVAIL/telechargement" "$TRAVAIL/nouveau"
  mkdir "$TRAVAIL/telechargement" "$TRAVAIL/nouveau" || echouer "Impossible d'écrire dans $TRAVAIL."

  if [ -z "$ARCHIVE" ]; then
    etape "Téléchargement de $VERSION"
    ARCHIVE="$TRAVAIL/telechargement/$nom"
    telecharger "$RELEASES/$VERSION/$nom" "$ARCHIVE" \
      && telecharger "$RELEASES/$VERSION/$nom.sha256" "$ARCHIVE.sha256" \
      || echouer "Téléchargement impossible : $RELEASES/$VERSION/$nom. La version existe-t-elle ?"
  fi

  etape "Vérification de l'archive"
  [ -f "$ARCHIVE" ] || echouer "Archive introuvable : $ARCHIVE"
  [ -f "$ARCHIVE.sha256" ] || echouer "Empreinte introuvable : $ARCHIVE.sha256"
  # Empreinte et décompression par PHP : ni sha256sum ni unzip à supposer.
  "$PHP" -r '
    $attendue = strtolower(substr(trim((string) file_get_contents($argv[1].".sha256")), 0, 64));
    exit(strlen($attendue) === 64 && hash_equals($attendue, hash_file("sha256", $argv[1])) ? 0 : 1);
  ' "$ARCHIVE" || echouer "L'empreinte ne correspond pas : archive incomplète ou modifiée. Ne l'utilise pas."
  dire "Empreinte conforme."

  "$PHP" -r '
    $zip = new ZipArchive;
    exit($zip->open($argv[1]) === true && $zip->extractTo($argv[2]) && $zip->close() ? 0 : 1);
  ' "$ARCHIVE" "$TRAVAIL/nouveau" || echouer "Décompression impossible : espace disque insuffisant ?"
  rm -rf "$TRAVAIL/telechargement"
  NOUVEAU="$TRAVAIL/nouveau/club-o-clock"
  [ -d "$NOUVEAU" ] || echouer "Cette archive n'est pas celle de Club'O'Clock."
  chmod -R u=rwX,go=rX "$NOUVEAU" && chmod +x "$NOUVEAU"/bin/*.sh 2>/dev/null
}

verifier_archive() {
  local f manquantes
  for f in artisan vendor/autoload.php public/index.php public/build/manifest.json bin/mettre-a-jour.sh \
    app/Console/Commands/UpdateCommand.php database/migrations site/verifier-hebergement.php storage; do
    [ -e "$NOUVEAU/$f" ] || echouer "Archive inutilisable par ce script : il y manque $f."
  done
  [ ! -e "$NOUVEAU/.env" ] || echouer "L'archive contient un .env : ce n'est pas une archive de release."

  # Une migration en place mais inconnue de l'archive : on reculerait, avec une base trop récente.
  manquantes="$(cd database/migrations && for f in *.php; do [ -e "$NOUVEAU/database/migrations/$f" ] || echo "$f"; done)"
  [ -z "$manquantes" ] || echouer "$VERSION est plus ancienne que la version en place. Pour revenir en arrière : --annuler."

  "$PHP" "$NOUVEAU/vendor/autoload.php" >/dev/null 2>&1 \
    || echouer "La version $VERSION demande un PHP plus récent que $("$PHP" -r 'echo PHP_VERSION;')."
  # Exigences de la NOUVELLE version, lues dans son propre code.
  "$PHP" -r '
    define("CLUBOCLOCK_CONTROLES_SEULS", true);
    require $argv[1]."/site/verifier-hebergement.php";
    $ko = 0;
    foreach (cluboclock_controles(cluboclock_etat($argv[2])) as $c) {
      if ($c["etat"] === "echec") { $ko = 1; echo $c["nom"], " : ", $c["message"], "\n"; }
    }
    exit($ko);
  ' "$NOUVEAU" "$RACINE" || echouer "Le serveur ne remplit pas les conditions de la version $VERSION."
}

# Ce que le club ou l'hébergeur a posé DANS un dossier qui va être remplacé.
reporter_gardes() {
  local chemin
  for chemin in public/storage public/.user.ini public/.well-known ${GARDER[@]+"${GARDER[@]}"}; do
    existe "$chemin" || continue
    mkdir -p "$NOUVEAU/$(dirname "$chemin")" && rm -rf "${NOUVEAU:?}/$chemin" \
      && cp -RPp "$chemin" "$NOUVEAU/$chemin" || echouer "Impossible de conserver $chemin."
  done
}

lister_fichiers() { # dossier
  (cd "$1" && find . \( -path ./storage -o -path ./.git -o -path ./.well-known -o -path ./bootstrap/cache \) -prune \
    -o \( -type f -o -type l \) -print) | sed 's|^\./||' | grep -vxE '\.env|\.ovhconfig|\.user\.ini' | LC_ALL=C sort
}

montrer_changements() {
  local retires="$TRAVAIL/fichiers-retires.txt" visibles total
  lister_fichiers "$RACINE" > "$TRAVAIL/avant.txt"
  lister_fichiers "$NOUVEAU" > "$TRAVAIL/apres.txt"
  LC_ALL=C comm -23 "$TRAVAIL/avant.txt" "$TRAVAIL/apres.txt" > "$retires"
  rm -f "$TRAVAIL/avant.txt" "$TRAVAIL/apres.txt"

  etape "Fichiers absents de $VERSION, qui seront retirés"
  visibles="$(grep -vE '^(vendor|node_modules|public/build|public/vendor)/' "$retires" || true)"
  if [ -n "$visibles" ]; then
    printf '%s\n' "$visibles" | sed -n '1,40p' | sed 's/^/  /'
    total="$(printf '%s\n' "$visibles" | grep -c '')"
    [ "$total" -le 40 ] || dire "  … et $((total - 40)) autres."
    dire "Si l'un d'eux a été ajouté par le club, conserve-le avec --garder=CHEMIN."
  else
    dire "  aucun"
  fi
  total="$(grep -cE '^(vendor|node_modules|public/build|public/vendor)/' "$retires" || true)"
  [ "$total" = 0 ] || dire "Et $total fichiers de dépendances ou de front compilé, remplacés par les nouveaux."
  dire "Liste complète : storage/mise-a-jour/fichiers-retires.txt"

  local f
  for f in .htaccess public/.htaccess; do
    if [ -f "$f" ] && [ -f "$NOUVEAU/$f" ] && ! cmp -s "$f" "$NOUVEAU/$f"; then
      dire "⚠ $f diffère de celui de $VERSION et sera remplacé. Si le club l'a modifié : --garder=$f"
    fi
  done
}

est_garde() {
  local g
  for g in $GARDES; do [ "$1" = "$g" ] && return 0; done
  return 1
}

premier_niveau() { # dossier
  local e
  (cd "$1" && for e in * .[!.]* ..?*; do
    existe "$e" && ! est_garde "$e" && printf '%s\n' "$e"
  done)
  return 0
}

# Remet les anciens fichiers, quel que soit l'endroit où l'échange s'est arrêté. Rejouable.
remettre_anciens() {
  local e
  mkdir -p "$TRAVAIL/nouveau/club-o-clock" || return 1
  while IFS= read -r e; do
    # Encore dans nouveau/, ou déjà revenu : ce qui est en place est l'ancien fichier.
    if ! existe "$TRAVAIL/nouveau/club-o-clock/$e" && existe "$RACINE/$e"; then
      mv "$RACINE/$e" "$TRAVAIL/nouveau/club-o-clock/$e" || return 1
    fi
  done < "$TRAVAIL/nouvelles"
  while IFS= read -r e; do
    if existe "$TRAVAIL/ancien/$e"; then
      mv "$TRAVAIL/ancien/$e" "$RACINE/$e" || return 1
    fi
  done < "$TRAVAIL/anciennes"
}

echanger_fichiers() {
  local e
  while IFS= read -r e; do
    mv "$RACINE/$e" "$TRAVAIL/ancien/$e" || return 1
  done < "$TRAVAIL/anciennes"
  while IFS= read -r e; do
    mv "$NOUVEAU/$e" "$RACINE/$e" || return 1
  done < "$TRAVAIL/nouvelles"
}

oublier_etat() { rm -f "$TRAVAIL/nouvelles" "$TRAVAIL/anciennes" "$TRAVAIL/sauvegarde" "$TRAVAIL/version" "$TRAVAIL/deja-ferme" "$TRAVAIL/en-cours"; }

fermer_site() {
  etape "Mise en maintenance"
  if [ -f storage/framework/down ]; then
    dire "Le site était déjà en maintenance."
    return
  fi
  # Page rendue d'avance : elle s'affiche même pendant que les fichiers changent de place.
  if ! "$PHP" artisan down --render=errors::503 --retry=60; then
    # Une version installée qui ne démarre plus ne doit pas empêcher d'en sortir.
    [ "$ACTION" = annuler ] && echo '{"status":503,"retry":60}' > storage/framework/down \
      || echouer "Mise en maintenance impossible."
  fi
  FERME_ICI=1
}

finir() {
  etape "Nouvelle version : php artisan club:update"
  "$PHP" artisan club:update --sauvegarde="$(cat "$TRAVAIL/sauvegarde")" --ansi || exit 1
  if [ -f "$TRAVAIL/deja-ferme" ]; then
    dire "Le site était en maintenance avant la mise à jour : il le reste. Pour l'ouvrir : php artisan up"
  else
    "$PHP" artisan up || exit 1
  fi
  rm -f "$TRAVAIL/en-cours"
  rm -rf "$TRAVAIL/nouveau"
  PHASE=fini
  dire ""
  dire "✓ Version $(cat "$TRAVAIL/version") en place."
  dire "L'ancienne est gardée jusqu'à la prochaine mise à jour. Pour y revenir : bin/mettre-a-jour.sh --annuler"
}

mettre_a_jour() {
  [ ! -f "$TRAVAIL/en-cours" ] || echouer "La mise à jour précédente n'est pas terminée. Lance d'abord --reprendre ou --annuler."
  [ -f app/Console/Commands/BackupCommand.php ] \
    || echouer "La version en place ne sait pas se sauvegarder : fais cette mise à jour à la main (INSTALL §9.2)."
  [ -w . ] || echouer "Le dossier $RACINE n'est pas modifiable par ce compte."
  PHASE=avant

  obtenir_archive
  verifier_archive
  reporter_gardes
  montrer_changements

  if [ "$ESSAI" = 1 ]; then
    dire ""
    dire "Essai terminé : rien n'a été modifié. Pour mettre à jour : bin/mettre-a-jour.sh $VERSION"
    return
  fi
  confirmer "Mettre à jour vers $VERSION ? Le site sera en maintenance quelques minutes."

  fermer_site

  etape "Sauvegarde"
  local sortie sauvegarde
  sortie="$("$PHP" artisan club:backup --brut)" || { dire "$sortie"; echouer "Sauvegarde impossible : mise à jour abandonnée."; }
  sauvegarde="$(printf '%s\n' "$sortie" | sed -n '$p')"
  [ -f "$sauvegarde" ] || { dire "$sortie"; echouer "Sauvegarde introuvable : mise à jour abandonnée."; }
  dire "$sauvegarde"

  etape "Remplacement des fichiers"
  # L'état d'abord effacé, puis réécrit : un arrêt ici ne laisse jamais croire à un retour possible.
  oublier_etat
  rm -rf "$TRAVAIL/ancien"
  mkdir "$TRAVAIL/ancien" || echouer "Impossible d'écrire dans $TRAVAIL."
  # Dossiers de storage/ apparus avec la nouvelle version.
  (cd "$NOUVEAU/storage" && find . -type d) | while IFS= read -r d; do mkdir -p "storage/$d" || exit 1; done \
    || echouer "Impossible de compléter storage/."
  { printf '%s\n' "$sauvegarde" > "$TRAVAIL/sauvegarde" \
    && printf '%s\n' "$VERSION" > "$TRAVAIL/version" \
    && { [ "$FERME_ICI" = 1 ] || : > "$TRAVAIL/deja-ferme"; } \
    && premier_niveau "$RACINE" > "$TRAVAIL/anciennes" \
    && premier_niveau "$NOUVEAU" > "$TRAVAIL/nouvelles" \
    && [ -s "$TRAVAIL/anciennes" ] && [ -s "$TRAVAIL/nouvelles" ]; } || { oublier_etat; echouer "Impossible d'écrire dans $TRAVAIL."; }

  # Une connexion SSH coupée ou un Ctrl-C ne doit pas laisser deux versions mélangées.
  trap '' HUP INT TERM
  : > "$TRAVAIL/en-cours"
  PHASE=apres
  if ! echanger_fichiers; then
    if remettre_anciens; then
      oublier_etat
      PHASE=avant
      echouer "Un fichier n'a pas pu être remplacé (droits ?). Les anciens ont été remis."
    fi
    echouer "Un fichier n'a pas pu être remplacé, et les anciens n'ont pas tous été remis."
  fi
  trap 'exit 130' INT TERM
  dire "Fait."

  finir
}

reprendre() {
  [ -f "$TRAVAIL/en-cours" ] && [ -f "$TRAVAIL/sauvegarde" ] || echouer "Aucune mise à jour interrompue."
  PHASE=apres
  local e
  while IFS= read -r e; do
    ! existe "$TRAVAIL/nouveau/club-o-clock/$e" || echouer "Le remplacement des fichiers est resté en chemin : seul --annuler est possible."
  done < "$TRAVAIL/nouvelles"
  finir
}

annuler() {
  [ -f "$TRAVAIL/nouvelles" ] && [ -f "$TRAVAIL/anciennes" ] && [ -d "$TRAVAIL/ancien" ] \
    || echouer "Aucune mise à jour à annuler."
  local sauvegarde
  sauvegarde="$(cat "$TRAVAIL/sauvegarde")"
  [ -f "$sauvegarde" ] || echouer "La sauvegarde d'avant la mise à jour a disparu : $sauvegarde"

  dire "Retour à la version d'avant $(cat "$TRAVAIL/version")."
  dire "La base et les fichiers du club reviennent à cette sauvegarde : $(basename "$sauvegarde")"
  dire "Tout ce qui a été saisi depuis sera perdu."
  confirmer "Revenir en arrière ?"

  fermer_site
  : > "$TRAVAIL/en-cours"
  PHASE=annulation

  etape "Remise des anciens fichiers"
  trap '' HUP INT TERM
  remettre_anciens || echouer "Un fichier n'a pas pu être remis."
  trap 'exit 130' INT TERM
  dire "Fait."

  etape "Remise de la base et des fichiers du club"
  "$PHP" artisan club:restore "$sauvegarde" --force || exit 1

  etape "Caches"
  # Les vues compilées vivent dans storage/ : ce sont encore celles de la version annulée.
  local c
  for c in optimize:clear config:cache route:cache view:cache; do
    "$PHP" artisan "$c" >/dev/null || echouer "php artisan $c a échoué."
  done

  if [ -f "$TRAVAIL/deja-ferme" ]; then
    dire "Le site était en maintenance avant la mise à jour : il le reste. Pour l'ouvrir : php artisan up"
  else
    "$PHP" artisan up || exit 1
  fi
  oublier_etat
  rm -rf "$TRAVAIL/ancien" "$TRAVAIL/nouveau"
  PHASE=fini
  dire ""
  dire "✓ Version précédente en place. Ouvre le site pour le vérifier."
}

# Dernière version publiée, ou rien : le menu s'en passe très bien.
derniere_version() {
  case "$RELEASES" in http*) ;; *) return 0 ;; esac
  command -v curl >/dev/null 2>&1 || return 0
  # GitHub redirige releases/latest vers releases/tag/<version>.
  curl -sI --max-time 5 -o /dev/null -w '%{redirect_url}' "${RELEASES%/download}/latest" 2>/dev/null \
    | sed -n 's|.*/releases/tag/||p'
}

demander_version() {
  local proposee
  proposee="$(derniere_version)"
  if [ -n "$proposee" ]; then
    printf 'Version à installer [%s] : ' "$proposee"
  else
    printf 'Version à installer (par exemple v1.3.0) : '
  fi
  read -r VERSION || true
  VERSION="${VERSION:-$proposee}"
  [ -n "$VERSION" ] || { dire "Rien n'a été modifié."; exit 1; }
}

# Ne propose que ce qui est possible dans l'état actuel, et ne fait que remplir ACTION, ESSAI et VERSION :
# la suite, confirmation comprise, est celle de la ligne de commande.
menu() {
  local choix="" en_cours=0 annulable=0
  [ ! -f "$TRAVAIL/en-cours" ] || en_cours=1
  [ ! -f "$TRAVAIL/nouvelles" ] || annulable=1

  dire "Club'O'Clock, $RACINE"
  if [ "$en_cours" = 1 ]; then
    dire "⚠ La mise à jour vers $(cat "$TRAVAIL/version" 2>/dev/null) n'est pas terminée."
  elif [ "$annulable" = 1 ]; then
    dire "Dernière mise à jour : $(cat "$TRAVAIL/version" 2>/dev/null)"
  fi
  dire ""
  if [ "$en_cours" = 1 ]; then
    dire "  1) Reprendre la mise à jour interrompue"
  else
    dire "  1) Mettre à jour"
    dire "  2) Voir ce qu'une mise à jour changerait, sans rien modifier"
  fi
  [ "$annulable" = 0 ] || dire "  3) Revenir à la version d'avant, base comprise"
  dire "  4) Sauvegarder maintenant"
  dire "  q) Quitter"

  while :; do
    printf '\nTon choix : '
    read -r choix || choix=q
    case "$choix$en_cours$annulable" in
      11?) ACTION=reprendre; return ;;
      10?) demander_version; return ;;
      20?) ESSAI=1; demander_version; return ;;
      3?1) ACTION=annuler; return ;;
      4??) ACTION=sauvegarder; return ;;
      q?? | Q??) exit 0 ;;
      *) dire "Choix inconnu." ;;
    esac
  done
}

sauvegarder() {
  "$PHP" artisan club:backup
}

main() {
  PHP="${PHP:-php}"
  RELEASES="${CLUBOCLOCK_RELEASES:-https://github.com/stephanfo/club-o-clock/releases/download}"
  VERSION="" ARCHIVE="" ACTION=mettre_a_jour ESSAI=0 OUI=0 PHASE=rien FERME_ICI=0 VERROU=0 NOUVEAU=""
  GARDER=() AIDE=0

  local arg
  for arg in "$@"; do
    case "$arg" in
      -h | --help | --aide) AIDE=1 ;;
      --essai) ESSAI=1 ;;
      --oui) OUI=1 ;;
      --annuler) ACTION=annuler ;;
      --reprendre) ACTION=reprendre ;;
      --archive=*) ARCHIVE="${arg#*=}" ;;
      --garder=*)
        arg="${arg#*=}"
        arg="${arg#./}"
        arg="${arg%/}"
        case "/$arg/" in
          // | //* | */../* | */./*) echouer "--garder attend un chemin relatif au dossier du site, sans « .. »." ;;
        esac
        GARDER+=("$arg")
        ;;
      -*) echouer "Option inconnue : $arg" ;;
      *) [ -z "$VERSION" ] || echouer "Une seule version à la fois."; VERSION="$arg" ;;
    esac
  done

  # Avant de changer de dossier : le chemin donné est relatif à celui de l'appel.
  case "$ARCHIVE" in '' | /*) ;; *) ARCHIVE="$PWD/$ARCHIVE" ;; esac

  cd "$(dirname "$0")/.." || exit 1
  RACINE="$(pwd -P)"
  # Lancé depuis la version mise de côté, seule copie restante après un arrêt brutal.
  RACINE="${RACINE%/storage/mise-a-jour/ancien}"
  cd "$RACINE" || exit 1
  TRAVAIL="$RACINE/storage/mise-a-jour"

  [ "$AIDE" = 0 ] || { usage; exit 0; }

  # Sans argument : un menu, sauf si personne n'est là pour répondre.
  if [ $# = 0 ] && [ -t 0 ]; then
    menu
  fi

  if [ "$ACTION" = mettre_a_jour ]; then
    [ -n "$VERSION" ] || { usage; exit 1; }
    [[ "$VERSION" =~ ^[A-Za-z0-9._-]+$ ]] || echouer "Version refusée : $VERSION"
    [[ ! "$VERSION" =~ ^[0-9] ]] || VERSION="v$VERSION"
  fi
  verifier_poste
  for arg in ${GARDER[@]+"${GARDER[@]}"}; do
    existe "$arg" || echouer "--garder : $arg n'existe pas."
  done

  trap a_la_sortie EXIT
  trap 'exit 130' HUP INT TERM
  verrouiller
  "$ACTION"
}

main "$@"; exit $?
