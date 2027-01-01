<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupStore;
use App\Support\FrontBuild;
use App\Support\Install\PublicAssets;
use App\Support\Install\ServerRequirements;
use App\Support\Update\Caches;
use App\Support\Update\LoginPage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

// Seconde moitié d'une mise à jour (#186) : ce qui suit le remplacement des fichiers, joué par le
// NOUVEAU code. La première (archive, maintenance, sauvegarde, échange des fichiers) est le travail de
// bin/mettre-a-jour.sh, qui appelle cette commande. Relançable : chaque étape l'est.
class UpdateCommand extends Command
{
    protected $signature = 'club:update
        {--sauvegarde= : Sauvegarde déjà faite par club:backup (sinon la commande en crée une)}';

    protected $description = 'Termine une mise à jour : sauvegarde, migrations, caches et vérifications';

    private ?string $backup = null;

    public function handle(
        BackupStore $backups,
        ServerRequirements $requirements,
        PublicAssets $assets,
        Caches $caches,
        LoginPage $login,
    ): int {
        try {
            $this->step('Contrôle du serveur');
            $this->checkServer($requirements);

            // Avant toute migration, et sans exception possible : elle ne se défait pas.
            $this->step('Sauvegarde');
            $this->backup = $this->secureBackup($backups);
            $this->line($this->backup);

            $this->step('Base de données');
            if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
                throw new RuntimeException('Les migrations ont échoué.');
            }

            $this->step('Fichiers publics');
            if (! $assets->linkStorage()) {
                $this->warn('Lien public/storage non créé : le logo du club ne s\'affichera pas. À taper depuis le dossier du site :');
                $this->line(PublicAssets::MANUAL_LINK);
            }
            $assets->publishLivewire();

            $this->step('Vérifications');
            $caches->clear();
            $this->checkMigrations();
            $this->checkFront();
            $this->expectLogin($login->fromInside());

            $this->step('Caches');
            $caches->build();
            $this->checkWeb($login);
        } catch (Throwable $e) {
            $this->newLine();
            $this->error('Mise à jour interrompue. '.$e->getMessage());
            $this->showWayBack();

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Mise à jour terminée et vérifiée.');

        return self::SUCCESS;
    }

    private function checkServer(ServerRequirements $requirements): void
    {
        foreach ($requirements->warnings() as $warning) {
            $this->warn($warning);
        }

        if (($problems = $requirements->blocking()) !== []) {
            throw new RuntimeException(implode("\n", $problems));
        }
    }

    private function secureBackup(BackupStore $backups): string
    {
        $path = $this->option('sauvegarde');

        if ($path === null) {
            $path = $backups->create();
            $backups->rotate();

            return $path;
        }

        $date = CarbonImmutable::parse($backups->verify($path)['created_at']);

        // Une mise à jour reprise par le script a laissé le site fermé : rien n'a été saisi depuis.
        if ($date->lt(now()->subDay()) && ! $this->isDrivenByScript()) {
            throw new RuntimeException("{$path} a plus de 24 heures : relance sans --sauvegarde pour en faire une neuve.");
        }

        return $path;
    }

    private function checkMigrations(): void
    {
        $migrator = $this->laravel->make('migrator');
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
        $pending = array_diff($files, $migrator->getRepository()->getRan());

        if ($pending !== []) {
            throw new RuntimeException('Migrations encore en attente : '.implode(', ', $pending).'.');
        }

        $this->line('Migrations : à jour.');
    }

    private function checkFront(): void
    {
        $front = $this->laravel->make(FrontBuild::class);

        // front:check-drift tolère un front absent, normal sur un poste de développement. Pas ici.
        if (! $front->isBuilt()) {
            throw new RuntimeException('Le dossier public/build est absent ou incomplet.');
        }

        if ($this->callSilently('front:check-drift') !== self::SUCCESS) {
            throw new RuntimeException('Le front compilé ne correspond pas au code : php artisan front:check-drift dit pourquoi.');
        }

        $this->line('Front compilé : conforme au code.');
    }

    private function expectLogin(int $status): void
    {
        if ($status !== 200) {
            throw new RuntimeException("La page de connexion répond {$status} au lieu de 200. Détail dans storage/logs/.");
        }

        $this->line('Page de connexion : 200.');
    }

    private function checkWeb(LoginPage $login): void
    {
        $status = $login->fromWeb();

        // Injoignable, ou arrêté par une protection placée devant le site : on ne sait pas, et ce
        // n'est pas un échec de la mise à jour.
        if ($status === null || $status === 401 || $status === 403) {
            $this->warn('Le serveur n\'a pas pu ouvrir '.url('/login').' par le web : ouvre cette page toi-même à la fin.');

            return;
        }

        $this->expectLogin($status);
    }

    private function showWayBack(): void
    {
        if ($this->backup === null) {
            $this->line('La base de données n\'a pas été modifiée.');
        } else {
            $this->line('Sauvegarde d\'avant la mise à jour : '.$this->backup);
        }

        // Le script a gardé l'ancien code : lui seul sait le remettre.
        if ($this->isDrivenByScript()) {
            return;
        }

        $this->line('Après correction, relance : php artisan club:update');

        if ($this->backup !== null) {
            $this->line('Pour revenir en arrière, remets les fichiers de l\'ancienne version, puis lance :');
            $this->line('php artisan club:restore '.escapeshellarg($this->backup));
        }
    }

    private function isDrivenByScript(): bool
    {
        return is_file(storage_path('mise-a-jour/en-cours'));
    }

    private function step(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>→ {$title}</>");
    }
}
