# CLAUDE.md

Instructions pour Claude Code (ou tout autre assistant de code) sur ce dépôt.

## Source de vérité

- **Spec produit** : [doc/PRD.md](doc/PRD.md). Toute fonctionnalité demandée doit être référencée dans le périmètre V1 (§3.1) ; si elle est en hors-V1 (§3.2), le signaler **avant** de coder.
- **Cadrage technique** : [doc/CADRAGE_TECHNIQUE.md](doc/CADRAGE_TECHNIQUE.md) — source de vérité pour tout choix technique, et pour les raisons de chaque arbitrage.
- **Installation & déploiement** : [doc/INSTALL.md](doc/INSTALL.md).
- **Poste de développement en conteneurs** : [doc/DOCKER_LOCAL.md](doc/DOCKER_LOCAL.md) — comment lancer l'app, la porte de qualité et le harnais E2E sans installer PHP/MySQL/navigateurs, à partir des `Dockerfile` de [docker/](docker/).
- **Contribution** : [CONTRIBUTING.md](CONTRIBUTING.md) — porte de qualité, conventions de commit, périmètre.
- **Pièges techniques** : [doc/PIEGES_TECHNIQUES.md](doc/PIEGES_TECHNIQUES.md) — poste natif sans `composer`, bases locales, harnais E2E, PHPUnit, Livewire, PR empilées, reprise des captures. **À relire avant d'écrire un test ou d'enquêter.**
- **Thèmes de saison** (Octobre rose, Noël…) : [doc/THEMES_SAISON.md](doc/THEMES_SAISON.md) — palettes, dessin des logos, essai local.

## État du projet

