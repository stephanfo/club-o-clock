import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vitepress'

const SITE = 'https://cluboclock.ratelet.fr'

// Pages utiles au dépôt mais sans intérêt pour un club qui cherche un outil : plans de test,
// identifiants de démo, notes d'exploitation, poste de développement. Indexées, elles
// concurrenceraient la vitrine et la documentation d'installation dans les résultats de
// recherche. Elles restent publiées et liées — seulement exclues des moteurs et du sitemap.
const NON_INDEXEES = [
  'doc/PLAN_TESTS.md',
  'doc/PLAN_TESTS_MEMBRES.md',
  'doc/COMPTES_DEMO.md',
  'doc/RETOURS_TERRAIN.md',
  'doc/DOCKER_LOCAL.md',
]

// Description propre aux pages principales : sans elle, toutes reprennent celle du site et
// s'affichent avec la même phrase dans les résultats de recherche. Tenue ici plutôt qu'en
// frontmatter, que GitHub afficherait en tableau en tête de chaque document.
const DESCRIPTIONS = {
  'doc/index.md':
    "Documentation de Club'O'Clock, planning d'entraînement libre pour club sportif : une instance par club, installée et administrée par ses bénévoles.",
  'doc/INSTALL.md':
    "Installer Club'O'Clock pour son club : prérequis, coût, hébergement mutualisé, configuration, mise en production et premier démarrage.",
  'doc/RGPD.md':
    "Kit RGPD prêt à l'emploi pour le club : texte d'information des adhérents et fiche du registre des traitements pour Club'O'Clock.",
  'doc/CAPTURES.md':
    "Club'O'Clock en images, côté adhérent, coach et bureau : captures prises sur la démo publique, avec des données fictives.",
  'doc/PRD.md':
    "Spécification produit de Club'O'Clock : rôles, inscriptions, liste d'attente, quotas, compétitions et notifications d'un club sportif.",
  'doc/CADRAGE_TECHNIQUE.md':
    "Pourquoi Club'O'Clock repose sur Laravel, Livewire et MariaDB/MySQL en hébergement mutualisé : options comparées et arbitrages.",
}

// <title> plus court que le h1 du document, coupé sinon dans les résultats (le h1 reste tel quel).
const TITRES = {
  'doc/PRD.md': 'Spécification produit (PRD)',
  'doc/CADRAGE_TECHNIQUE.md': 'Cadrage technique',
}

