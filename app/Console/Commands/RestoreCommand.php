<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupStore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use RuntimeException;

// Recharge une sauvegarde de club:backup, sans client `mysql` (#186). Remplace la base ET storage/app/ :
// l'une référence les fichiers de l'autre.
class RestoreCommand extends Command
{
    protected $signature = 'club:restore
        {sauvegarde? : Fichier à recharger (la plus récente par défaut)}
        {--force : Ne demande pas de confirmation}';

    protected $description = 'Recharge une sauvegarde : remplace la base de données et les fichiers du club';

    public function handle(BackupStore $backups): int
    {
        $path = $this->argument('sauvegarde') ?? $backups->files()[0] ?? null;

        if ($path === null) {
            $this->error('Aucune sauvegarde dans '.$backups->directory().'.');

            return self::FAILURE;
        }

        try {
            $manifest = $backups->verify($path);
            $date = CarbonImmutable::parse($manifest['created_at'])->tz('Europe/Paris')->isoFormat('dddd D MMMM YYYY [à] HH:mm');
            $connection = config('database.connections.'.config('database.default'));

            $this->line("Sauvegarde du {$date} : {$path}");
            $this->warn("La base « {$connection['database']} » et le dossier storage/app vont être remplacés. Tout ce qui a été saisi depuis sera perdu.");

            if (($lost = $backups->tablesLostByRestoring($path)) !== []) {
                $this->warn('Tables absentes de la sauvegarde, qui seront supprimées : '.implode(', ', $lost).'.');
            }

            if (! $this->option('force') && ! $this->confirm('Continuer ?')) {
                $this->line('Rien n\'a été modifié.');

                return self::FAILURE;
            }

            $backups->restore($path);
        } catch (RuntimeException $e) {
            $this->error('Restauration impossible. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sauvegarde restaurée.');

        return self::SUCCESS;
    }
}
