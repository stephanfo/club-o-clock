# Installation & déploiement

Guide complet pour installer **Club'O'Clock** — de la copie locale à la mise en production, puis au
premier démarrage réel avec ton club.

> **Modèle one-instance-per-club.** Chaque club déploie **sa propre instance**, avec sa base et son
> `.env`. Il n'y a pas de multi-tenant : pas de compte à créer chez qui que ce soit, pas de données
> partagées entre clubs. Tu es propriétaire de ton installation.

**Ce guide couvre** : prérequis, coût et temps à prévoir · installation locale · configuration
(email, Google OAuth, notifications push) · premier démarrage · déploiement sur mutualisé puis
sur VPS · instance de démonstration · flux réseau sortants · maintenance et mise à jour · dépannage.

---

## 1. Prérequis

| Besoin | Version | Note |
|---|---|---|
| **PHP** | ≥ 8.3 | Extensions : `pdo_mysql`, `mbstring`, `openssl`, `bcmath`, `intl`, `fileinfo`, `zip`, `gd` (avec WebP) ; `exif` recommandée (redresse les photos du trombinoscope). Presque toujours déjà actives, mais requises aussi : `curl`, `dom`, `simplexml`, `xml`, `xmlreader`, `xmlwriter`, `libxml`, `zlib`, `iconv`, `ctype`, `filter`, `session`, `tokenizer` |
| **MariaDB** ou **MySQL** | MariaDB ≥ 10.6 · MySQL ≥ 8.0 | Moteur **InnoDB**. Les deux sont joués à chaque intégration continue (MySQL 8.4, MariaDB 11.4) : ce n'est pas une compatibilité annoncée mais non vérifiée. |
| **Composer** | ≥ 2 | Dépendances PHP. **Inutile avec l'archive prête à déployer** (§5), qui les contient |
| **Node.js + npm** | ≥ 20 | **Build des assets uniquement**, jamais sur le serveur. **Inutile avec l'archive** (§5) |
| **Chromium (Playwright)** | — | **Tests navigateur en local uniquement**, optionnel : `npx playwright install chromium` (cf. [`tests/E2E/README.md`](https://github.com/stephanfo/club-o-clock/blob/main/tests/E2E/README.md)) |

> **Pas encore d'hébergement, ou un doute sur le sien ?** La page
> [« Mon hébergement convient-il ? »](https://cluboclock.ratelet.fr/hebergement.html) pose les
> questions utiles, prépare le message à l'hébergeur et fournit un script qui contrôle PHP et ses
> extensions sur place.

**Services externes** — tous optionnels sauf l'email :

| Service | Statut | Sans lui |
|---|---|---|
| Fournisseur email transactionnel (Brevo, Scaleway TEM, SMTP…) | **Requis en production** — l'offre gratuite de Brevo suffit | Aucun lien de connexion, aucune notification ne part |
| Client Google OAuth | Optionnel | Le bouton « Google » reste inopérant, les autres connexions fonctionnent |
| Compte OpenRunner Pro | Optionnel | Les parcours GPX s'affichent, seul l'embed interactif manque |

> **Hébergement : accès SSH obligatoire.** L'application est conçue pour tenir sur un
> **mutualisé** (cible de référence : OVH Pro). Elle n'exige ni Docker, ni Node en fonctionnement
> continu, ni WebSocket, ni file d'attente Redis — une tâche planifiée et du PHP suffisent. Mais
> l'installation et chaque mise à jour passent par des commandes tapées **en SSH** (§5.3) : **un
> hébergement sans accès SSH ne convient pas**. Chez OVH, le SSH commence à l'offre **Pro** ; les
> offres Starter et Perso n'en ont pas.

### Ce que ça coûte au club

| Poste | Par an | Note |
|---|---|---|
| Logiciel | **0 €** | Libre (AGPL), sans abonnement ni coût par adhérent |
| Hébergement avec SSH | **50 à 150 €** | Selon l'hébergeur. OVH Pro, l'offre de référence testée, se situe dans le haut de la fourchette une fois passée la promotion de première année |
| Nom de domaine | une dizaine d'euros | Souvent déjà détenu par le club : un sous-domaine (`planning.monclub.fr`) suffit |
| Envoi des emails | **0 €** | Offre gratuite de **Brevo** (service français) : 300 emails par jour, assez pour l'usage courant d'un club de 150 adhérents |

### Qui installe, et en combien de temps

Une personne **à l'aise avec la ligne de commande** : compter **une demi-journée** pour une
première installation — hébergement, domaine, compte Brevo, dépôt du code, tâche planifiée,
premier compte (§5, « Première installation, dans l'ordre »). Le paramétrage du club (§4) se fait
ensuite depuis l'interface, sans compétence technique. Chaque **mise à jour** — quelques-unes par
an — tient ensuite en une commande (§9.2). S'y ajoutent la lecture des nouveautés et un contrôle dans le navigateur.

> **Besoin d'aide ?** L'auteur peut aider un club à installer l'outil, sur demande, par le
> [formulaire de contact](https://stephane.ratelet.fr/#contact).

---

## 2. Installation locale

```bash
git clone https://github.com/stephanfo/club-o-clock.git club-o-clock
cd club-o-clock
composer setup
```

> **Tu préfères ne rien installer sur ta machine ?** PHP et ses extensions, MySQL et les navigateurs
> de test peuvent tourner en conteneurs : [Poste de développement en conteneurs](DOCKER_LOCAL.md).
> C'est un outil de poste — la cible de déploiement reste le mutualisé sans Docker, comme dit plus
> haut.

`composer setup` enchaîne : `composer install`, création du `.env`, génération de la clé
applicative, migrations, `storage:link` et build front. **Configure la base dans `.env` avant** de
le lancer, sinon l'étape `migrate` échoue :

```dotenv
DB_CONNECTION=mariadb        # ou "mysql" — voir l'avertissement §5.3
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=club_o_clock
DB_USERNAME=root
DB_PASSWORD=
```

Puis peuple les catalogues métier (catégories d'âge, disciplines, qualifications) et lance le
serveur :

```bash
php artisan db:seed          # CatalogSeeder — indispensable, même en production
php artisan serve            # http://localhost:8000
```

### Jeu de démonstration (facultatif, local uniquement)

Pour explorer l'application remplie — un club fictif, six semaines de séances, tous les cas de
figure (liste d'attente, quotas, mineurs sous tutelle) :

```bash
php artisan migrate:fresh --seed
php artisan db:seed --class=DemoSeeder
php artisan db:seed --class=GpxRouteSeeder    # bibliothèque de parcours vélo
```

Comptes et scénarios : **[COMPTES_DEMO.md](COMPTES_DEMO.md)**. Mot de passe universel `password`.

> 🚨 **Jamais en production.** `migrate:fresh` **détruit toutes les données**, et le jeu de démo
> crée des comptes au mot de passe public.

---

## 3. Configuration

Les variables décisives. Le `.env.example` documente les autres.

| Variable | Rôle |
|---|---|
| `APP_NAME` | Nom affiché (onglet, emails). ⚠️ Alimente aussi les préfixes de session/cache : le changer **déconnecte** tout le monde |
| `APP_URL` | URL publique — ex. `https://planning.monclub.fr`. Doit être exacte, en `https` en production |
| `APP_ENV` | `local` en dev · `production` en prod |
| `BOOTSTRAP_ADMIN_EMAIL` | **L'email qui deviendra admin** à sa première inscription (cf. §4) |
| `MAIL_MAILER` + `NOTIF_EMAIL_DRIVER` | Les **deux** interrupteurs de l'email — cf. §3.1 |
| `NOTIF_PUSH_DRIVER` + clés `VAPID_*` | Push web — cf. §3.3 |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | Connexion Google — cf. §3.2 |
| `CLUB_INDEXABLE` | `false` (défaut) : aucune page n'est indexée par les moteurs (`noindex` en balise et en en-tête `X-Robots-Tag`). `true` laisse Google référencer l'écran de connexion — rien d'autre n'est public. Laisser `public/robots.txt` **ouvert** : un `Disallow: /` empêcherait le moteur de lire ce `noindex`, et il garderait les adresses déjà connues |

### 3.1 Email (obligatoire en production)

⚠️ **Deux interrupteurs indépendants, en série.** N'en positionner qu'un est le piège classique :
les messages sont marqués « livrés » et ne partent jamais, sans la moindre erreur.

1. **`MAIL_MAILER`** choisit le *transport*. Tant qu'il vaut `log` (défaut), chaque email est écrit
   dans `storage/logs/laravel.log` sans requête réseau. Pratique en dev (on y lit le lien magique).
2. **`NOTIF_EMAIL_DRIVER`** choisit le *canal des notifications métier* (annulation de séance,
   promotion depuis la liste d'attente, tutelle…). Vide, elles passent en `LogChannel` : marquées
   « livrées » dans l'outbox, **aucun email composé**.

**Le symptôme à connaître** : `MAIL_MAILER=brevo` **sans** `NOTIF_EMAIL_DRIVER` → les liens de
connexion partent (canal `mail` natif), mais **aucune notification métier** n'arrive. L'application
paraît fonctionner ; les adhérents ne reçoivent rien.

```dotenv
MAIL_MAILER=brevo
BREVO_API_KEY=xkeysib-…
MAIL_FROM_ADDRESS="planning@monclub.fr"
MAIL_FROM_NAME="Nom du club"
NOTIF_EMAIL_DRIVER='App\Notifications\Channels\EmailChannel'
```

Pour un SMTP classique (Scaleway TEM et autres), remplacer par `MAIL_MAILER=smtp` et les
`MAIL_HOST` / `MAIL_PORT` / `MAIL_USERNAME` / `MAIL_PASSWORD` du fournisseur.

> Les notifications métier sont **mises en file** (table outbox) puis expédiées par le drain, toutes
> les 5 min via le cron `schedule:run` (§5.4). **Sans ce cron, rien ne part**, même bien configuré.
> Le lien magique de connexion, lui, part immédiatement.

**Un troisième interrupteur, celui-là en base et non dans l'`.env`** : *Paramètres du club →
Notifications* décide **si** le club envoie sur un canal, là où les variables ci-dessus décident
**avec quoi**. C'est le réglage à utiliser pour couper le push ou l'email — il est réversible depuis
l'interface, tracé dans le journal d'audit, et il coupe proprement : rien n'entre dans l'outbox, et
les envois déjà en file ressortent « Annulée » plutôt que faussement « Envoyée ». Un club sans clés
VAPID a donc intérêt à **couper le push là** plutôt qu'à laisser `NOTIF_PUSH_DRIVER` vide.
Les emails de connexion ne sont jamais concernés.

> **Choix du fournisseur.** Privilégier un service **UE** pour limiter les transferts hors-UE
> (RGPD). Conseillé : **Brevo**, service français et transport par défaut ci-dessus, dont l'offre
> gratuite (300 emails par jour) suffit à l'usage courant d'un club. Vérifier surtout la
> délivrabilité : configurer **SPF** et **DKIM** sur le domaine d'envoi, faute de quoi les emails
> du club partent en indésirables.

### 3.2 Google OAuth (optionnel)

Sans client OAuth, le bouton « Google » **n'est pas affiché** sur l'écran de connexion — email +
mot de passe et lien magique restent disponibles. Pour l'activer, créer un client dans la
[Google Cloud Console](https://console.cloud.google.com/apis/credentials) :

1. **Créer les identifiants** → « ID client OAuth » → type **Application Web**.
2. **URI de redirection autorisé** : `${APP_URL}/auth/google/callback`.
3. Reporter dans `.env` :

```dotenv
GOOGLE_CLIENT_ID=…apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=…
GOOGLE_REDIRECT_URI="${APP_URL}/auth/google/callback"
```

> **Google ne crée jamais de compte.** Le rattachement n'est accepté que si l'email Google est
> *vérifié* **et** correspond à un compte club **déjà vérifié**. Un inconnu qui clique « Google »
> n'entre pas.

**Choisir les moyens de connexion proposés** : *Paramètres du club → Moyens de connexion* active ou
retire le **lien magique** et **Google** de l'écran de connexion. Deux garde-fous :

- **email + mot de passe n'est pas désactivable** — c'est la voie garantie ;
- couper un moyen est **refusé** tant que des comptes actifs n'auraient plus aucun accès. C'est le cas
  courant des comptes créés par invitation ou activation de tutelle : ils sont sans mot de passe et
  sans Google, donc **le lien magique est leur seule porte**. L'écran annonce le nombre de comptes
  concernés avant toute tentative.

Si un club se retrouve malgré tout sans accès (restauration de base, réglage importé), la voie de
secours est `php artisan club:create-admin` (§4) : elle pose un mot de passe, et le login par mot de
passe n'est jamais coupé.

### 3.3 Notifications push (optionnel)

Push web natif **VAPID** : aucun service tiers, aucun flux hors-UE — le navigateur parle
directement à son propre serveur push. Deux prérequis en plus de l'email.

> **Installé avec `club:install` (§5) ?** Les clés sont déjà générées et le driver déjà réglé : passer
> directement au point 2.

**1. Générer la paire de clés**, propre à l'instance :

```bash
php artisan club:vapid-keys      # affiche subject / public / private à coller dans .env
```

```dotenv
NOTIF_PUSH_DRIVER='App\Notifications\Channels\PushChannel'
VAPID_SUBJECT="mailto:admin@monclub.fr"   # contact imposé par la spec VAPID
VAPID_PUBLIC_KEY=…                        # exposée au front
VAPID_PRIVATE_KEY=…                       # secret — ne jamais exposer ni versionner
```

Mêmes deux interrupteurs en série : driver **sans** clés → `RuntimeException` explicite au premier
envoi ; clés **sans** driver → rien ne part, silencieusement.

**2. Chaque utilisateur s'abonne depuis son appareil** — Profil → Notifications. Contrairement à
l'email (l'adresse est en base), le push exige une souscription **par appareil**. Les abonnements
morts (404/410) sont purgés automatiquement.

> **iOS : limitation Safari.** Le push web n'existe sur iPhone/iPad qu'en **Safari 16.4+** et
> **uniquement PWA installée** sur l'écran d'accueil. Dans un onglet classique, le bouton
> n'apparaît pas. **L'email est le fallback** pour ces adhérents — d'où l'intérêt des deux canaux.

**Tester le push sans créer ni séance ni utilisateur.** Le rendu d'une notification est générique
(titre = libellé du type, corps = description) et ne charge aucune entité à l'envoi : une ligne
d'outbox avec un payload vide suffit. Après s'être abonné depuis Profil → Notifications :

```php
// php artisan tinker
\App\Models\NotificationOutbox::create([
    'user_id' => \App\Models\User::where('email', 'moi@monclub.fr')->value('id'),
    'type'    => 'session_cancelled',
    'channel' => 'push',   // 'push' seul : aucun email n'est envoyé
    'payload' => [],       // sans session_id, le lien retombe sur le planning
    'status'  => 'pending',
]);
```

**Laisser le cron l'expédier** (au plus tard au passage suivant) plutôt que de lancer
`notifications:drain` à la main : sur mutualisé, le drain en SSH échoue souvent pour une raison sans
rapport avec le push — voir l'encadré du §10 « Les notifications ne partent pas ». La ligne reste
ensuite visible dans **Alertes** (60 j) et dans Admin → Envois ; la supprimer si on ne veut pas l'y
laisser.

---

## 4. Premier démarrage — checklist club

L'application démarre **vide** : ni club, ni utilisateur, ni séance. Cette séquence l'amène à un
état exploitable. Elle vaut aussi bien en local qu'en production.

**1. Créer le compte administrateur**, en ligne de commande :

```bash
php artisan club:create-admin president@monclub.fr
```

Le prénom, le nom et le mot de passe sont demandés en interactif (ou passés en options :
`--first-name`, `--last-name`, `--password`). Sans argument, la commande reprend l'email de
`BOOTSTRAP_ADMIN_EMAIL` s'il est renseigné dans le `.env`.

> **Pourquoi la ligne de commande ?** Il **n'y a pas d'inscription publique** : les comptes sont
> créés par un admin depuis l'interface, et le lien magique exige un compte existant. Sur une base
> vide, personne ne peut donc entrer — cette commande est le **seul** point d'amorçage.

La commande est **idempotente et sans danger** : lancée sur un email déjà présent, elle ajoute le
rôle `admin` **sans toucher au mot de passe** ni aux rôles existants. Elle **réactive aussi** le
compte s'il avait été désactivé (et marque l'email vérifié) : c'est le moyen de reprendre la main
sur une instance dont l'admin s'est verrouillé dehors — les trois portes d'entrée (mot de passe,
lien magique, Google) exigent un compte actif.

**2. Identité du club** — Admin → Paramètres du club :

- **nom** (affiché partout, y compris comme expéditeur des emails) ;
- **baseline** — laissée vide, l'app affiche celle du produit ; en écrire une propre au club ;
- **logo** (remplace le logo neutre par défaut) ;
- **icônes PWA** — trois PNG aux dimensions **exactes** : `192×192` et `512×512` (Android, écran de
  démarrage, notifications) et `180×180` (« Ajouter à l'écran d'accueil » iOS). **Facultatif** :
  sans téléversement, l'application sert le jeu livré et reste installable. Deux contraintes de
  fabrication : pour les deux formats du manifest (192 et 512), garder le motif dans les
  **80 % centraux**, car Android les rogne en cercle ; l'icône iOS, elle, n'est pas rognée (le
  système lui applique des coins arrondis) mais ne doit pas compter sur la transparence — elle est
  **aplatie sur fond blanc** à la réception, car iOS rendrait l'alpha en noir. Un bouton rétablit
  le jeu par défaut.
  ⚠️ Un téléphone où la PWA est **déjà installée** garde l'ancienne icône jusqu'à sa
  réinstallation : c'est une limite des PWA, rien ne le contourne côté serveur.
- **palette** — trois couleurs (natation, vélo, course). Les déclinaisons et la couleur de texte
  lisible sont calculées automatiquement ;
- **fuseau horaire** et **mois de bascule de saison** (septembre par défaut) — ce mois définit
  l'année sportive : il pilote le calcul des catégories d'âge, le statut mineur et les périodes
  « saison en cours » des statistiques et des journaux ;
- **mentions légales** (bloc dédié) — voir l'encadré en fin de section.

**3. Vérifier les catalogues** — Admin → Catalogues. Les catégories d'âge, disciplines,
qualifications, types d'événement et étiquettes de quota sont pré-remplies selon la **fédération
française de triathlon**. Un club d'un autre sport ou d'une autre fédération **les adapte ici**
(archivage réversible, jamais de suppression : l'historique reste lisible).

**4. Créer les lieux** — Admin → Catalogues → **Lieux** (les lieux sont un catalogue, pas un menu
séparé). Piscine, stade, salle, point de rendez-vous vélo. L'adresse saisie est **géocodée
automatiquement** (OpenStreetMap) : ces coordonnées alimentent la météo de la séance et l'affichage
cartographique.

**5. Créer les modèles de séance** — Admin → Modèles. Un modèle décrit un créneau récurrent (jour,
heure, lieu, discipline, coach, capacité, catégories visées) et **génère les séances réelles**. La
semaine type du club se construit ici.

**6. Générer les séances** sur l'horizon souhaité, depuis chaque modèle.

**7. Créer les adhérents** — Admin → Adhérents → Ajouter. L'admin saisit chaque membre (identité,
date de naissance, rôles). La date de naissance détermine la catégorie d'âge.

**L'email saisi ici est réputé vérifié** : le bureau est de confiance, l'adresse vient du dossier de
licence. Une **invitation** part alors à cette adresse avec un lien d'activation valable
`invitation_link_days` (30 jours par défaut, réglable dans *Paramètres du club*). L'adhérent clique,
son compte s'ouvre, et il choisit sa méthode de connexion — **définir un mot de passe est
facultatif**, le lien magique est une méthode complète à part entière.

> ⚠️ Une adresse mal saisie donne la prise du compte à un tiers, sans confirmation. Relire l'email
> avant de valider — c'est la contrepartie assumée de l'absence de double vérification.

- La case **« Envoyer l'invitation maintenant »** (cochée par défaut) permet de créer une fiche en
  silence, et d'inviter plus tard depuis la fiche adhérent.
- Un **import CSV** met les invitations **en file** au lieu de les envoyer d'un bloc : elles partent
  au fil du cron (visibles dans *Admin → Envois*). Un envoi synchrone de 200 emails ne tiendrait pas
  dans une requête sur mutualisé.
- Le bouton **« Inviter N en attente »** de la liste rattrape les comptes jamais entrés — après un
  import fait sans envoi, ou une invitation expirée sans clic. Il ne sollicite jamais deux fois
  quelqu'un qui a déjà une invitation vivante ou un compte activé.
- Depuis la fiche adhérent, le bureau peut **renvoyer l'invitation** (l'ancien lien cesse alors
  d'être valable) et **envoyer un lien de réinitialisation de mot de passe**. Il ne peut ni
  consulter ni choisir le mot de passe de quelqu'un : le secret ne transite que par la boîte mail de
  l'adhérent.

> ⚠️ **À l'import, une adresse email déjà connue n'est jamais un doublon : c'est une mise à jour.**
> L'email est l'identifiant d'un compte, et il est unique. Une ligne dont l'adresse existe déjà en
> base ne crée donc rien — elle **écrase le nom, le prénom et la date de naissance** de la fiche qui
> porte cette adresse, sans le moindre avertissement. Saisir par mégarde l'email de Jean sur la
> ligne de Marie renomme la fiche de Jean en Marie, avec l'historique d'inscriptions de Jean.
>
> Le seul signal avant validation est le compteur de l'aperçu (« … · **1 mise à jour** · 0 erreur ») :
> **si le nombre de mises à jour annoncé ne correspond pas à ce que vous attendez, n'importez pas** —
> relisez les adresses du fichier. Un doublon *à l'intérieur* du fichier, lui, est bien détecté et
> bloque l'import.
>
> L'écrasement reste circonscrit à l'état civil : ni l'email, ni les rôles, ni les qualifications,
> ni le lien de tutelle ne sont touchés, et l'opération est tracée (Admin → Journaux). Mais les
> journaux ne conservent pas les valeurs d'avant : le rétablissement se fait à la main.

Pour un **mineur**, créer d'abord le compte du **représentant légal**, puis rattacher l'enfant en le
désignant comme garant. Trois configurations sont possibles selon l'âge et l'autonomie (enfant sans
compte propre, avec compte propre sous tutelle, ou autonome).

> **Avant d'ouvrir aux adhérents** : compléter les **mentions légales**, dans Admin → Paramètres du
> club → **Mentions légales** (aucun fichier à éditer). Éditeur, hébergeur, directeur de la
> publication et contact RGPD sont obligatoires en France ; la licence AGPL impose en outre
> d'indiquer **où trouver le code source** de l'instance déployée. Tant qu'un champ manque, la page
> publique `/mentions-legales` affiche `[À COMPLÉTER PAR LE CLUB]` et signale qu'elle est
> incomplète.
>
> Le **[kit RGPD](RGPD.md)** complète ce bloc : un texte d'information prêt à envoyer aux
> adhérents, et la fiche du traitement à reporter dans le registre du club.

---

## 5. Déploiement A — hébergement mutualisé (OVH Pro et similaires)

Cible de référence. Deux façons d'y amener l'application :

| Voie | Pour qui | Sur son ordinateur |
|---|---|---|
| **Archive prête à déployer** (recommandée) | Un club qui installe une version publiée | Rien à installer |
| **Construire soi-même** (§5.1 et §5.2) | Un contributeur, ou un club qui modifie le code | Git, Node et npm |

### Première installation, dans l'ordre

1. **Prendre l'hébergement** avec accès SSH, PHP ≥ 8.3 et une base MySQL ou MariaDB (§1). Créer la
   base, et y faire pointer le domaine ou le sous-domaine du club, en HTTPS.
2. **Déposer l'archive** sur l'hébergement et lancer `php artisan club:install` (ci-dessous).
3. **Régler l'envoi des emails** dans le `.env` (§3.1). Tant que ce n'est pas fait, aucun email ne part.
4. **Dérouler la checklist du §5.3**, sans sa ligne `composer install`.
5. **Créer la tâche planifiée** (§5.4).
6. **Se connecter** avec le compte créé à l'étape 2, puis dérouler la checklist club du §4 depuis
   l'interface.

Compter une demi-journée de bout en bout, création du compte Brevo et réglage SPF/DKIM du domaine
compris (§3.1).

### Déposer l'archive et l'installer

Chaque version publiée porte une archive `club-o-clock-vX.Y.Z.zip` sur la
[page des versions](https://github.com/stephanfo/club-o-clock/releases), avec son empreinte SHA-256.
Elle contient le code, les dépendances PHP et l'interface compilée. Les versions 1.1.0 et antérieures
n'en ont pas.

Tout se passe **en SSH sur l'hébergement**. Remplacer `v1.2.0` par la version voulue, et `~/www` par le
dossier que sert le domaine :

```bash
cd ~
V=v1.2.0
curl -fLO https://github.com/stephanfo/club-o-clock/releases/download/$V/club-o-clock-$V.zip
curl -fLO https://github.com/stephanfo/club-o-clock/releases/download/$V/club-o-clock-$V.zip.sha256
sha256sum -c club-o-clock-$V.zip.sha256      # doit répondre « OK » (ou « Réussi »)

unzip -q club-o-clock-$V.zip                 # crée le dossier club-o-clock/
cp -a club-o-clock/. ~/www/                  # le point final emporte aussi les fichiers cachés

cd ~/www
php artisan club:install
```

`club:install` contrôle le serveur, demande l'adresse du site, l'email du premier administrateur et les
accès à la base, puis fait le reste : fichier `.env`, clés, tables, catalogues, lien du logo et compte
administrateur. Elle finit par la ligne de tâche planifiée à recopier.

> **Une erreur en route ?** Corriger et relancer `php artisan club:install`. La commande garde les clés,
> les réglages et les données déjà en place, et ne fait que ce qui manque.

> ⚠️ **Transfert depuis son ordinateur plutôt qu'en SSH ?** C'est possible en SFTP, après avoir
> décompressé l'archive. Afficher d'abord les fichiers cachés dans le client : sans `.htaccess`, le site
> ne répond pas et ses dossiers internes ne sont plus protégés. Sans `.env.example`, `club:install`
> s'arrête.

> ⚠️ Ne jamais lancer `npm` sur un mutualisé : il n'y a ni Node fiable ni mémoire suffisante. Les
> commandes `artisan` et `composer`, du PHP pur, y passent normalement.

Les deux sections suivantes ne concernent que ceux qui **construisent eux-mêmes**. Avec l'archive,
passer au §5.3.

### 5.1 Builder le front en local

Récupérer le code (`git clone`, §2), puis compiler l'interface. Vite réunit les sources en bundles
statiques dans `public/build/`, le **seul** livrable front : `node_modules/` ne va jamais sur le serveur.

```bash
npm ci
npm run build      # → public/build/ (+ manifest.json + .front-stamp.json)
```

> 🛟 **Le garde-fou anti-bundle-périmé.** `npm run build` inscrit dans le bundle l'empreinte des
> sources dont il sort (`.front-stamp.json`), et `composer check` la confronte aux sources
> actuelles — c'est l'étape `front:check-drift`, pendant exact de `schema:check-drift` pour la base.
> Modifier un CSS ou un JS **sans** rebuilder fait donc **échouer la porte de qualité**, en nommant
> les fichiers en cause, au lieu de laisser partir un bundle périmé sans un seul message.
>
> L'empreinte voyage avec le bundle : après transfert, `php artisan front:check-drift` en SSH
> confirme que le serveur porte bien un bundle cohérent (cf. §5.3).
>
> Un dépôt sans `public/build/` — clone frais, CI — passe le contrôle : il n'y a rien à mettre en
> doute. Mais un bundle **sans empreinte** échoue : « on ne sait pas de quelles sources il sort » ne
> doit jamais se lire comme « il est à jour ».

| Dossier | Généré par | Transfert |
|---|---|---|
| `public/build/` | `npm run build` (**local**) | **SFTP / rsync** |
| `vendor/` | `composer install` (**sur le serveur**) | — régénéré en SSH |

`public/build/` est **gitignoré** volontairement (on ne versionne pas d'artefacts) : il transite
hors Git.

### 5.2 Transférer

Deux voies, au choix. **La voie SFTP est celle qui a réellement servi à déployer ce projet** :
le transfert lui-même s'y fait avec un client graphique. L'étape suivante (§5.3), elle, demande
la ligne de commande en SSH, quelle que soit la voie.

#### Voie A — SFTP (éprouvée, recommandée)

> **SFTP** (*SSH File Transfer Protocol*, port 22) — c'est le protocole utilisé pour déployer ce
> projet. Il passe **par SSH** : les mêmes identifiants ouvrent le transfert de fichiers **et** la
> ligne de commande du §5.3, indispensable plus bas.
>
> ⚠️ Ne pas confondre avec **FTPS** (FTP + TLS, port 21/990), qui chiffre aussi mais ne transporte
> **que** des fichiers — il faudrait alors un accès SSH séparé. Et jamais de **FTP simple** :
> identifiants et code source y circulent en clair.

Transférer l'arbre du projet, **sauf** ce qui se régénère ou n'appartient pas au serveur :

| À ne **jamais** transférer | Pourquoi |
|---|---|
| `.git/`, `.github/` | Inutile en production, et alourdit le transfert |
| `node_modules/` | Jamais sur le serveur (cf. §5.1) |
| `vendor/` | Régénéré par `composer install` **sur place** |
| `.env` | **Propre au serveur** — l'écraser avec celui du poste casse l'instance (et exposerait tes clés) |
| `storage/` (contenu) | Uploads, journaux et caches **du serveur** : les écraser détruit les fichiers du club |
| `tests/`, `doc/`, `design/` | Sans usage en production |

```bash
# rsync passe par le même canal SSH — la liste d'exclusions ci-dessus, en une commande
rsync -az --delete \
  --exclude='.git/' --exclude='.github/' --exclude='node_modules/' \
  --exclude='vendor/' --exclude='.env' --exclude='storage/' \
  --exclude='tests/' --exclude='doc/' --exclude='design/' \
  ./ <user>@<ssh-host>:<docroot>/
```

Avec un client graphique (FileZilla, Cyberduck, le manager OVH), c'est le même principe : envoyer
l'arbre en désélectionnant ces dossiers.

> 🚨 **`public/build/` est le piège de cette voie.** Il est **gitignoré** et hashé : il faut le
> transférer **à chaque changement front**, et **supprimer d'abord le dossier distant**, sinon les
> anciens bundles s'accumulent indéfiniment. Un `public/build/` périmé ne provoque **aucune erreur** :
> le site s'affiche, mais avec l'ancien CSS/JS. Cf. §10, « le code est déployé mais le style ne suit
> pas ».

#### Voie B — Git (si l'hébergeur expose un dépôt)

```bash
git remote add ovh <ssh-host>:<repo>.git    # une seule fois
git push ovh main

# Les assets buildés ne passent PAS par Git (public/build/ est gitignoré) :
rsync -az --delete public/build/ <user>@<ssh-host>:<docroot>/public/build/
```

> Plus rapide à répéter, mais **ne dispense d'aucune étape du §5.3** — et surtout pas du transfert
> séparé de `public/build/`, que `git push` ignore par construction.

**À la première installation**, une fois les fichiers en place, lancer en SSH dans le dossier du site :

```bash
composer install --no-dev --optimize-autoloader
php artisan club:install
```

> ⚠️ **Quelle que soit la voie**, `.env` et `storage/` restent la propriété du serveur, et la
> checklist du §5.3 reste obligatoire.

### 5.3 Finaliser côté serveur (SSH — obligatoire)

> 🚨 **Transférer les fichiers ne suffit JAMAIS**, ni par FTP/SFTP, ni par `git push`. Copier le
> code ne joue **pas** les migrations et ne régénère **pas** les caches. Si un déploiement embarque
> une migration et que cette étape est sautée, la production tombe en **500** dès qu'une route lit
> la colonne manquante — après authentification, donc **invisible depuis la page d'accueil**.

> **Cette étape exige une ligne de commande.** C'est le seul point du déploiement qui ne peut pas se
> faire depuis un client graphique : un hébergement sans aucun accès SSH ne convient pas à cette
> application.

**Checklist à dérouler d'un bloc après chaque transfert** (copiable telle quelle) :

```bash
composer install --no-dev --optimize-autoloader   # PAS avec l'archive, qui contient déjà vendor/
php artisan migrate:status                        # repère les migrations « Pending »
php artisan migrate --force                       # ⚠ obligatoire dès qu'une est en attente
[ -e public/storage ] || { rm -f public/storage; ln -s ../storage/app/public public/storage; }  # ⚠ lien RELATIF
php artisan vendor:publish --tag=livewire:assets --force
php artisan optimize:clear                        # purge les caches de l'ancien code
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan front:check-drift                     # le bundle transféré correspond-il aux sources ?

# Le planificateur ne doit JAMAIS être joignable par HTTP (§5.4) : 404 attendu.
curl -s -o /dev/null -w '%{http_code}\n' https://<domaine>/cron.php
```

> Rien à migrer ? `migrate --force` est un no-op sans risque : le lancer systématiquement coûte
> moins cher qu'une 500 pour une migration oubliée. Idem pour la ligne du lien `public/storage`,
> qui ne fait rien s'il existe déjà.

> ℹ️ **Pourquoi `ln -s` et non `php artisan storage:link` ?** La commande Artisan crée un lien
> **absolu**, que certains hébergements mutualisés refusent de suivre (403, cf. note plus bas).
> Le lien relatif ci-dessus reste dans l'arborescence du site et fonctionne partout. Sur un
> hébergement sans cette contrainte, `php artisan storage:link` convient tout aussi bien.

> ⚠️ **Le lien `public/storage` n'est pas déployé par `git push`.** Il n'est pas versionné (il est
> créé sur le serveur, cf. la ligne `ln -s` ci-dessus). Sans lui, l'upload du logo dans « Paramètres du
> club » réussit, mais l'image répond **404** partout où elle s'affiche : lockup de connexion,
> aperçu admin, filigrane de la topbar. Symptôme trompeur — l'enregistrement est confirmé, seule
> l'image manque.

> ⚠️ **Logo en 404 alors que le lien et le fichier sont corrects ?** Vérifier le `.htaccess`
> **racine** (docroot sur la racine du dépôt). Sa règle défensive `RedirectMatch 404` liste les
> dossiers de sources à ne jamais servir, dont `storage` — or ce mot désigne deux choses :
> le dossier `storage/` du dépôt (logs, cache, GPX hors webroot), à bloquer, et l'URL
> `/storage/` du lien symbolique, par laquelle transite le logo. `RedirectMatch` (mod_alias)
> teste l'URL indépendamment des `RewriteRule`, donc il intercepte les deux. La règle doit
> porter un look-ahead négatif — `RedirectMatch 404 (?i)/storage/(?!(logos|icons)/)` — exactement comme
> `/vendor/(?!livewire/)`. Diagnostic : `ls -la public/storage` et `namei -l` sont bons, mais
> l'URL répond 404 y compris en contournant la réécriture par `/public/storage/…`.
>
> Cette règle est une **liste blanche** : seuls `logos/` et `icons/` (icônes PWA) sont exposés. Les traces GPX ne sont pas
> concernées (disque `local`, hors webroot, servies par une route PHP authentifiée), mais tout
> futur dossier public devra y être ajouté, sous peine du même 404 silencieux.

> ⚠️ **Logo en 403 (et non 404) ?** C'est l'obstacle suivant, distinct : Apache atteint le
> fichier mais refuse de suivre le lien symbolique `public/storage`, qui pointe **hors** de
> l'arborescence du site. Signature : droits et `namei -l` corrects de bout en bout, réponse 403,
> et dans le log d'erreur `AH00037: Symbolic link not allowed or link target not accessible`.
>
> Le correctif est de rendre le lien **relatif**, pour qu'il ne sorte plus du site :
>
> ```bash
> cd <racine>/public && rm storage && ln -s ../storage/app/public storage
> ls -la storage        # doit afficher : storage -> ../storage/app/public
> ```
>
> (`php artisan storage:link --relative` fait la même chose, mais exige le paquet
> `symfony/filesystem`, absent des dépendances — `ln -s` ne demande rien.)
>
> Le lien relatif suffit : inutile de toucher aux `Options` de `public/.htaccess` (vérifié sur
> OVH mutualisé — `+SymLinksIfOwnerMatch` n'était pas nécessaire une fois le lien relatif en place).

Deux pièges spécifiques au mutualisé, à vérifier **une fois** :

> ⚠️ **Dialecte SQL.** Un hébergement mutualisé peut servir **MySQL** derrière un nom d'hôte en
> `*.mysql.db` alors que le développement local tourne sur MariaDB — c'est le cas d'OVH Pro, qui
> sert **MySQL 8.4**. Vérifier par `select version();` et aligner `DB_CONNECTION` (`mysql` ou
> `mariadb`) dans le `.env` **du serveur** — sinon Laravel parle le mauvais dialecte, et il ne
> charge pas le bon dump de schéma (`database/schema/<connexion>-schema.sql`).
>
> ⚠️ **Asset Livewire en statique.** `vendor:publish --tag=livewire:assets` est **obligatoire** :
> servi par une route PHP, `livewire.min.js` casse le framing HTTP/2 de certains hébergeurs (§10).

### 5.4 Le cron (indispensable)

Une seule tâche à créer dans le manager, **toutes les heures**, pointant le fichier `cron.php` à la
racine du dépôt. **Sans elle, aucune notification ne part jamais** — elles s'accumulent
silencieusement dans l'outbox.

> **Pourquoi `cron.php` et pas `artisan schedule:run` ?** Le mutualisé impose deux contraintes que
> le planificateur de Laravel ne prévoit pas :
>
> 1. **Une exécution par heure au maximum**, et **la minute n'est pas choisissable** (le champ
>    « Minutes » est désactivé, `?` dans la vue crontab). Or Laravel attend `schedule:run` *chaque
>    minute*.
> 2. **Le gestionnaire ne sait pointer qu'un fichier PHP**, sans arguments : on ne peut pas y
>    écrire `artisan club:cron-boucle --duree=55`.
>
> `cron.php` répond aux deux : il fixe les arguments qu'`artisan` attend, puis lance une boucle qui
> appelle `schedule:run` chaque minute pendant 55 min avant de rendre la main — dans le budget de
> 60 minutes d'exécution qu'OVH accorde par tâche.

**Le piège à connaître avant de modifier `routes/console.php`.** La boucle couvre 55 minutes sur
60 : il reste un trou de 5 minutes par heure, **et ce trou se déplace avec la minute que
l'hébergeur a attribuée**. Aucune minute d'horloge n'est donc sûre. Une tâche planifiée
`->hourly()` (soit `0 * * * *`) n'est due qu'à la minute 0 : si l'hébergeur démarre le cron entre
:31 et :34, elle n'est vue **jamais** — pas « en retard », jamais, et sans le moindre signal.

C'est pourquoi **toutes** les tâches sont planifiées `everyFiveMinutes()` et se gardent
elles-mêmes par `--if-due` (une seule exécution par période). Ne pas revenir à `hourly()` /
`dailyAt()` : le test `CronLoopTest::test_toutes_les_taches_sont_vues_quelle_que_soit_la_minute_imposee`
échoue si on le fait.

> **Les « rapports d'exécution » d'OVH ne sont pas une supervision.** Ils ne partent qu'*« en cas
> d'erreur »*, *« une fois par jour (pendant les heures de nuit) »*, et *« ne seront envoyés que
> lorsque les 10 tentatives auront échoué »* — la tâche étant alors **désactivée**. Aucun email
> n'arrive tant que tout va bien : le silence ne prouve rien. C'est le voyant ci-dessous qui
> renseigne, et c'est aussi pourquoi la boucle sort toujours en code 0.

**Vérifier qu'il tourne** — l'écran **Admin → Envois** affiche l'état du traitement automatique :

| Ce qui s'affiche | Signification | Quoi faire |
|---|---|---|
| « traitement automatique actif » (sous le titre) | Le cron est passé il y a moins de 15 min | Rien |
| Bandeau rouge « **Traitement automatique interrompu** » | Aucun passage depuis 15 min ou plus | La boucle ne tourne plus : vérifier la tâche dans le manager, le chemin de `php` et celui de `cron.php`. Tester à la main : `php cron.php` |
| Bandeau bleu « **jamais observé** » | Aucun passage n'a encore été enregistré | Normal pendant les 5 premières minutes après l'installation. Persistant → le cron n'a jamais été mis en place |

Cette surveillance est passive et sans coût : chaque passage du drain laisse un horodatage, et
l'écran en déduit l'état. Un `php artisan cache:clear` remet le voyant à « jamais observé » sans que
ce soit une panne — il se rallume au passage suivant.

> **Pourquoi un voyant plutôt que de regarder la file** : une file vide ne prouve rien. Elle peut
> signifier « tout est parti » comme « le cron est mort et il n'y avait rien à envoyer ». C'est
> précisément le cas où la panne reste invisible jusqu'à la première annulation non notifiée.

---

## 6. Déploiement B — VPS / serveur dédié

Plus de liberté, plus d'administration système à ta charge. Les différences avec le §5 :

**Installation.** L'archive s'utilise comme au §5 : la décompresser dans `/var/www/club-o-clock`, puis
lancer `php artisan club:install` avec le compte propriétaire des fichiers. Régler les permissions
ci-dessous **après**, car la commande crée des fichiers à son nom.

**Build sur place possible** pour qui construit soi-même : Node étant installé, `npm ci && npm run build`
tourne sur le serveur, sans transfert séparé de `public/build/`.

**Racine web = `public/`.** C'est le point le plus important : exposer la racine du projet mettrait
`.env` en ligne. Bloc nginx minimal :

```nginx
server {
    listen 443 ssl http2;
    server_name planning.monclub.fr;
    root /var/www/club-o-clock/public;      # ⚠ /public, jamais la racine du projet

    index index.php;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

**Permissions** — le serveur web doit écrire dans deux dossiers, et **nulle part ailleurs** :

```bash
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
chgrp www-data .env && chmod 640 .env     # le serveur web le lit, sans pouvoir l'écrire
```

> Sans la dernière ligne, l'application répond 500 : `club:install` crée le `.env` lisible par son seul
> propriétaire.

**Cron** — même ligne unique qu'en §5.4, dans la crontab de l'utilisateur web :

```
* * * * * cd /var/www/club-o-clock && php artisan schedule:run >> /dev/null 2>&1
```

> Sur VPS, ni `cron.php` ni `club:cron-boucle` ne servent : la crontab appelle `schedule:run`
> chaque minute, ce que le mutualisé ne permet pas (§5.4).

**HTTPS** obligatoire (Let's Encrypt via certbot) : le push web et l'installation PWA l'exigent, et
les liens de connexion transitent par email.

**Stockage.** Les traces GPX et pièces jointes vivent **hors webroot** et sont servies par un
contrôleur PHP : rien à exposer. Le **logo du club** fait exception — c'est un asset public, servi
via le lien `public/storage` (créé sur le serveur — le préférer **relatif**, cf. §5.3). Sans ce
lien, le logo répond 404 partout. Dans les deux cas, `storage/app` est à **inclure dans les
sauvegardes**.

---

## 7. Instance de démonstration (facultatif)

> Cette section ne concerne **pas** un club qui déploie l'application pour ses adhérents. Elle
> décrit comment monter une **vitrine publique** — celle du projet, ou la tienne pour faire
> essayer l'outil à ton bureau avant de vous décider.

Une démo est un déploiement **séparé** (sous-domaine, base et `.env` dédiés), jamais un mode
activé sur l'instance du club. Son écran de connexion **affiche ses propres identifiants** : tout
visiteur y est admin.

```dotenv
DEMO_MODE=true
```

Ce seul drapeau **impose** les garde-fous, il ne se contente pas de les recommander :

| Garde-fou | Effet |
|---|---|
| Transport mail forcé sur `log` | Aucun email ne peut sortir, **même si `MAIL_MAILER=brevo`** et que la clé API est renseignée |
| Canaux de notification neutralisés | Rien n'est poussé ; l'écran des envois reste démontrable |
| `noindex, nofollow` sur toutes les pages | La démo ne pollue pas les moteurs de recherche |
| `demo:reset` déverrouillée | La commande **refuse de démarrer** sans ce drapeau (elle détruit la base) |

**Remise à zéro.** `php artisan demo:reset` reconstruit la base, rejoue le jeu de démonstration et
les parcours GPX, purge les fichiers téléversés **et les journaux**, puis vide les caches.

Elle demande une **seconde tâche cron**, propre à la démo, en plus de celle du §5.4 : pointer
`cron-demo.php`, **une fois par jour**, à une heure creuse. L'heure exacte n'a aucune importance
(et la minute encore moins).

> **Pourquoi une tâche à part, et non une entrée du planificateur ?** `demo:reset` exécute
> `migrate:fresh` : il détruit la base, donc aussi toute trace en base indiquant qu'il vient de
> tourner. Piloté par le planificateur — qui repasse toutes les 5 minutes — il se rejouerait en
> boucle, une vingtaine de reconstructions par nuit. Confier sa périodicité au cron de
> l'hébergeur supprime le problème au lieu d'avoir à le contenir par un marqueur, une fenêtre
> horaire et un verrou.

Sur une instance de club, cette tâche n'existe pas — et si elle était créée par erreur, la
commande refuserait de s'exécuter (garde-fou `DEMO_MODE`).

> Les journaux sont purgés pour une raison précise : avec `MAIL_MAILER=log`, le corps **complet**
> de chaque email part dans `storage/logs`, liens magiques et jetons d'invitation compris. Le
> fichier n'est pas atteignable depuis le web, mais sans purge il grossirait indéfiniment sur un
> hébergement à quota. Règle le journal en conséquence : `LOG_LEVEL=warning` (et non `debug`,
> beaucoup trop bavard pour une instance publique) ou `LOG_STACK=daily` pour obtenir une rotation.

```bash
php artisan demo:reset   # à la demande ; refuse si DEMO_MODE n'est pas actif
```

**Deux points à vérifier à la main** sur le déploiement :

1. **`public/robots.txt`** — **le laisser ouvert**, comme livré. La démo est déjà fermée aux
   moteurs par la balise et l'en-tête `noindex` (cf. `CLUB_INDEXABLE`, §3) ; un `Disallow: /`
   empêcherait le moteur de les lire, et il garderait l'adresse dans son index, sans description.
2. **Taille des téléversements** — les uploads d'une démo ouverte sont à la portée de n'importe
   qui. Sur un mutualisé le `php.ini` n'est pas éditable : la surcharge passe par un
   **`.user.ini`** déposé dans le répertoire racine du sous-domaine (celui qui contient
   `index.php`, donc `public/`) :
   ```ini
   ; public/.user.ini — instance de démonstration UNIQUEMENT (non versionné)
   upload_max_filesize = 6M
   post_max_size       = 8M
   ```
   - **Ne pas descendre sous 6 Mo** : PHP rejette la requête *avant* Laravel, donc un plafond
     inférieur au maximum applicatif (**5 Mo pour un GPX**, `GpxStats::MAX_KB`) ferait échouer un
     upload légitime sur un fichier vide et un message incompréhensible, au lieu du refus lisible
     de la validation. PHP n'est là que comme digue ; c'est l'application qui refuse proprement.
   - **`post_max_size` doit rester au-dessus** de `upload_max_filesize` : l'enveloppe multipart
     porte le fichier **plus** les champs du formulaire. S'il est en dessous, c'est la requête
     entière qui est jetée.
   - **Compter ~5 minutes** avant l'effet : PHP-FPM met `.user.ini` en cache
     (`user_ini.cache_ttl`, 300 s par défaut).
   - **Vérifier côté web** (`phpinfo()` temporaire), pas en SSH : la CLI a sa propre configuration
     et n'applique pas `.user.ini` — `php -i` y afficherait une valeur trompeuse.

   ⚠️ Ce fichier ne doit **jamais être versionné** : chaque club hériterait du plafond d'une
   démo. Il se pose à la main sur le déploiement, comme `robots.txt` (`.user.ini` est dans le
   `.gitignore` pour cette raison).

> ⚠️ **Ne jamais pointer une démo sur la base d'un club.** `demo:reset` commence par un
> `migrate:fresh` : elle détruit tout. Le refus hors `DEMO_MODE` protège l'instance du club, pas
> une démo mal branchée.

---

## 8. Flux réseau sortants (pour les mentions légales)

Pour rédiger sa page mentions légales / confidentialité (une trame est fournie sur
`/mentions-legales`, et le [kit RGPD](RGPD.md) en tire le texte d'information et la fiche du
registre), chaque club doit savoir quels services tiers son instance contacte. Voici
l'inventaire complet — tous UE ou sans flux de données personnelles identifiables :

| Service | Déclenché quand | Donnée transmise | UE / clé |
|---|---|---|---|
| **Open-Meteo** | Rafraîchissement météo (cron, J+16) pour chaque lieu de séance | Coordonnées GPS du lieu (pas de donnée personnelle) | UE, gratuit, sans clé |
| **Photon / OpenStreetMap** | Un encadrant saisit une adresse — lieu du catalogue, ou adresse ponctuelle de séance | Texte de l'adresse saisie (+ le barycentre du catalogue, comme biais de classement) | UE (`photon.komoot.io`), gratuit, sans clé, mis en cache ; **auto-hébergeable** si l'instance publique devient indisponible |
| **Email transactionnel** (Brevo par défaut, Scaleway TEM en alternative) | Notification, lien de connexion (magic link), invitation | Email + nom du destinataire, contenu du message | UE, clé API |
| **Web Push (VAPID)** | Notification poussée à un appareil abonné | Payload chiffré vers l'endpoint du navigateur (Chrome/Firefox/Apple selon appareil) | Protocole standard, pas de service commercial intermédiaire côté club |
| **Google OAuth** (optionnel) | Connexion via le bouton « Google », si activé | Email + identité du compte Google de l'utilisateur | **Hors UE** (Google) — désactivable en laissant `GOOGLE_CLIENT_ID` vide |
| **OpenRunner Pro** (optionnel) | Affichage d'un parcours ayant un embed OpenRunner configuré | Chargement d'un iframe depuis OpenRunner | Self-hosting du club requis (cf. PRD) |

Pas d'analytics, pas de traqueur, pas de CDN tiers. Les polices web (Manrope) sont
**auto-hébergées** : aucun appel à Google Fonts.

---

## 9. Maintenance & sauvegardes

**Ce qu'il faut sauvegarder** — deux choses seulement :

| Quoi | Pourquoi |
|---|---|
| **La base de données** | Toutes les données du club |
| **`storage/app/`** | Fichiers téléversés (logo, pièces jointes) |

Le reste (`vendor/`, `public/build/`, `node_modules/`) se régénère depuis le dépôt.

Une commande prend les deux, sans client MySQL sur le serveur :

```bash
php artisan club:backup      # écrit storage/backups/sauvegarde-<date>.zip
```

L'archive est relue avant d'être annoncée réussie. Les cinq dernières sont gardées (`--garder=N` pour
changer ce nombre). Le dossier `storage/backups/` n'est pas servi par le site.

Pour remettre une sauvegarde sur l'instance :

```bash
php artisan down
php artisan club:restore     # la plus récente, ou celle dont on donne le nom
php artisan up
```

> 🚨 **`club:restore` remplace la base et `storage/app/` en entier.** Tout ce qui a été saisi depuis la
> sauvegarde est perdu. La sauvegarde doit venir du même moteur (MySQL ou MariaDB) et d'une version de
> l'application identique à celle en place. Après une mise à jour, utiliser plutôt
> `bin/mettre-a-jour.sh --annuler` (§9.2), qui remet aussi le code.

> ⚠️ **Le `.env` n'est pas dans la sauvegarde**, parce qu'il contient les mots de passe. En garder une
> copie en lieu sûr : il porte l'accès à la base, l'envoi des emails et les clés des notifications.

> Les sauvegardes automatiques d'un mutualisé (souvent : base quotidienne, fichiers J-14) couvrent
> l'incident courant. Prévoir en plus un **export froid mensuel téléchargé hors hébergeur** : lancer
> `club:backup`, puis rapatrier le fichier par SFTP. Une sauvegarde qui vit uniquement chez le fournisseur ne protège pas de la perte du compte.

### 9.1 Répétition de restauration — à faire **avant** la mise en production

Une sauvegarde jamais restaurée n'est pas une sauvegarde, c'est une hypothèse. La restauration se
répète **une fois à vide**, pendant que la base ne contient encore que des données de démonstration :
le jour d'un incident réel, le geste est déjà connu et le doute porte sur l'incident, pas sur l'outil.

Le principe : restaurer dans une base **neuve et séparée**, jamais par-dessus la base de production.

```bash
# 1. Sauvegarder, puis sortir la base de l'archive
php artisan club:backup
unzip -p storage/backups/sauvegarde-<date>.zip base.sql > ~/base.sql

# 2. Créer une base de restauration DISTINCTE
mysql -u <user> -p -e "CREATE DATABASE <base>_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 3. Restaurer dedans
mysql -u <user> -p <base>_restore < ~/base.sql

# 4. Vérifier que l'application démarre dessus — aucune migration ne doit être en attente
php artisan config:clear      # sinon la configuration en cache l'emporte, et c'est la vraie base qui répond
DB_DATABASE=<base>_restore php artisan migrate:status
php artisan config:cache

# 5. Supprimer la base de répétition et la copie
mysql -u <user> -p -e "DROP DATABASE <base>_restore;"
rm ~/base.sql
```

**Ce qu'il faut contrôler à l'étape 4**, au-delà du fait que les tables sont là :

| Contrôle | Requête | Attendu |
|---|---|---|
| Clés étrangères | `SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema='<base>_restore' AND constraint_type='FOREIGN KEY';` | identique à la source |
| Index | `SELECT COUNT(DISTINCT table_name,index_name) FROM information_schema.statistics WHERE table_schema='<base>_restore';` | identique à la source |
| Moteur | `SELECT DISTINCT engine FROM information_schema.tables WHERE table_schema='<base>_restore';` | `InnoDB` partout |
| Migrations | `php artisan migrate:status` | aucune ligne `Pending` |

Les clés étrangères sont le contrôle qui compte : un dump produit avec de mauvaises options restaure
des données d'apparence correcte **sans les contraintes**, et le défaut ne se voit qu'au premier
enregistrement incohérent, des semaines plus tard.

> **Ne jamais mettre le mot de passe dans la ligne de commande** (`-p<motdepasse>`) : il se retrouve
> dans l'historique du shell et dans la liste des processus, visible des autres comptes du serveur.
> Utiliser `-p` seul (saisie interactive), ou un fichier d'options en `chmod 600` :
>
> ```bash
> printf '[client]\nuser=<user>\npassword=<motdepasse>\n' > ~/.my-restore.cnf && chmod 600 ~/.my-restore.cnf
> mysql --defaults-extra-file=~/.my-restore.cnf <base>_restore < ~/base.sql
> rm ~/.my-restore.cnf
> ```

**Répétition effectuée sur le jeu de démonstration** (40 adhérents, 74 séances, 89 inscriptions) :
dump de 257 Ko en ~1 s, restauration en < 1 s, 38 tables / 55 clés étrangères / 117 index identiques,
aucune migration en attente, et lecture applicative vérifiée (rôles, relations, calcul de quota).
Sur un club réel, l'ordre de grandeur reste la seconde — ce n'est pas une opération à redouter.

**Ne pas oublier `storage/app/`** : la base restaurée référence des fichiers (logo, parcours GPX) qui
n'y sont pas. Ils sont dans la même archive, sous `app/`, et `club:restore` remet les deux.

### 9.2 Mise à jour d'une instance existante

En SSH, dans le dossier du site :

```bash
bin/mettre-a-jour.sh --essai v1.3.0      # montre ce qui changerait, sans rien modifier
bin/mettre-a-jour.sh v1.3.0              # met à jour
```

Sans argument, `bin/mettre-a-jour.sh` ouvre un menu : mettre à jour (la dernière version publiée est
proposée), voir ce qui changerait, revenir en arrière ou sauvegarder.

> **Combien de fois, combien de temps.** Quelques versions par an. Le site est en maintenance pendant
> l'opération. Le club choisit quand mettre à jour : une instance qui n'est pas à jour continue de
> fonctionner. Seuls les **correctifs de sécurité** sont à appliquer sans tarder, car seule la dernière
> version en reçoit ([SECURITY.md](../SECURITY.md)). Pour être prévenu d'une nouvelle version : sur la
> page GitHub du projet, bouton **Watch → Custom → Releases**.

**Lire le [CHANGELOG](../CHANGELOG.md) d'abord.** Il signale ce que des utilisateurs ne pourront plus
faire, ce qu'il faudra annoncer au club, et les actions manuelles d'une version majeure.

**Le script n'existe qu'à partir de la version 1.2.0.** Pour passer de la 1.1.0 ou d'une version plus
ancienne à la 1.2.0, suivre une fois la [mise à jour à la main](#mise-à-jour-à-la-main).

#### Ce que fait le script

1. Il télécharge l'archive et contrôle son empreinte, puis les exigences de la nouvelle version.
2. Il liste les fichiers du site absents de la nouvelle version, et demande confirmation.
3. Il met le site en maintenance et lance `club:backup`. Sans sauvegarde réussie, il s'arrête là.
4. Il remplace les fichiers. L'ancienne version est mise de côté dans `storage/mise-a-jour/ancien/`.
5. Il lance `club:update` : migrations, lien `public/storage`, fichiers de Livewire, caches.
6. Il vérifie qu'aucune migration n'attend, que l'interface compilée correspond au code et que la page
   de connexion répond, puis il rouvre le site.

Jamais touchés : `.env`, `.ovhconfig`, `.user.ini`, `.well-known/`, `.git/`, et les données de `storage/`.

Après coup, ouvrir une **page authentifiée** pour contrôler, en plus de l'accueil.

| Option | Effet |
|---|---|
| `--essai` | Télécharge, contrôle et liste. Ne modifie rien. |
| `--garder=CHEMIN` | Conserve un fichier ou un dossier ajouté par le club, par exemple `--garder=public/affiche.pdf`. Répétable. |
| `--archive=FICHIER` | Utilise une archive déjà transférée, avec son `.sha256` à côté, quand le serveur ne peut pas télécharger. |
| `--oui` | Ne demande pas de confirmation. |
| `--reprendre` | Relance la fin d'une mise à jour interrompue. |
| `--annuler` | Revient à la version d'avant. |

> ⚠️ **Le `php` de la ligne de commande n'est pas toujours celui du site.** S'il est trop ancien, le
> script le dit et s'arrête. Lui indiquer le bon : `PHP=/chemin/vers/php bin/mettre-a-jour.sh v1.3.0`.

> ⚠️ **Instance installée jusqu'ici par Git** (celui de l'hébergeur ou `git push`) ? Désactiver ce
> déploiement dans l'espace client **avant** de passer à l'archive. Sinon, le prochain envoi Git
> remplacerait le code de la version installée, sans toucher ni aux dépendances ni à l'interface
> compilée. Le dossier `.git/` est laissé en place pour que rien ne soit supprimé sans décision.

#### En cas d'échec

- **Avant le remplacement des fichiers** (empreinte fausse, serveur insuffisant, sauvegarde
  impossible), rien n'a changé et le site est rouvert.
- **Après**, le site reste en maintenance et le script affiche la cause. Soit la corriger et lancer
  `bin/mettre-a-jour.sh --reprendre`, soit revenir en arrière :

```bash
bin/mettre-a-jour.sh --annuler
```

Cette commande remet l'ancien code, la base et les fichiers du club tels qu'ils étaient juste avant la
mise à jour. Elle reste possible après une mise à jour réussie, jusqu'à la suivante.

> 🚨 **Ce qui a été saisi depuis la mise à jour est alors perdu** : inscriptions, séances, comptes.

Si `bin/` a disparu, parce que le serveur s'est arrêté au milieu du remplacement :
`bash storage/mise-a-jour/ancien/bin/mettre-a-jour.sh --annuler`.

#### Mise à jour à la main

Pour une instance antérieure à la 1.2.0, ou construite depuis les sources.

**1. Sauvegarder** la base **et** `storage/app/`. Une migration ne se défait pas. Avant la 1.2.0,
`club:backup` n'existe pas :

```bash
mysqldump --no-tablespaces -u <user> -p <base> > ~/sauvegarde-$(date +%F).sql
tar czf ~/storage-$(date +%F).tar.gz storage/app
```

**2. Mettre en maintenance** : `php artisan down`.

**3. Remplacer le code.** Selon la façon dont l'instance a été installée.

*Avec l'archive* : la télécharger et vérifier son empreinte comme au §5, puis, en SSH :

```bash
cd ~
rm -rf club-o-clock && unzip -q club-o-clock-$V.zip      # $V : la nouvelle version

# Essai à blanc : liste ce qui serait supprimé, sans rien toucher.
rsync -a --delete --dry-run --itemize-changes \
  --exclude=/.env --exclude=/storage/ --exclude=/public/storage \
  --exclude=/.well-known/ --exclude=/.ovhconfig --exclude=/.git/ \
  club-o-clock/ ~/www/ | grep deleting

# Liste relue ? La même commande, pour de vrai.
rsync -a --delete \
  --exclude=/.env --exclude=/storage/ --exclude=/public/storage \
  --exclude=/.well-known/ --exclude=/.ovhconfig --exclude=/.git/ \
  club-o-clock/ ~/www/
```

> 🚨 **`--delete` retire du site tout ce que l'archive ne contient pas.** C'est voulu pour les anciens
> fichiers de l'application, qui sinon s'accumulent. Mais un fichier ajouté à la main partirait aussi :
> s'il apparaît dans l'essai à blanc, lui ajouter un `--exclude`. Le `.env` et `storage/` appartiennent
> au serveur et sont déjà exclus.

*En construisant soi-même* : récupérer le code **et rebuilder le front en local**.

```bash
git pull
npm ci && npm run build          # ⚠ l'étape qu'on oublie
```

> 🚨 **C'est le point de chute de cette voie.** Le code PHP et les vues voyagent par Git, les bundles
> CSS/JS, **non** (`public/build/` est gitignoré, cf. §5.1). Sauter le rebuild déploie le HTML du
> nouveau code avec le style de l'ancien, **sans aucune erreur** (cf. §10, « Le code est déployé mais le
> style ne suit pas »). `npm ci` et non `npm install` : le lockfile a pu bouger.
>
> `npm run build` inscrit une empreinte dans le bundle, ce qui rend l'oubli détectable au temps 5.

Transférer ensuite (cf. §5.2) l'arbre du projet **et** `public/build/`, en **supprimant d'abord le
dossier distant** pour ne pas accumuler les anciens bundles. Ne jamais écraser `.env` ni `storage/`.

**4. Dérouler la checklist SSH du §5.3 en entier**, VPS compris, sans sa ligne `composer install` si l'on
part de l'archive. Intégralement, y compris
`migrate --force` : transférer des fichiers ne joue pas les migrations, et une migration oubliée
tombe en 500 **après authentification**, donc invisible depuis la page d'accueil.

**5. Vérifier**, dans cet ordre :

```bash
php artisan migrate:status           # plus aucune ligne « Pending »
php artisan front:check-drift        # le bundle transféré correspond aux sources
```

puis rouvrir le site (`php artisan up`), contrôler le bundle réellement servi (§10) et charger une **vraie
page authentifiée**, en plus de l'accueil.

> ℹ️ **`composer check` n'a pas sa place ici.** C'est une porte de développement : elle exige les
> dépendances de dev, absentes d'une installation `--no-dev`, et son groupe de tests destructifs
> **efface la base**. Sur une instance en service, les contrôles de mise à jour sont ceux du temps 5.

### 9.3 Commandes utiles

```bash
php artisan club:backup            # sauvegarder la base et les fichiers du club
php artisan club:restore           # remettre une sauvegarde (remplace tout)
php artisan club:update            # finir une mise à jour : migrations, caches, contrôles (lancé par le script)
php artisan club:vapid-keys        # (re)générer les clés push
php artisan notifications:drain    # forcer l'envoi de la file
php artisan weather:refresh        # rafraîchir le cache météo
php artisan club:prune-tokens      # élaguer jetons d'auth périmés et cache météo échu
php artisan optimize:clear         # purger tous les caches
composer check                     # porte de dev : style, analyse, dérives, tests — JAMAIS en prod
```

> Les deux commandes qui **sortent sur le réseau** (`notifications:drain`, `weather:refresh`) peuvent
> échouer en SSH sur un mutualisé sans que rien ne soit cassé : leur échec n'y est pas un diagnostic
> (§10, « Les notifications ne partent pas »).

### 9.4 Récupérer les données du club

Toutes les données du club sont dans **sa** base, sur **son** hébergement : rien ne l'enferme.

- **En Excel, depuis l'administration** : les statistiques (*Admin → Dashboard*, bouton
  **XLSX**) et les journaux d'activité (*Admin → Journaux*), filtres en cours appliqués.
- **Tout le reste** — adhérents, séances, inscriptions — **par la base de données**. La sauvegarde
  du §9 en est une copie complète ; pour l'ouvrir dans un tableur, l'outil **phpMyAdmin** de
  l'hébergeur exporte chaque table au format **CSV**, qu'Excel ou LibreOffice lit directement (la
  table `users` contient les adhérents).

---

## 10. Dépannage

### Les notifications ne partent pas

Le symptôme le plus fréquent, et presque toujours l'une de ces trois causes :

| Vérifier | Commande / indice |
|---|---|
| **Le cron tourne** | Admin → Envois : un bandeau rouge « Traitement automatique interrompu » répond directement (§5.4). Sinon, tester `php cron.php` à la main (il doit tourner ~55 min puis afficher « Boucle terminée ») |
| **`NOTIF_EMAIL_DRIVER` est renseigné** | Vide → tout est marqué « livré » sans qu'aucun email ne parte (§3.1) |
| **`MAIL_MAILER` ≠ `log`** | En `log`, les emails vont dans `storage/logs/laravel.log` |

> ⚠️ **Sur mutualisé, ne pas conclure d'un `php artisan notifications:drain` lancé en SSH.** Chez
> certains hébergeurs (OVH constaté), **le PHP en session SSH n'a pas d'accès réseau sortant**,
> alors que le **même PHP lancé par le cron l'a**. La commande signale alors un échec — « 0
> envoyée(s), 1 reprogrammée(s) » — qui ne dit rien de l'état réel de l'instance : la ligne repasse
> `pending`, et **le cron l'expédie normalement une à cinq minutes plus tard**. Le retry fait son
> travail ; il n'y a ni panne, ni doublon.
>
> Conséquence : en SSH, tout ce qui sort sur le réseau échoue de la même façon — drain, météo,
> email. Ce n'est pas un signal de panne, c'est le contexte d'exécution. **Diagnostiquer par l'écran
> Admin → Envois** (§5.4), qui reflète ce que fait le cron, et non par un drain manuel. Pour forcer
> un envoi, utiliser le bouton **« Pousser »** de cet écran : il s'exécute en contexte **web**, qui a
> le réseau.
>
> Pour lever le doute sur une instance donnée, tester la sortie réseau en SSH :
>
> ```bash
> php -r '$c=curl_init("https://api.brevo.com/v3/account");
> curl_setopt($c,CURLOPT_RETURNTRANSFER,1); curl_setopt($c,CURLOPT_TIMEOUT,15); curl_exec($c);
> printf("code=%s erreur=%s\n", curl_getinfo($c,CURLINFO_HTTP_CODE), curl_error($c) ?: "aucune");'
> ```
>
> `code=401` = la sortie fonctionne (l'API répond, sans clé). `code=0` avec une erreur de connexion
> ou de résolution DNS, **alors que les emails partent en production**, confirme que seul le contexte
> SSH est coupé — et qu'il ne faut donc rien conclure d'un envoi tenté depuis là.

### Erreur 500 après un déploiement

Dans la quasi-totalité des cas : **une migration non jouée** ou **un cache périmé**.

```bash
php artisan migrate:status        # des « Pending » ?
php artisan migrate --force
php artisan optimize:clear
```

Le détail est dans `storage/logs/laravel.log` — une `QueryException` sur une colonne inconnue
confirme la migration manquante.

### Livewire ne charge pas (page figée, boutons inertes)

Trois causes distinctes, à diagnostiquer par le **message exact** dans la console du navigateur :

| Symptôme console | Cause | Correctif |
|---|---|---|
| Asset en `http://` bloqué (mixed content) | Le proxy TLS ne transmet pas `X-Forwarded-Proto` : Laravel se croit en http | Vérifier `APP_URL=https://…` dans le `.env` du serveur (`forceScheme` est déjà dans le code) |
| `net::ERR_HTTP2_PROTOCOL_ERROR` | Livewire sert le JS par une route PHP ; le HTTP/2 de l'hébergeur casse le framing | `php artisan vendor:publish --tag=livewire:assets --force` |
| `404` sur `/vendor/livewire/livewire.min.js` | Un `.htaccess` bloque `/vendor/` défensivement | `RedirectMatch 404 (?i)/vendor/(?!livewire/)` (déjà dans le code fourni) |

Après correctif : `php artisan config:clear && php artisan config:cache`, puis **rechargement forcé**
(Cmd/Ctrl + Shift + R).

> ⚠️ Un `.htaccess` cassé met **tout le site** à terre sur mutualisé : toujours tester le
> chargement d'une page **avant** de considérer une modification comme acquise.

### Le code est déployé mais le style ne suit pas (bouton mal placé, élément non stylé)

**Le symptôme classique d'un `public/build/` périmé.** `public/build/` est **gitignoré** : un
`git push` déploie le PHP et les vues, **jamais** les bundles. Si l'étape rsync/SFTP du §5.2 est
oubliée, le serveur rend le HTML du nouveau code avec le CSS de l'ancien — un élément récemment
ajouté sort alors sans aucun style, y compris sans les règles qui devaient le **masquer**.

C'est un échec **silencieux** : aucune erreur, aucun 404, la page se charge normalement. Même
mécanique que la perte des données géo d'un GPX face à un bundle JS périmé.

**Deux contrôles, à ne pas confondre — ils échouent pour des raisons différentes.**

*Le bundle local est-il à jour vis-à-vis des sources ?* (l'oubli de `npm run build`) :

```bash
php artisan front:check-drift        # inclus dans composer check
```

Il nomme les fichiers modifiés depuis le dernier build. Le même appel **en SSH sur le serveur**
répond pour le bundle transféré, puisque l'empreinte voyage avec lui.

*Le bundle transféré est-il celui du serveur ?* (l'oubli du rsync) — le hash servi doit être celui
du dernier `npm run build` :

```bash
curl -sS -A "Mozilla/5.0" https://<domaine>/login | grep -oE '/build/assets/app-[^"]+\.css'
ls public/build/assets/app-*.css        # doit donner le même nom
```

> À faire **après chaque déploiement touchant au style**. Si les noms diffèrent, rejouer le
> transfert du §5.2, puis `php artisan optimize:clear` (le cache de vues garde les Blade compilés
> de l'ancien code).

### `curl` répond 403 alors que le site marche dans le navigateur

**Ce n'est pas une panne.** Certains hébergeurs mutualisés (OVH notamment) filtrent les requêtes
sur le **User-Agent** : un `curl` nu est pris pour un robot et reçoit un `403 Forbidden` d'Apache,
avec un corps HTML générique et aucun en-tête applicatif.

Le piège est qu'il ressemble trait pour trait à une vraie panne de configuration : le 403 tombe
sur **tout**, y compris les fichiers statiques et les chemins **inexistants** (là où on attendrait
un 404), ce qui suggère à tort une racine de site mal pointée ou des permissions cassées.

```bash
curl -sS -o /dev/null -w "%{http_code}\n" https://…            # 403 — trompeur
curl -sS -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0 …" https://…  # 302/200 — la réalité
```

> **Règle** : croire le navigateur avant l'outil. Avant de conclure à une panne serveur depuis un
> script, rejouer la requête avec un User-Agent de navigateur.

### Le bouton « Google » ne fait rien

Client OAuth non configuré (§3.2), ou URI de redirection ne correspondant pas **exactement** à
`${APP_URL}/auth/google/callback`.

### Le push ne fonctionne pas sur iPhone

Comportement attendu hors **Safari 16.4+ avec PWA installée** sur l'écran d'accueil (§3.3).
L'email prend le relais.

---

## Aller plus loin

- **[README](https://github.com/stephanfo/club-o-clock/blob/main/README.md)** — présentation, architecture, flux réseau sortants
- **[Kit RGPD](RGPD.md)** — texte d'information des adhérents et fiche du registre des traitements
- **[COMPTES_DEMO.md](COMPTES_DEMO.md)** — comptes et scénarios du jeu de démonstration
- **[Formulaire de contact](https://stephane.ratelet.fr/#contact)** — une question, ou de l'aide
  pour installer l'outil dans un club
- **[CONTRIBUTING.md](../CONTRIBUTING.md)** — contribuer au projet
- **[SECURITY.md](../SECURITY.md)** — signaler une vulnérabilité
