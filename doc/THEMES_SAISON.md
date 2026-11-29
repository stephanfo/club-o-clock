# Thèmes de saison

Habiller temporairement la production pour un événement (Octobre rose, Halloween…), **sans code** :
tout passe par Admin → Paramètres du club (3 couleurs + logo). `ClubPalette` dérive les nuances et
le texte posé dessus par contraste WCAG. Exercice fait le 2026-10-04.

## Règles

- **Ne pas changer les icônes PWA** : iOS ne met jamais à jour l'icône installée, Android avec des
  jours de retard → confusion. Seuls couleurs + logo.
- Les **3 couleurs** comptent : principale, accent, et **info** (natation, liens, bandeaux).
- Valeurs locales habituelles : `#4338CA` · `#F59E0B` · `#0891B2`, logo neutre (`logo_path` null).
  Relever celles de la production avant le premier changement, pour pouvoir y revenir.

## Palettes retenues

| Thème | Période | Principale · accent · info | Logo |
|---|---|---|---|
| Octobre rose | → 24/10 | `#D6246E` · `#F9A8C9` · `#7E22CE` | ruban rose `#EC4F95` |
| Halloween | 25/10 → 01/11 | `#EA580C` · `#7C3AED` · `#15803D` | citrouille lanterne, visage évidé |
| Movember | 02 → 30/11 | `#1F2937` · `#38BDF8` · `#A16207` | moustache bleu ciel |
| Noël | 01/12 → 06/01 | `#B91C1C` · `#EAB308` · `#15803D` | sapin, étoile or, boules évidées |

## Dessiner un logo de thème

- Le logo s'affiche sur **fond blanc** (barre latérale desktop) **et sur le bandeau de la couleur
  principale** (topbar mobile, connexion) : un logo de la couleur principale y disparaît → **liseré
  blanc** autour (~13 px sur 512).
- Le **filigrane** du bandeau rend le logo en `filter: brightness(0) invert(1)` à 10 %
  (`club-app.css`) : tout pixel opaque devient blanc. Les détails à voir en filigrane doivent être
  **évidés** (transparents). Le liseré compte dans la silhouette : sur une forme fine (flocon), le
  réduire.
- Un logo sombre sur un bandeau sombre ne laisse voir que son liseré → prendre une teinte claire.
- Dessin en Python/PIL, 512 × 512 PNG transparent, suréchantillonné × 4. Vérifier sur une planche :
  blanc / haut du bandeau / bas du bandeau / filigrane simulé, à 60 px et ~36 px.

## Essayer en local

La base locale contient de vraies saisies (cf. [Pièges techniques](PIEGES_TECHNIQUES.md#bases-locales)) :
**toujours remettre les valeurs d'origine** à la fin.

- Poser couleurs + `logo_path` via tinker sur `ClubSettings::first()`, puis `flushCache()` (le CSS de
  palette est en cache permanent). Logo temporaire dans `storage/app/public/logos/_essai/`, supprimé
  après.
- `php artisan serve --host=0.0.0.0` obligatoire : les URL de stockage partent sur `APP_URL` (IP LAN),
  un serveur sur 127.0.0.1 donne un logo cassé.
- Captures pour le bureau : script Playwright temporaire dans `tests/E2E/` (importe `lib.mjs`,
  connexion par `auth.php`), supprimé après. Compte `marie@demo.club`, `deviceScaleFactor: 2`,
  accueil / planning / connexion mobile + planning desktop recadré (~1150 px à 2×), une planche par
  thème (logo, dates, pastilles) + une vue d'ensemble.
- Pour un nouveau thème : proposer les 3 couleurs, essayer en local, montrer les captures avant de
  livrer.
