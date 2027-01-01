<?php

/**
 * Club'O'Clock : vérification d'un hébergement, avant toute installation.
 *
 * Mode d'emploi : déposer ce seul fichier dans le dossier web de l'hébergement, l'ouvrir dans un
 * navigateur, lire le résultat, puis LE SUPPRIMER.
 *
 * Il ne demande aucun identifiant, n'envoie rien à personne et ne modifie rien. Pour tester le droit
 * d'écriture, il crée un fichier temporaire vide à côté de lui et l'efface aussitôt.
 *
 * ⚠️ SYNTAXE PHP 5.4, volontairement. Le fichier doit s'exécuter sur un PHP trop ancien pour pouvoir
 * le signaler : ni `??`, ni types scalaires, ni `match`, ni fonctions fléchées. Une seule de ces
 * écritures donnerait une page blanche au lieu du diagnostic.
 *
 * Réutilisation (`club:install`, #182) : définir CLUBOCLOCK_CONTROLES_SEULS avant l'inclusion donne
 * accès aux fonctions sans rien afficher.
 */
define('CLUBOCLOCK_PHP_MIN', '8.3.0');

/** Extensions requises, avec ce qui ne marche pas sans elles. Même liste qu'INSTALL.md §1. */
function cluboclock_extensions_requises()
{
    return [
        'pdo_mysql' => 'la base de données',
        'mbstring' => 'les textes accentués',
        'openssl' => 'le chiffrement et les notifications',
        'bcmath' => 'les notifications',
        'intl' => 'les dates en français',
        'fileinfo' => 'le contrôle des fichiers envoyés',
        'zip' => 'les exports Excel',
        'gd' => 'les images',
        'curl' => 'les emails, les notifications et la météo',
        'dom' => 'les emails et les exports Excel',
        'simplexml' => 'les exports Excel',
        'xml' => 'les emails et les exports Excel',
        'xmlreader' => 'les exports Excel',
        'xmlwriter' => 'les exports Excel',
        'libxml' => 'les emails et les exports Excel',
        'zlib' => 'les exports Excel',
        'iconv' => 'les textes accentués',
        'ctype' => 'le fonctionnement général',
        'filter' => 'le fonctionnement général',
        'session' => 'la connexion des adhérents',
        'tokenizer' => 'le fonctionnement général',
    ];
}

/** Relève l'état réel du serveur. Séparé des contrôles pour que ceux-ci soient testables. */
function cluboclock_etat($dossier)
{
    $extensions = [];
    foreach (array_merge(array_keys(cluboclock_extensions_requises()), ['exif']) as $nom) {
        if (extension_loaded($nom)) {
            $extensions[] = $nom;
        }
    }

    $gd = function_exists('gd_info') ? gd_info() : [];

    // is_writable() se trompe sur certains montages réseau : seule une vraie écriture fait foi.
    // tempnam() se rabat en silence sur le dossier système : vérifier où le fichier a atterri.
    $ecriture = false;
    $essai = @tempnam($dossier, 'coc');
    if ($essai !== false) {
        $ecriture = realpath(dirname($essai)) === realpath($dossier);
        @unlink($essai);
    }

    return [
        'php' => PHP_VERSION,
        'extensions' => $extensions,
        'webp' => ! empty($gd['WebP Support']),
        'ecriture' => $ecriture,
    ];
}

/**
 * Chaque contrôle : nom, etat (« ok », « echec » ou « conseil »), message (quoi faire sinon).
 */
function cluboclock_controles($etat)
{
    $controles = [];
    $phpOk = version_compare($etat['php'], CLUBOCLOCK_PHP_MIN, '>=');

    $controles[] = [
        'nom' => 'Version de PHP : '.$etat['php'],
        'etat' => $phpOk ? 'ok' : 'echec',
        'message' => $phpOk ? '' : 'Il faut PHP 8.3 ou plus récent. La version se choisit en général dans '
            .'l\'espace client de l\'hébergeur. Change-la, puis recharge cette page : les extensions '
            .'dépendent de la version. Si PHP 8.3 n\'est pas proposé, cet hébergement ne convient pas.',
    ];

    foreach (cluboclock_extensions_requises() as $nom => $usage) {
        $ok = in_array($nom, $etat['extensions'], true);
        $controles[] = [
            'nom' => 'Extension '.$nom,
            'etat' => $ok ? 'ok' : 'echec',
            'message' => $ok ? '' : 'Nécessaire pour '.$usage.'. Active-la dans les réglages PHP de '
                .'l\'espace client, ou demande à l\'hébergeur : « Pouvez-vous activer l\'extension PHP '
                .$nom.' ? »',
        ];
    }

    if (in_array('gd', $etat['extensions'], true)) {
        $controles[] = [
            'nom' => 'Images WebP (extension gd)',
            'etat' => $etat['webp'] ? 'ok' : 'echec',
            'message' => $etat['webp'] ? '' : 'Nécessaire pour les photos du trombinoscope. Demande à '
                .'l\'hébergeur : « L\'extension gd peut-elle être fournie avec la prise en charge de WebP ? »',
        ];
    }

    $exif = in_array('exif', $etat['extensions'], true);
    $controles[] = [
        'nom' => 'Extension exif (recommandée)',
        'etat' => $exif ? 'ok' : 'conseil',
        'message' => $exif ? '' : 'L\'application fonctionne sans, mais certaines photos prises au '
            .'téléphone resteront couchées. À activer si l\'hébergeur le propose.',
    ];

    $controles[] = [
        'nom' => 'Écriture de fichiers dans ce dossier',
        'etat' => $etat['ecriture'] ? 'ok' : 'echec',
        'message' => $etat['ecriture'] ? '' : 'PHP ne peut pas écrire ici, or l\'application doit enregistrer '
            .'des fichiers. Vérifie les droits du dossier dans le gestionnaire de fichiers, ou demande à '
            .'l\'hébergeur comment autoriser PHP à écrire dans un dossier.',
    ];

    return $controles;
}

