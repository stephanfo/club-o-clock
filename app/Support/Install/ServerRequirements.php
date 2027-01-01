<?php

namespace App\Support\Install;

// Ce que le serveur doit offrir avant d'installer quoi que ce soit. PHP et ses extensions viennent
// de site/verifier-hebergement.php, le script que le club a déjà pu jouer avant de choisir son
// hébergeur : une seule liste, donc un seul verdict.
class ServerRequirements
{
    /** Dossiers où l'application écrit. Un client SFTP oublie volontiers les dossiers vides. */
    private const WRITABLE = [
        'bootstrap/cache',
        'storage/app/private',
        'storage/app/public',
        'storage/framework/cache/data',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/logs',
    ];

    /** @return list<string> ce qui interdit d'installer, et quoi faire */
    public function blocking(): array
    {
        $problems = [];

        foreach ($this->hostingChecks() as $check) {
            if ($check['etat'] === 'echec') {
                $problems[] = $check['nom'].' : '.$check['message'];
            }
        }

        foreach (self::WRITABLE as $directory) {
            $path = base_path($directory);

            if (! is_dir($path)) {
                @mkdir($path, 0755, true);
            }

            if (! $this->isWritable($path)) {
                $problems[] = "Dossier {$directory} : PHP ne peut pas y écrire. Corrige ses droits, puis relance la commande.";
            }
        }

        // Traces GPX, pièces jointes et photos sont servies par une route authentifiée : dans
        // public/, elles seraient lisibles de tous.
        $objects = (string) config('filesystems.disks.local.root');

        if (str_starts_with(rtrim($objects, '/').'/', rtrim(public_path(), '/').'/')) {
            $problems[] = "Stockage des fichiers ({$objects}) : il est dans le dossier public, donc lisible sans connexion.";
        }

        return $problems;
    }

    /** @return list<string> ce qui n'empêche pas d'installer mais mérite d'être lu */
    public function warnings(): array
    {
        $warnings = [];

        foreach ($this->hostingChecks() as $check) {
            if ($check['etat'] === 'conseil') {
                $warnings[] = $check['nom'].' : '.$check['message'];
            }
        }

        // Fichiers cachés, donc souvent oubliés par un client SFTP. Sans celui de la racine, un
        // mutualisé qui sert ce dossier expose le .env.
        foreach (['.htaccess', 'public/.htaccess'] as $file) {
            if (! is_file(base_path($file))) {
                $warnings[] = "Le fichier {$file} est absent. Sur un hébergement mutualisé, transfère-le avant d'ouvrir le site : il protège le .env.";
            }
        }

        return $warnings;
    }

    /** @return list<array{nom: string, etat: string, message: string}> */
    private function hostingChecks(): array
    {
        defined('CLUBOCLOCK_CONTROLES_SEULS') || define('CLUBOCLOCK_CONTROLES_SEULS', true);
        require_once base_path('site/verifier-hebergement.php');

        return cluboclock_controles(cluboclock_etat(storage_path()));
    }

    /** Écriture réelle : is_writable() se trompe sur certains montages réseau. */
    private function isWritable(string $path): bool
    {
        $probe = is_dir($path) ? @tempnam($path, 'coc') : false;

        if ($probe === false) {
            return false;
        }

        $landed = realpath(dirname($probe)) === realpath($path);
        @unlink($probe);

        return $landed;
    }
}