// Configuration du site de documentation.
//
// Le parti pris central : les fichiers Markdown ne bougent pas. Ils restent dans `doc/` et à la
// racine du dépôt, là où GitHub les lit déjà, et c'est VitePress qui vient les chercher via
// `srcDir` + `rewrites`. Renommer `doc/` en `docs/` (ce qu'attendent la plupart des générateurs)
// aurait cassé les quarante liens relatifs qui traversent le corpus.
export default defineConfig({
  title: "Club'O'Clock",
  description: 'Le planning d’entraînement de ton club, sans le tableur partagé.',
  lang: 'fr-FR',

  // Pas de `base` : le site est monté à la racine du domaine, et c'est l'arborescence du dépôt
  // (conservée, cf. l'absence de `rewrites` plus bas) qui place naturellement la documentation
  // sous /doc/ — doc/PRD.md donne /doc/PRD.
  //
  // La vitrine `site/index.html` occupe `/`, et remplace au montage l'index que VitePress
  // génère pour la racine (cf. site/build-local.sh).

  // La racine du dépôt : c'est ce qui permet d'agréger `doc/` ET les fichiers de la racine
  // (CONTRIBUTING, SECURITY, CHANGELOG) dans un seul site sans en déplacer aucun.
  srcDir: '..',

  // `srcDir` pointant hors du dossier de config, ces deux chemins doivent être explicites :
  // sinon VitePress écrirait à la racine du dépôt. Ils sont relatifs à `site/`, pas à ce fichier.
  outDir: './.vitepress/dist',
  cacheDir: './.vitepress/.cache',

  srcExclude: [
    'CLAUDE.md',                          // instructions d'assistant, sans intérêt public
    'doc/J10_BIBLIOTHEQUE_PARCOURS.md',   // spec d'un jalon déjà livré, orpheline

    // Le README reste la vitrine du dépôt GitHub ; celle du site est `site/index.html`.
    // L'inclure ici créerait deux pages d'accueil concurrentes, avec deux contenus à tenir à jour.
    'README.md',

    'vendor/**',
    'node_modules/**',
    'storage/**',
    'site/**',
    'tests/**',
    'database/**',
    'public/**',                          // OFL-ATTRIBUTION.md n'est pas une page de doc
    '.github/**',
  ],

  // Pas de `rewrites` : les pages conservent l'arborescence du dépôt. Aplatir `doc/` vers la
  // racine du site (`'doc/:page': ':page'`) donnait des URL plus courtes, mais cassait les
  // chemins d'images relatifs de CAPTURES.md — or ces chemins doivent rester relatifs pour que
  // les captures s'affichent aussi sur GitHub, où un `src` absolu viserait la racine du domaine.
  //
  // La géométrie obtenue est donc celle du dépôt :
  //   doc/PRD.md       → /doc/PRD
  //   CONTRIBUTING.md  → /CONTRIBUTING

  // L'application n'a pas de mode sombre (aucun `prefers-color-scheme` dans les tokens) :
  // en proposer un ici créerait une incohérence avec les captures et la démo.
  appearance: false,

  lastUpdated: true,

  // Le robots.txt (écrit par build-local.sh) annonce ce sitemap : sans cette option, l'URL
  // annoncée répondait 404.
  sitemap: {
    hostname: SITE,
    transformItems: (items) => [
      // La vitrine n'est pas une page VitePress (elle écrase l'index au montage) : il faut
      // l'ajouter à la main, et en tête — c'est la page qu'on veut voir sortir.
      { url: '', changefreq: 'monthly', priority: 1.0 },
      // Même raison : pages statiques, copiées au montage.
      { url: 'hebergement.html', changefreq: 'monthly' },
      { url: 'fiche-adherents.html', changefreq: 'monthly' },
      ...items.filter((i) => !NON_INDEXEES.some((p) => i.url === p.replace(/\.md$/, '.html'))),
    ],
  },

  transformPageData: (pageData) => ({
    ...(TITRES[pageData.relativePath] && { title: TITRES[pageData.relativePath] }),
    ...(DESCRIPTIONS[pageData.relativePath] && { description: DESCRIPTIONS[pageData.relativePath] }),
  }),

  // URL canonique de chaque page, et `noindex` sur les pages listées plus haut. `follow` reste
  // permis : les liens qu'elles contiennent vers l'installation ou le PRD comptent toujours.
  transformHead: ({ pageData }) => {
    const chemin = pageData.relativePath
      .replace(/(^|\/)index\.md$/, '$1')
      .replace(/\.md$/, '.html')
    const tetes = [['link', { rel: 'canonical', href: `${SITE}/${chemin}` }]]
    if (NON_INDEXEES.includes(pageData.relativePath)) {
      tetes.push(['meta', { name: 'robots', content: 'noindex, follow' }])
    }
    return tetes
  },

  // Volontairement laissé à `false` (le défaut) : un lien mort fait échouer le build. C'est le
  // filet qui remplace la relecture manuelle des quarante liens croisés.
  // ignoreDeadLinks: false,

  head: [
    ['link', { rel: 'icon', type: 'image/svg+xml', href: '/assets/favicon.svg' }],
    ['meta', { name: 'theme-color', content: '#4338CA' }],
    ['link', { rel: 'preload', as: 'font', type: 'font/woff2', crossorigin: '',
               href: '/assets/manrope-latin-variable.woff2' }],
  ],

  vite: {
    // `srcDir` pointant sur la racine du dépôt, VitePress y chercherait son dossier `public` —
    // c'est-à-dire celui de Laravel, qui n'a rien à faire dans le site. On le désigne donc
    // explicitement. Ce qu'il contient est servi tel quel, sans hachage : c'est ce qui permet
    // au `@font-face` de pointer une URL stable, /assets/manrope-latin-variable.woff2.
    publicDir: fileURLToPath(new URL('../public', import.meta.url)),
  },

  themeConfig: {
    logo: '/assets/favicon.svg',
    siteTitle: "Club'O'Clock",
    // Même raison que « Accueil » dans nav : le titre de la barre pointe vers la vitrine, qui
    // n'est pas une page VitePress. Sans `target: '_self'`, le routeur SPA l'intercepte et
    // affiche une 404 au lieu de la page d'accueil.
    logoLink: { link: '/', target: '_self' },

    search: {
      provider: 'local',
      options: {
        translations: {
          button: { buttonText: 'Rechercher', buttonAriaLabel: 'Rechercher' },
          modal: {
            displayDetails: 'Afficher les détails',
            resetButtonTitle: 'Réinitialiser',
            backButtonTitle: 'Fermer',
            noResultsText: 'Aucun résultat pour',
            footer: {
              selectText: 'pour sélectionner',
              navigateText: 'pour naviguer',
              closeText: 'pour fermer',
            },
          },
        },
      },
    },

    // Niveaux 2-3 seulement : le PRD porte 86 titres de niveau 4, qui rendraient la colonne
    // de droite illisible. En [2,3] on obtient une trentaine d'entrées, et chaque sous-section
    // 4.x reste atteignable en un clic.
    outline: { level: [2, 3], label: 'Sur cette page' },

    nav: [
      // `target: '_self'` est INDISPENSABLE : la racine n'est pas une page VitePress mais la
      // vitrine statique (site/index.html, qui écrase l'index de VitePress au montage — cf.
      // build-local.sh). Sans lui, le routeur SPA intercepte le clic et cherche le payload JS
      // de la route « / », qui n'existe pas : l'utilisateur tombe sur une 404. Avec, le lien
      // provoque une vraie navigation du navigateur, seule façon d'atteindre la vitrine.
      { text: 'Accueil', link: '/', target: '_self' },
      { text: 'Documentation', link: '/doc/' },
      { text: 'Démo', link: 'https://demo.cluboclock.ratelet.fr/' },
      { text: 'GitHub', link: 'https://github.com/stephanfo/club-o-clock' },
    ],

    // Groupée par intention de lecture, pas par emplacement des fichiers : « j'installe »,
    // « je comprends », « je contribue ».
    sidebar: [
      {
        text: 'Démarrer',
        items: [
          { text: 'Vue d’ensemble', link: '/doc/' },
          { text: 'Mon hébergement convient-il ?', link: '/hebergement.html', target: '_self' },
          { text: 'Fiche pour les adhérents', link: '/fiche-adherents.html', target: '_self' },
          { text: 'Installation & déploiement', link: '/doc/INSTALL' },
          { text: 'Kit RGPD pour le club', link: '/doc/RGPD' },
          { text: 'Comptes de démonstration', link: '/doc/COMPTES_DEMO' },
          { text: 'L’application en images', link: '/doc/CAPTURES' },
        ],
      },
      {
        text: 'Comprendre',
        items: [
          { text: 'Spécification produit (PRD)', link: '/doc/PRD' },
          { text: 'Cadrage technique', link: '/doc/CADRAGE_TECHNIQUE' },
        ],
      },
      {
        text: 'Recetter',
        items: [
          { text: 'Plan de tests — membres', link: '/doc/PLAN_TESTS_MEMBRES' },
          { text: 'Plan de tests — technique', link: '/doc/PLAN_TESTS' },
        ],
      },
      {
        text: 'Contribuer',
        items: [
          { text: 'Guide de contribution', link: '/CONTRIBUTING' },
          { text: 'Poste de développement en conteneurs', link: '/doc/DOCKER_LOCAL' },
          { text: 'Politique de sécurité', link: '/SECURITY' },
          { text: 'Journal des versions', link: '/CHANGELOG' },
        ],
      },
    ],

    socialLinks: [
      { icon: 'github', link: 'https://github.com/stephanfo/club-o-clock' },
    ],

    editLink: {
      pattern: 'https://github.com/stephanfo/club-o-clock/edit/main/:path',
      text: 'Proposer une correction sur GitHub',
    },

    lastUpdatedText: 'Dernière mise à jour',
    docFooter: { prev: 'Précédent', next: 'Suivant' },
    darkModeSwitchLabel: 'Apparence',
    returnToTopLabel: 'Haut de page',
    sidebarMenuLabel: 'Documentation',
    outlineTitle: 'Sur cette page',

    footer: {
      message:
        'Publié sous licence AGPL-3.0 par <a href="https://stephane.ratelet.fr/">Stéphane Ratelet</a>.',
      copyright: 'Une instance par club — tes données restent chez toi.',
    },
  },
})