**Application complète et en production.** Le planning, les inscriptions (avec liste d'attente et quotas), les rôles cumulables, la tutelle parentale, les notifications email/push, les parcours GPX, la météo, l'administration et les journaux d'audit sont livrés et couverts par les tests.

Stack — **monolithe Laravel 13** sur hébergement mutualisé + **MariaDB/MySQL (InnoDB)** ; frontend **Blade + Livewire 3 + Alpine.js 3** rendu serveur ; PWA par service worker maison ; push **VAPID natif** ; email transactionnel UE ; stockage objets sur filesystem hors webroot.

**Base de données** : la source de vérité du schéma est [database/migrations/](database/migrations/). Une évolution de schéma se porte dans une **nouvelle migration**, jamais en éditant une migration existante ni le dump.

> [database/schema/](database/schema/) contient un **artefact dérivé par moteur** — `mysql-schema.sql` et `mariadb-schema.sql` —, régénéré par `php artisan schema:dump` : Laravel charge celui de la connexion courante au début de `migrate` pour accélérer la reconstruction (tests, base neuve). Ce ne sont **pas** des sources de vérité. **Les régénérer après toute migration qui change le schéma**, sinon les tests repartent d'un schéma périmé.
>
> Les deux existent parce que la CI joue la suite sur les **deux SGBD** que le projet annonce supporter : **MySQL 8.4**, celui de la production (OVH Pro), et **MariaDB 11.4** pour les clubs déployant ailleurs. Chaque dump doit être régénéré **sur son propre moteur** — `mysqldump` et `mariadb-dump` écrivent des dialectes différents, et régénérer l'un depuis l'autre produit un fichier illisible par la CI. En local, `DB_CONNECTION` choisit le moteur ; les deux tournent en conteneur.

**Front** : `public/build/` est un artefact dérivé, **gitignoré** et transféré hors Git (INSTALL.md §5.1) — à la différence du dump de schéma, parce que Vite hashe ses noms de sortie et qu'un dépôt public accumulerait chaque build indéfiniment. Contrepartie : toute modification de `resources/css/` ou `resources/js/` exige un `npm run build`, sans quoi le serveur sert l'ancien CSS/JS **sans la moindre erreur**. `front:check-drift` (dans `composer check`) refuse cet état ; ne pas contourner en tamponnant un bundle périmé.

## Porte de qualité

**Toute modification doit passer `composer check`** (pint + phpstan niveau 5 + contrôles de dérive + suite de tests) :

```bash
composer check
```

> `composer check` enchaîne **deux passages de tests** : la suite principale, puis le groupe
> `destructif` seul (`composer test-destructif`). Les tests de ce groupe exécutent
> `migrate:fresh` (DROP/CREATE de toutes les tables) : joués au milieu de la suite, ils
> traversent les transactions de `RefreshDatabase` et font rougir des tests sans rapport.
> **Tout nouveau test qui détruit ou reconstruit la base porte `#[Group('destructif')]`.**

Une correction de bug apporte **un test qui échouait avant**. Une fonctionnalité apporte les tests de son comportement, **y compris les refus** (qui n'a *pas* le droit de faire quoi).

### Tests navigateur (E2E) — hors `composer check`

`composer check` ne voit ni le rendu ni les clics. Un harnais **Playwright** ([tests/E2E/](tests/E2E/), conventions dans son [README](tests/E2E/README.md)) rejoue les parcours dans un vrai navigateur : il clique, attend Livewire, vérifie l'état **en base** et prend des captures aux deux formats.

```bash
php artisan serve                             # prérequis : serveur + jeu de démo seedé
node tests/E2E/run.mjs                        # 20 scénarios non destructifs
node tests/E2E/destructif.mjs --oui-je-sais   # RGPD, tutelle, bascule de saison — reconstruit la base
```

> Sur un poste conteneurisé, ces trois commandes et la porte de qualité se jouent sans PHP ni
> navigateur installés : recettes exactes dans [doc/DOCKER_LOCAL.md](doc/DOCKER_LOCAL.md). Deux
> pièges y sont documentés — le harnais E2E exige `--network container:cluboclock-app` (`lib.mjs`
> code `http://127.0.0.1:8000` en dur), et le `default-mysql-client` de Debian est en réalité le
> client MariaDB, donc `schema:dump` n'y produit pas un dump MySQL valide.

**Ne pas l'ajouter à `composer check`** (serveur + base + navigateur requis : la porte deviendrait fragile). La référence de non-régression reste PHPUnit.

**Jamais d'id de séance en dur dans un scénario.** Le jeu de démo est relatif à `now()`, mais la position d'une séance par rapport à l'instant du run dépend du jour et de l'heure — un id figé rend le scénario vert ou rouge selon le moment. Sélectionner par les propriétés via `seance(where)` / `seanceFuture(where)` de [tests/E2E/lib.mjs](tests/E2E/lib.mjs). Idem pour les comptes : par email, jamais par `user_id`.

Quand une modification touche l'UI, **lancer le harnais et regarder les captures** — c'est le seul moyen de voir ce qu'un test textuel ne montre pas (bloc vide, contraste, débordement). Deux règles d'écriture : apparier toute assertion négative à un **contrôle positif** (« X est absent » ne vaut rien sur une liste vide), et **restaurer l'état** modifié.

## Fidélité au design system (NON NÉGOCIABLE)

Le design system existe : tout écran doit lui être fidèle.

1. **Réutiliser les classes de [`resources/css/club-app.css`](resources/css/club-app.css) telles quelles** (`scard`, `seg`/`seg-item`, `chip`/`dot-*`, `ifield`, `btn-*`, `dk-side`, `botnav`, `auth-*`, `fondu`, `dsp`, `eyebrow`…). **Avant d'écrire une classe maison, vérifier qu'elle n'existe pas déjà.**
2. **Toute couleur, taille ou espacement passe par un token** (`var(--…)` de [`club-tokens.css`](resources/css/club-tokens.css)), **jamais une valeur en dur**. Du CSS maison uniquement pour ce que le design ne couvre pas.
3. **S'aligner sur les écrans existants.** Avant de créer un écran, en lire un comparable dans [`resources/views/livewire/`](resources/views/livewire/) et en reprendre la structure.
4. **Mobile ET desktop.** L'app est utilisée majoritairement au téléphone : un écran n'est fini que s'il rend correctement dans les deux formats.

> Les styles inline présents dans certaines vues sont un **portage fidèle** des maquettes de référence — ne pas les « nettoyer » en classes génériques.

## Conventions UI

- **Feedback d'action** : `flash('status', …)` = succès/info (vert), `flash('warn', …)` = refus/erreur (orange). Rendu par `<x-flash-float />` à la racine de **chaque écran Livewire** (jamais dans le layout : il ne re-rend pas sur une action). Ne pas réintroduire `flash('toast')` ni de bannières inline persistantes.
- **Confirmations, trois niveaux** — le geste choisit son niveau, pas l'écran :
  1. `wire:confirm` natif pour l'**anodin réversible** (se désinscrire, délier un appareil…).
  2. `<x-dialog danger>` avec conséquences (`x-conseq-row`) pour le **destructif** (annuler des envois, supprimer un parcours).
  3. Le même dialog **plus un accusé de réception** — `<x-check>` armant le bouton — quand l'action **notifie des tiers sans pouvoir se dédire**, ou devient irréversible : annuler une séance, suspendre un accès athlète, rompre une tutelle, bascule de saison. La case **chiffre** la conséquence (« Je comprends que 12 inscrit·e·s seront prévenu·e·s »), n'est **jamais pré-cochée** (la méthode d'ouverture la remet à zéro), et le refus est gardé **côté serveur** — le bouton grisé ne suffit pas, l'état vient du client.
  Sur **mobile**, le pied d'un dialog `danger` ne remonte **pas** l'action principale : `.dialog-foot` y passe en `column` au lieu du `column-reverse` général, pour que l'action irréversible ne se retrouve jamais au-dessus de la sortie sûre. Rien à écrire dans la vue — la classe `danger` du composant porte la règle.
  Le toggle se porte **à la fois** sur la rangée (toute la ligne cliquable à la souris) et sur le `<x-check>`, qui est un vrai `<button>` — sinon rien n'est focusable et la case, donc le bouton qu'elle arme, devient inatteignable au clavier. `.stop` sur le check, sans quoi le clic remonte à la rangée et re-bascule.
- **Formats de date** (heure club, `isoFormat`) : liste/contexte dense = `ddd D MMM` · pleine page/titre = `dddd D MMMM` · heure toujours `HH:mm` · mois seul = `MMMM YYYY`.
- **Admin sur mobile : deux régimes.** Les écrans de **suivi** — dashboard, adhérents (liste + fiche), journaux, envois, pages d'info — sont adaptés au téléphone et listés dans la section *Administration* du hub Club ([club.blade.php](resources/views/livewire/club.blade.php)). Les **réglages** — paramètres, catalogues, allures cibles, modèles de séance, import CSV, export XLSX — restent **assumés desktop** : pas d'entrée dans le hub.
  - **Tout écran admin pose une `<x-topbar>`** (titre, retour, action principale en icône) : le `dk-topbar` est masqué sous 768 px, et sans elle l'écran perd son titre, son retour et ses boutons — même un écran de réglage ouvert par un lien.
  - Un écran n'entre dans le hub **qu'une fois adapté**, jamais avant. Tableau : `.tbl-cartes` (une rangée par ligne sous 768 px) ; tableau croisé : `.tbl-figee` dans un conteneur défilant ; grille : `minmax(0, 1fr)`, jamais `1fr` seul (une rangée insécable élargit la colonne au-delà de l'écran).
- **CTA d'action serveur** : toujours `wire:loading.attr="disabled"` + `wire:target` (latence du mutualisé, anti double-tap).
- **Retour** (chevron de topbar, bouton « ← » desktop) : `onclick="return !window.clubBack?.()"` + `href` de repli, et **jamais `wire:navigate` sur ce lien** — il navigue dès `mousedown`, donc avant l'`onclick`, et le repli partirait toujours. Cf. [resources/js/back.js](resources/js/back.js).
  - Sur un écran **atteignable par une redirection après enregistrement**, passer la destination annoncée en argument — `clubBack('{{ $url }}')`, ou `:back-target` sur `<x-topbar>`. Le retour saute alors les formulaires laissés dans la pile par le `pushState` de `navigate`, au lieu d'y retomber. **Ne pas** en mettre sur un écran ouvert depuis plusieurs endroits légitimes (une fiche parcours atteinte depuis une séance) : le retour arrière ordinaire y est le bon geste.
- **Ne jamais empiler `wire:click` et `wire:navigate` sur le même clic** : la course est non déterministe (bugs vus en production). Porter l'état dans l'URL, lu au `mount()`.

## Ce qu'il NE faut PAS faire

### Stack technique

- **La stack est tranchée.** Toute proposition divergente (autre framework, SPA découplée, NoSQL, Docker **comme cible de déploiement**, Node long-running, WebSocket serveur…) doit être **discutée explicitement** avant écriture — le cadrage documente pourquoi ces options sont écartées (contraintes du mutualisé, maintenance par un bénévole solo, AGPL/RGPD).
- Le **PRD reste agnostique de la stack** : ne pas y injecter de techno. Une implication technique d'une exigence produit s'y formule en **exigence non-fonctionnelle** (ex. *« évaluation du quota en temps quasi-constant »*) ; le *comment* vit dans le cadrage.

### Modèle

- **Pas de multi-tenant, jamais.** Pas de `tenant_id`, pas d'isolation logique multi-club, pas de plumbing « préparé pour plus tard ». Un autre club déploie sa propre instance.
- **Pas de stockage** de certificat médical (minimisation RGPD). Le numéro de téléphone n'existe que saisi par l'adhérent pour le trombinoscope (PRD §4.23) : aucun autre usage, aucun envoi.
- **Pas de stockage** du numéro de licence fédérale (géré sur l'extranet fédéral externe).

### Données

- **La grille d'allures du coach reste privée au club** (dépôt public AGPL, décision du 04/10/2026) : ni seeds, ni tests, ni issues, ni doc ne reprennent ses % de zones, ses intitulés ou sa table niveaux × distances, même si son classeur traîne dans `tmp/`. Seeds = grille générique + modèle Riegel ; les tests inventent leurs valeurs.
- **La base locale contient de vraies saisies** entre deux reseeds : supprimer une donnée temporaire **par son id**, jamais par libellé ou critère large, et prévenir avant tout reseed ou `migrate:fresh`.

### Vocabulaire

- Le statut d'inscription est **`participating` | `waitlist` | `cancelled`**, uniforme sur les 3 `kind`. Ne pas réintroduire `confirmed` ni `declared_participation`.
- La récurrence repose sur un **générateur `SessionTemplate`** produisant des `Session` indépendantes. **Pas de RRULE / EXDATE.**

### Services tiers

Deux services tiers sont nommés dans le PRD comme **choix produit**, pas comme choix de stack : **OpenRunner Pro** (embed du parcours, optionnel) et **Open-Meteo** (météo : gratuit, sans clé, UE). Tout autre service tiers relève du cadrage technique — ne pas en figer un nouveau sans discussion.

## Points d'attention

- **Langue du projet : français.** Code, commentaires, commits, interface, documentation. Pas d'i18n à introduire prématurément (V1 monolingue assumée).
- **PWA, pas d'application native** (iOS/Android hors périmètre V1).
- **Push iOS** : limitation Safari 16.4+ **et PWA installée** assumée. L'email est le fallback documenté.
- **iOS ET Android, onglet ET application installée.** Le parc est mixte : tout contournement d'une limite d'une plateforme doit être **gardé sur cette plateforme**, jamais sur un signal que l'autre partage. En particulier `display-mode: standalone` ne veut pas dire « iOS » — une PWA Android le renvoie aussi (régression #94 : le chemin de partage écrit pour WebKit a été pris par Chrome Android, où le `<a download>` natif marchait très bien). Et un chemin de repli ne doit **jamais** se terminer par un `catch` muet : une API refusée doit retomber sur le comportement natif, sinon le bouton devient mort sans le moindre signe. Quand une modification touche `resources/js/` ou une API navigateur (partage, téléchargement, notification, `display-mode`, service worker), la vérifier **sur les deux plateformes, dans les deux contextes** avant de conclure.
- **Amorçage** : il n'y a pas d'inscription publique. Le premier admin se crée par `php artisan club:create-admin` — seul point d'entrée d'une base vide.
- Quand une règle évoque « à arbitrer au cadrage technique » dans le PRD, **ne pas trancher** : soulever la question si elle bloque, sinon l'ignorer.

## Conventions de collaboration

- **Répondre en français.**
- Avant tout livrable significatif, **cadrer les choix** plutôt que de supposer.
- Toute proposition qui diverge du PRD doit être discutée explicitement avant écriture.
- **Bug ou friction** : un défaut (le code ne fait pas ce que le design dit) → proposer une issue GitHub `bug` (`gh issue create`, en français), jamais de `doc/BUGS.md` ; une friction produit que le cadrage n'avait pas vue → proposer une entrée dans [doc/RETOURS_TERRAIN.md](doc/RETOURS_TERRAIN.md), sans rien y arbitrer. Cf. [CONTRIBUTING.md](CONTRIBUTING.md#signaler-un-bug).
- **Issues traitées par lots** : regrouper les issues qui touchent les mêmes fichiers, **une PR par lot**, `Closes #N` de chaque issue **dans le corps de la PR**. Ne pas démarrer un lot sans confirmation ; le mainteneur relit et fusionne lui-même. Après fusion : `git checkout main && git pull && git fetch --prune`, vérifier l'état réel des issues (`gh issue view`) avant de les annoncer fermées, et supprimer la branche si ce n'est pas déjà fait.
- **Deux lots qui migrent la même table ne se font jamais en parallèle** : les dumps de schéma par moteur divergeraient.
- **Chantier « Rentrée 2027 »** (jalon GitHub) : ordre arrêté #73 → #70 → #75 → #74 (#75 dépend de #70) ; #71 à cadrer avant ; #76 migre `notification_outbox`. Ce qui est fusionné mais pas encore déployé se lit dans la section « Non publié » du [CHANGELOG](CHANGELOG.md), qui part toujours avec une PR, jamais seul.
