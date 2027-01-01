<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupStore;
use Illuminate\Console\Command;
use RuntimeException;

// Sauvegarde restaurable de l'instance : base et storage/app/ (#186). Jouée avant chaque mise à jour,
// et à la main quand le club le souhaite. Pas de tâche planifiée : les sauvegardes quotidiennes sont
// celles de l'hébergeur (cadrage §8.2).
class BackupCommand extends Command
{
    protected $signature = 'club:backup
        {--garder='.BackupStore::KEEP.' : Nombre de sauvegardes à conserver}
        {--brut : N\'affiche que le chemin de la sauvegarde, pour un script}';

    protected $description = 'Sauvegarde la base de données et les fichiers du club';

    public function handle(BackupStore $backups): int
    {
        $keep = filter_var($this->option('garder'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($keep === false) {
            $this->error('--garder attend un nombre entier, au moins 1.');

            return self::FAILURE;
        }

        try {
            $path = $backups->create();
        } catch (RuntimeException $e) {
            $this->error('Sauvegarde impossible. '.$e->getMessage());

            return self::FAILURE;
        }

        $rotation = $backups->rotate($keep);

        if ($this->option('brut')) {
            $this->line($path);

            return self::SUCCESS;
        }

        $this->info('Sauvegarde terminée et relue : '.$path.' ('.$this->size($path).').');

        if ($rotation['deleted'] !== []) {
            $this->line('Anciennes sauvegardes supprimées : '.count($rotation['deleted']).'.');
        }

        foreach ($rotation['unreadable'] as $file) {
            $this->warn("Sauvegarde abîmée, laissée en place : {$file}");
        }

        $this->line('Elle contient des données personnelles. Télécharges-en une de temps en temps hors de l\'hébergeur.');

        return self::SUCCESS;
    }

    private function size(string $path): string
    {
        return number_format(max(0.1, filesize($path) / 1048576), 1, ',', ' ').' Mo';
    }
}