/** Ce que PHP ne peut pas savoir depuis cette page : à annoncer, jamais à passer sous silence. */
function cluboclock_non_verifies()
{
    return [
        'L\'accès SSH, indispensable pour installer et mettre à jour.',
        'La version de la base de données : MySQL 8.0 ou MariaDB 10.6 au minimum.',
        'La tâche planifiée, qui doit pouvoir lancer un fichier PHP toutes les heures et durer 55 minutes.',
        'La version de PHP en SSH et dans la tâche planifiée : elle peut différer de celle de cette page.',
    ];
}

function cluboclock_nombre_echecs($controles)
{
    $echecs = 0;
    foreach ($controles as $controle) {
        if ($controle['etat'] === 'echec') {
            $echecs++;
        }
    }

    return $echecs;
}

if (defined('CLUBOCLOCK_CONTROLES_SEULS')) {
    return;
}

$controles = cluboclock_controles(cluboclock_etat(dirname(__FILE__)));
$echecs = cluboclock_nombre_echecs($controles);
$verdict = $echecs === 0
    ? 'Rien ne bloque parmi les points vérifiés ici.'
    : ($echecs === 1 ? '1 point à régler.' : $echecs.' points à régler.');
$libelles = ['ok' => 'OK', 'echec' => 'À régler', 'conseil' => 'Conseillé'];

if (! headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
}
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Club'O'Clock : vérification de l'hébergement</title>
<style>
  body { font: 16px/1.5 system-ui, sans-serif; color: #1a1a1a; max-width: 44rem; margin: 0 auto; padding: 1.5rem 1rem 3rem; }
  h1 { font-size: 1.5rem; line-height: 1.2; }
  h2 { font-size: 1.1rem; margin-top: 2rem; }
  .verdict, .supprimer { padding: 1rem; border-radius: 8px; font-weight: 600; }
  .verdict { background: #eef2ff; }
  .supprimer { background: #fef3c7; }
  .points { list-style: none; padding: 0; }
  .points li { border-bottom: 1px solid #e2e5ea; padding: .6rem 0; overflow-wrap: anywhere; }
  .points b { display: inline-block; min-width: 6rem; }
  .ok b { color: #15803d; }
  .echec b { color: #b91c1c; }
  .conseil b { color: #92400e; }
  .points p { margin: .3rem 0 0; color: #374151; }
</style>
</head>
<body>
<h1>Cet hébergement convient-il à Club'O'Clock ?</h1>
<p class="verdict"><?php echo $verdict; ?></p>
<p class="supprimer">Supprime ce fichier de l'hébergement après lecture : tant qu'il est en ligne, n'importe
qui peut consulter ce résultat.</p>

<h2>Ce qui a été vérifié</h2>
<ul class="points">
<?php foreach ($controles as $controle) { ?>
  <li class="<?php echo $controle['etat']; ?>"><b><?php echo $libelles[$controle['etat']]; ?></b>
    <?php echo htmlspecialchars($controle['nom'], ENT_QUOTES, 'UTF-8'); ?>

<?php if ($controle['message'] !== '') { ?>
    <p><?php echo htmlspecialchars($controle['message'], ENT_QUOTES, 'UTF-8'); ?></p>
<?php } ?>
  </li>
<?php } ?>
</ul>

<h2>Ce que cette page ne peut pas vérifier</h2>
<ul>
<?php foreach (cluboclock_non_verifies() as $point) { ?>
  <li><?php echo htmlspecialchars($point, ENT_QUOTES, 'UTF-8'); ?></li>
<?php } ?>
</ul>
<p>Les questions à poser à l'hébergeur sont prêtes à copier sur
<a href="https://cluboclock.ratelet.fr/hebergement.html" rel="noreferrer">cluboclock.ratelet.fr/hebergement.html</a>.</p>
</body>
</html>
