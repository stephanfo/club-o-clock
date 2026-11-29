# Pièges techniques

Pièges déjà payés pendant le développement : chacun a envoyé une session sur une fausse piste ou
produit un test faux. **À relire avant d'écrire un test (PHPUnit ou E2E) ou d'enquêter sur un écart
entre le CLI et l'écran.** Vérifier qu'un nom cité existe encore avant de s'y fier.

Complète [DOCKER_LOCAL.md](DOCKER_LOCAL.md) (poste en conteneurs) et le
[README du harnais E2E](https://github.com/stephanfo/club-o-clock/blob/main/tests/E2E/README.md).

## Poste natif sans `composer` ni client MariaDB

Cas d'un poste qui a PHP et Node en natif, mais ni `composer` ni le client `mariadb`, alors que
`phpunit.xml` force `DB_CONNECTION=mariadb`. Les bases tournent en conteneur : `local-mysql` sur
**3306** (MySQL 8.4, moteur de production) et `local-mariadb` sur **3307** (celle de `.env`, donc
la démo `cluboclock`).

La porte de qualité se joue étape par étape contre MySQL :

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress --memory-limit=1G
DB_CONNECTION=mysql DB_PORT=3306 php artisan schema:check-drift   # exige la base `cluboclock`
DB_CONNECTION=mysql DB_PORT=3306 php artisan front:check-drift
DB_CONNECTION=mysql DB_PORT=3306 php -d memory_limit=1G vendor/bin/phpunit
DB_CONNECTION=mysql DB_PORT=3306 php -d memory_limit=1G vendor/bin/phpunit --group=destructif
```

**MariaDB reste jouable** : l'image officielle a le client. Deux relais exécutables `mariadb` et
`mariadb-dump`, dans un dossier mis en tête de `PATH` :

```zsh
#!/bin/zsh
REPO=/chemin/vers/club-o-clock
args=(); for a in "$@"; do args+=("${a/--host=127.0.0.1/--host=host.docker.internal}"); done
exec docker run --rm -i -v "$REPO":"$REPO" -w "$REPO" mariadb:11.8 mariadb-dump "${args[@]}"
```

Depuis un conteneur, le serveur du Mac se joint par **`host.docker.internal`**, et le dépôt doit
être monté **au même chemin**, sinon le `--result-file` de `schema:dump` écrit dans le vide.
Ensuite `PATH=…/bin:$PATH DB_CONNECTION=mariadb DB_PORT=3307 php artisan schema:dump` régénère le
dump MariaDB, et `PATH=…/bin:$PATH DB_PORT=3307 vendor/bin/phpunit` joue la suite sur MariaDB.
Sans le relais dans le `PATH`, toute la suite tombe en « mariadb: command not found ».

- Seule la version diffère : **11.8** en local, **11.4** en CI. Dire que MariaDB a été joué, et que
  11.4 exactement reste couvert par la seule CI.
- Ne pas construire `docker/php.Dockerfile` pour ça : le contexte de build est le dépôt entier,
  l'essai n'a pas abouti en 40 min.
- **Dump MySQL** : une base `cluboclock` du 3306 migrée par à-coups fait dériver des collations.
  Avant de dumper : `DB_CONNECTION=mysql DB_PORT=3306 DB_DATABASE=cluboclock php artisan migrate:fresh --force`.

**iPhone en réseau local** : `php artisan serve --host=0.0.0.0`, `APP_URL` sur l'IP LAN. En HTTP
simple, ni service worker ni PWA installable : les bugs propres à la PWA iOS ne se reproduisent
pas ainsi. Seul Chromium est installé pour Playwright : un bug WebKit ne se voit que sur un vrai
iPhone.

## Bases locales

- **Deux MySQL** : la démo (`.env`, `php artisan …` sans variable) lit `cluboclock` sur **3307** ;
  le **3306** porte `cluboclock_test`, une `cluboclock` vide et parfois une copie de prod. Un
  contrôle « base vide » fait sur 3306 a déjà justifié à tort un reseed. Interroger avec `-P3307`
  (ou `php artisan tinker`) avant d'affirmer l'état de la démo.
- **Reseed de la démo** : `migrate:fresh --seed` **puis** `db:seed --class=DemoSeeder` et
  `--class=GpxRouteSeeder` (INSTALL §2), une seule fois chacun : le `DemoSeeder` rejoué ajoute des
  doublons. Reseeder après le groupe destructif PHPUnit.
- **La base locale contient de vraies saisies** entre deux reseeds (ex. la grille d'allures du
  coach). Une donnée temporaire se supprime **par l'id créé**, jamais par libellé ou critère large
  (un nettoyage `where('label', …)->delete()` a déjà effacé une saisie réelle, sans binlog pour la
  récupérer). Prévenir avant tout reseed ou `migrate:fresh`.
- **`.env.local` vs `.env`** : avec `APP_ENV=local` et `.env.local` présent, l'application **sert
  `.env.local`** alors que le CLI peut lire `.env` — d'où des résultats contradictoires. Diagnostic :
  route temporaire rendant `app()->environmentFilePath()`, `config()` et `env()`. `env('X')` nul et
  `config()` à sa valeur par défaut ⇒ cache de config ou mauvais fichier. Changer de base ⇒ modifier
  **les deux** fichiers.
- **Copie de prod en local** : importer dans une base à part (`cluboclock_prod` sur 3306), purger
  `push_subscriptions`, servir par
  `cd public && DB_…=… php -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php` —
  `artisan serve` jette les variables déclarées dans `.env` (`$passthroughVariables`) et relirait la
  démo. Supprimer la copie et son dump après usage.

## Harnais E2E (Playwright)

- Deux coquilles (mobile + desktop) dans le même DOM : `.first()` attrape l'invisible → filtrer `:visible`.
- `innerText` applique `text-transform` : passer en minuscules avant `includes()`.
- Lien retour : cibler `[onclick*="clubBack"]`, pas le rôle/nom (matche la barre latérale).
- `component.$wire.$refresh()`, pas `Livewire.all()[0].$refresh`.
- Une inscription réussie n'émet **aucun flash** : signal de mutation = hook `commit` Livewire
  filtré sur `commit.calls`.
- Jamais deux runs en parallèle (base partagée, fausse alerte de dérive).
- Un correctif limité à `tests/E2E/` échappe à PHPUnit : preuve par le harnais (rouge avant / vert
  après), à dire dans la PR.
- Aucune capture d'accueil dans le harnais : la prendre soi-même.
- Avant un clic, Playwright fait défiler jusqu'à la cible : cliquer une carte hors écran déplace un
  conteneur scrollable et fausse toute mesure de défilement. Viser une carte déjà visible.
- **Ne jamais tronquer la sortie du harnais** (`| head`, `grep -A14`) : la fermeture du tuyau tue
  node en cours de scénario, avant son `finally` de restauration, et la démo garde des lignes qui
  font mentir le run suivant. Filtrer sans fermer le tuyau (`| grep -E "❌|PASSENT|ÉCHOU"` sur tout
  le flux) ou rediriger vers un fichier.
- **Un serveur qui écoute ne prouve pas que c'est la démo** : un `php -S` resté sur 8000 servait
  une copie de prod et le harnais a échoué en masse. Vérifier par
  `ps eww -p <pid> | tr ' ' '\n' | grep DB_`, tuer tous les workers, reseeder.
- Erreur JS tierce sur les fiches de compétition de démo : l'embed OpenRunner lève
  `Cannot read properties of undefined (reading 'code')`. Ce n'est pas l'app : faire `checkJs` avant
  d'ouvrir une telle fiche.
- **Débordement mobile : mesurer aussi le rognage.** Chercher les éléments dont
  `getBoundingClientRect().right` dépasse l'écran ne voit pas un texte coupé dans une carte
  `overflow:hidden`. Ajouter `scrollWidth > clientWidth` sur les éléments `white-space:nowrap` sans
  `text-overflow:ellipsis`, hors conteneurs défilants. Coupables habituels : `.sect-title`, `.btn`.
- Un état non porté par l'URL (onglet de la fiche adhérent) s'atteint par
  `Livewire.all().find(c => c.name === 'admin.member-show').$wire.set('tab', …)`.

## PHPUnit

- Sortie filtrée : `| cut -c1-300 | tail -2`. Pendant le développement, `--filter` sur les tests
  concernés ; la porte complète une fois par lot.
- `start_at` en UTC, rendu dans le fuseau du club : dériver l'attendu de `ClubSettings::current()->timezone`.
- L'accueil rend **une** séance en hero : un contrôle positif sur la liste exige **deux** inscriptions.
- Composant Blade avec slot rendu hors requête ⇒ tampon de sortie ouvert ⇒ « risky » : rééquilibrer `ob_get_level()`.
- `Registration::create()` exige `registered_at` (pas de défaut en base).
- Le formulaire de séance ne calcule le diff d'audit que si la séance a des **inscrits actifs** : en poser un.
- Larastan type les relations comme non nulles : `$x?->y` ⇒ `nullsafe.neverNull`. Passer par une
  variable locale, ne pas baseliner ; une entrée de baseline caduque fait échouer l'analyse.
- `assertSeeInOrder` après un `->call()` Livewire échoue sur les accents (réponse en JSON échappé) :
  monter avec `Livewire::withQueryParams([...])` pour tester le rendu initial.
- **Données posées par une migration** : absentes des bases neuves, car `migrate` charge le dump de
  schéma, sans données. Toute ligne indispensable (ligne Riegel des allures, zones génériques) se
  pose **aussi** dans `CatalogSeeder`, et les tests la créent eux-mêmes.
- Envois Livewire sous test : rangés sur le disque `tmp-for-tests`, pas `local/livewire-tmp` —
  vérifier par `FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::path())`.
- `MemberShow::$tab` n'est pas dans l'URL (`?tab=` ignoré) : `->set('tab', …)` ou un clic.
- `demo:reset` joué en test vide le vrai `storage/` sans `Storage::fake`.
- Harnais de fumée PHP (`MakesHttpRequests` hors PHPUnit) : un `redirect()` dans un `mount()`
  pollue les requêtes suivantes et un `User` issu d'un `get()` déclenche le lazy-loading strict —
  faux positifs, recouper par curl + magic link (lien dans `storage/logs/laravel.log`).

## Livewire

- **3.8.4, `wire:scroll`** est aussi pris par le gestionnaire générique `wire:<événement>` →
  SyntaxError `$wire.` à chaque défilement. Contournement : attribut posé sur `alpine:navigating`,
  cf. `resources/js/planning.js`.
- **`wire:confirm` et morphing** : deux boutons qui s'échangent à la même place sans `wire:key`
  distinctes ⇒ le `<button>` est réutilisé et `wire:confirm` survit au retrait de l'attribut.
  Invisible à PHPUnit : preuve par E2E en recliquant sans recharger.
- **`SessionShow::refreshSession()`** ne recharge que les relations : une colonne écrite par un
  service sur sa copie verrouillée reste périmée. Faire `$this->session->refresh()` avant.
- `:key` n'est pas interprété sur un composant Blade ; les partials inclus dans les deux coquilles
  préfixent leurs clés par coquille.

## Domaine

- Photon : `geometry.coordinates` = **`[longitude, latitude]`**. Vérifier le motif d'hôte des
  `Http::fake()` (un test tapait le vrai réseau).
- Open-Meteo appelé en `timezone=UTC` : le service manipule des instants, la vue convertit.
- `Session::endsAt()` (pas `endAt`). Lieu affiché via `Session::placeLabel()` / `coordinates()`,
  jamais `location_text ?: location?->name`.
- Service tiers changé ⇒ mettre à jour `legal.blade.php`, `INSTALL.md` et `CADRAGE_TECHNIQUE.md`.
- Comptes de démo : voir [COMPTES_DEMO.md](COMPTES_DEMO.md). Ouvrir `/seances/creer` avec un
  athlète = **403 muet**.

## GitHub

- **PR empilées** : supprimer la branche d'une PR fusionnée **ferme** la PR qui la prenait pour base
  au lieu de la recibler. Recibler d'abord toute la pile sur `main` (`gh pr edit N --base main`, ce
  qui relance la CI), puis fusionner de bas en haut. Réparer : repousser la branche depuis le
  `headRefOid`, `gh pr reopen`, recibler. En zsh, `$sha:refs/…` est mangé par le modificateur `:r` :
  écrire `"${sha}:refs/…"`.
- Une PR fusionnée avant les derniers commits poussés sur sa branche les perd : **vérifier que
  `main` contient le dernier commit de la branche** avant de tenir la PR pour close.

## Reprendre une capture de `doc/img/`

- **Prendre la capture en local, pas sur la démo publique** : la démo a `DEMO_MODE=true`, donc le
  badge Démo dans la topbar, absent des captures d'origine (17/08/2026) ; une seule image badgée se
  lit comme un défaut. En local, `DEMO_MODE=false` est posé dans `.env` et `.env.local`, et les
  données restent celles du `DemoSeeder`.
- **390 × 843 sont des pixels CSS** (mode responsive d'un navigateur desktop), pas une capture
  iPhone brute. `CAPTURES.md` code `width="360" height="778"` en dur : changer de format oblige à
  reprendre ces attributs. Vérifier les dimensions avec `sips -g pixelWidth -g pixelHeight`.
- **La capture doit montrer ce que son `alt` promet** — sinon défaut d'accessibilité. Pour le
  planning (« Tu participes », « Liste d'attente », « Annulée »), le compte qui donne les trois états
  est `marie@demo.club`. Une séance annulée affiche « Annulée » et pas « Tu participes ». La liste
  d'attente doit tomber au-dessus de la pliure (~5 séances visibles sur 843 px).
- Avant de commiter, regarder l'image et la confronter à son `alt` et à sa légende dans `README.md`
  et `CAPTURES.md`. Les autres captures du 17/08 n'ont pas été revérifiées.
