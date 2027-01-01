<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Support\Install\EnvFile;
use App\Support\Install\ServerRequirements;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;
use RuntimeException;
use Throwable;

// Installation guidée d'une instance (#182), de l'archive transférée au premier compte admin.
//
// Trois engagements, dans cet ordre d'importance :
//   1. rien n'est écrit tant que la base n'a pas répondu ;
//   2. une valeur déjà présente dans le .env n'est jamais remplacée sans un oui explicite ;
//   3. relancée, la commande reprend où elle s'était arrêtée et ne refait pas ce qui est fait.
//
// Sans interaction (--no-interaction), elle ne demande rien et ne remplace rien : elle complète un
// .env déjà rempli. C'est ce que joue l'essai de l'archive en CI (bin/essayer-archive.sh).
class InstallCommand extends Command
{
    protected $signature = 'club:install';

    protected $description = 'Installe l\'instance du club : contrôles, .env, base de données, premier compte admin';

    private const MIN_VERSIONS = ['mysql' => '8.0', 'mariadb' => '10.6'];

    public function handle(ServerRequirements $requirements): int
    {
        if (! $this->checkServer($requirements)) {
            return self::FAILURE;
        }

        $path = $this->laravel->environmentFilePath();
        $fresh = ! is_file($path);

        if ($fresh && ! $this->input->isInteractive()) {
            $this->error("Aucun fichier {$path}. Crée-le à partir de .env.example, ou relance sans --no-interaction.");

            return self::FAILURE;
        }

        try {
            $env = EnvFile::open($path, base_path('.env.example'));
            $changes = $fresh ? $this->askIdentity($env) : $this->reviewIdentity($env);
            $database = $this->resolveDatabase($env, $fresh);

            if ($database === null) {
                $this->error('Rien n\'a été écrit. Vérifie les accès dans l\'espace client de l\'hébergeur, puis relance la commande.');

                return self::FAILURE;
            }

            $changes = [...$changes, ...$database, ...$this->secrets($env, $changes, $fresh)];

            foreach ($changes as $key => $value) {
                $env->set($key, $value);
            }

            if ($fresh || $changes !== []) {
                $env->save();
                $this->info($fresh ? "Fichier {$path} créé." : 'Fichier .env complété : '.implode(', ', array_keys($changes)).'.');
            } else {
                $this->line('Fichier .env inchangé.');
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->applyConfiguration($env);

        if (! $this->prepareDatabase() || ! $this->publishAssets() || ! $this->ensureAdmin($env)) {
            $this->newLine();
            $this->error('Installation incomplète. Corrige le point ci-dessus, puis relance : php artisan club:install');

            return self::FAILURE;
        }

        $this->showNextSteps($env);

        return self::SUCCESS;
    }

    private function checkServer(ServerRequirements $requirements): bool
    {
        $problems = $requirements->blocking();

        foreach ($requirements->warnings() as $warning) {
            $this->warn($warning);
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems === []) {
            $this->info('Serveur : PHP, extensions et dossiers conviennent.');
        }

        return $problems === [];
    }

    /**
     * Première installation : le .env n'existe pas, donc rien à préserver.
     *
     * @return array<string, string>
     */
    private function askIdentity(EnvFile $env): array
    {
        $email = $this->askUntil(
            'Email du premier compte administrateur',
            null,
            fn (string $value) => filter_var($value, FILTER_VALIDATE_EMAIL) ? mb_strtolower($value) : null,
            'Cette adresse email n\'est pas valide.',
        );

        return [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $this->askUrl(null),
            'LOG_LEVEL' => 'warning',
            'BOOTSTRAP_ADMIN_EMAIL' => $email,
            'VAPID_SUBJECT' => 'mailto:'.$email,
            // Le push ne dépend d'aucun compte tiers : les clés générées plus bas suffisent. L'email,
            // lui, attend une clé d'API et reste sur le journal.
            'NOTIF_PUSH_DRIVER' => PushChannel::class,
        ];
    }

    /**
     * .env déjà présent : on signale ce qui ressemble au modèle non rempli, on ne corrige que sur un oui.
     *
     * @return array<string, string>
     */
    private function reviewIdentity(EnvFile $env): array
    {
        $changes = [];
        $debug = filter_var($env->get('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN);

        if (($env->get('APP_ENV') !== 'production' || $debug)
            && $this->confirm('Le .env est réglé pour un poste de développement. Passer en production (APP_ENV=production, APP_DEBUG=false) ?')) {
            $changes = ['APP_ENV' => 'production', 'APP_DEBUG' => 'false'];
        }

        $url = $env->get('APP_URL');

        if (($url === '' || $url === 'http://localhost')
            && $this->confirm('L\'adresse du site (APP_URL) n\'est pas renseignée. La saisir maintenant ?')) {
            $changes['APP_URL'] = $this->askUrl(null);
        }

        return $changes;
    }

    /**
     * Trouve des accès qui fonctionnent, et rend ce qu'il faut changer au .env pour les y inscrire.
     * Null : aucun accès valable, il ne faut rien écrire.
     *
     * @return array<string, string>|null
     */
    private function resolveDatabase(EnvFile $env, bool $fresh): ?array
    {
        $current = [];

        foreach (['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
            $current[$key] = $env->get($key);
        }

        $current['DB_PORT'] = $current['DB_PORT'] ?: '3306';
        $access = $fresh ? $this->askDatabase($current) : $current;

        while (true) {
            $engine = $this->probe($access);

            if ($engine !== null) {
                break;
            }

            if (! $this->confirm($fresh ? 'Saisir à nouveau les accès à la base ?' : 'Remplacer les accès à la base inscrits dans le .env ?')) {
                return null;
            }

            $access = $this->askDatabase($access);
        }

        $changes = array_filter($access, fn (string $value, string $key) => $value !== $env->get($key), ARRAY_FILTER_USE_BOTH);
        $declared = $env->get('DB_CONNECTION');

        // Un moteur mal déclaré fait parler à Laravel le mauvais dialecte (INSTALL §5.3).
        if ($declared !== $engine) {
            if ($fresh || $declared === '' || $this->confirm("Le .env annonce DB_CONNECTION={$declared}, mais la base est {$engine}. Corriger ?")) {
                $changes['DB_CONNECTION'] = $engine;
            } else {
                $this->warn("DB_CONNECTION reste à {$declared} alors que la base est {$engine}.");
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, string>  $defaults
     * @return array<string, string>
     */
    private function askDatabase(array $defaults): array
    {
        $this->line('Accès à la base de données, fournis par l\'hébergeur. Chez OVH, l\'hôte ressemble à xxxxx.mysql.db.');

        return [
            'DB_HOST' => trim((string) $this->ask('Hôte', $defaults['DB_HOST'])),
            'DB_PORT' => trim((string) $this->ask('Port', $defaults['DB_PORT'])),
            'DB_DATABASE' => trim((string) $this->ask('Nom de la base', $defaults['DB_DATABASE'])),
            'DB_USERNAME' => trim((string) $this->ask('Utilisateur', $defaults['DB_USERNAME'])),
            'DB_PASSWORD' => (string) $this->secret('Mot de passe (la saisie reste invisible)'),
        ];
    }

    /**
     * Ouvre une vraie connexion avec ces accès, à côté de celle de l'application.
     *
     * @param  array<string, string>  $access
     * @return string|null `mysql` ou `mariadb`, null si la base ne convient pas (cause affichée)
     */
    private function probe(array $access): ?string
    {
        config(['database.connections.club_install' => [
            ...(array) config('database.connections.mysql'),
            ...$this->connectionSettings($access),
        ]]);

        try {
            $version = (string) DB::connection('club_install')->scalar('select version()');
        } catch (Throwable $e) {
            $this->error('La base ne répond pas avec ces accès : '.($e->getPrevious() ?? $e)->getMessage());

            return null;
        } finally {
            DB::purge('club_install');
        }

        $engine = Str::contains($version, 'mariadb', true) ? 'mariadb' : 'mysql';

        if (version_compare($version, self::MIN_VERSIONS[$engine], '<')) {
            $this->error("Base {$engine} {$version} trop ancienne : il faut au moins la version ".self::MIN_VERSIONS[$engine].'.');

            return null;
        }

        $this->info("Base de données : connexion réussie ({$engine} {$version}).");

        return $engine;
    }

    /**
     * @param  array<string, string>  $access
     * @return array<string, string>
     */
    private function connectionSettings(array $access): array
    {
        return [
            'host' => $access['DB_HOST'],
            'port' => $access['DB_PORT'],
            'database' => $access['DB_DATABASE'],
            'username' => $access['DB_USERNAME'],
            'password' => $access['DB_PASSWORD'],
        ];
    }

    /**
     * Secrets propres à l'instance, générés seulement s'ils manquent.
     *
     * @param  array<string, string>  $changes
     * @return array<string, string>
     */
    private function secrets(EnvFile $env, array $changes, bool $fresh): array
    {
        $secrets = [];

        if ($env->get('APP_KEY') === '') {
            $secrets['APP_KEY'] = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        }

        $public = $env->get('VAPID_PUBLIC_KEY');
        $private = $env->get('VAPID_PRIVATE_KEY');

        if ($public === '' && $private === '') {
            $keys = VAPID::createVapidKeys();
            $secrets['VAPID_PUBLIC_KEY'] = $keys['publicKey'];
            $secrets['VAPID_PRIVATE_KEY'] = $keys['privateKey'];

            if (! $fresh && $env->get('VAPID_SUBJECT') === '') {
                $email = $env->get('BOOTSTRAP_ADMIN_EMAIL');
                $secrets['VAPID_SUBJECT'] = $email !== '' ? 'mailto:'.$email : ($changes['APP_URL'] ?? $env->get('APP_URL'));
            }
        } elseif ($public === '' || $private === '') {
            // Une moitié de paire : la regénérer couperait les abonnements qui reposent sur l'autre.
            $this->warn('Une seule des deux clés VAPID est renseignée : les notifications push ne partiront pas. Retrouve la clé manquante, ou vide les deux puis relance.');
        }

        return $secrets;
    }

    /** Le .env vient de changer, mais ce processus a démarré avec l'ancien : on réaligne la mémoire. */
    private function applyConfiguration(EnvFile $env): void
    {
        if ($this->laravel->configurationIsCached()) {
            $this->callSilently('config:clear');
        }

        config([
            'app.key' => $env->get('APP_KEY'),
            'app.url' => $env->get('APP_URL'),
            'club.bootstrap_admin_email' => $env->get('BOOTSTRAP_ADMIN_EMAIL') ?: null,
        ]);

        $connection = $env->get('DB_CONNECTION');
        $settings = $this->connectionSettings([
            'DB_HOST' => $env->get('DB_HOST'),
            'DB_PORT' => $env->get('DB_PORT') ?: '3306',
            'DB_DATABASE' => $env->get('DB_DATABASE'),
            'DB_USERNAME' => $env->get('DB_USERNAME'),
            'DB_PASSWORD' => $env->get('DB_PASSWORD'),
        ]);
        $active = (array) config("database.connections.{$connection}");

        if (config('database.default') === $connection && array_diff_assoc($settings, array_intersect_key($active, $settings)) === []) {
            return;
        }

        config(['database.default' => $connection, "database.connections.{$connection}" => [...$active, ...$settings]]);
        DB::purge($connection);
    }

    private function prepareDatabase(): bool
    {
        try {
            if (! Schema::hasTable('migrations') && Schema::hasTable('users')) {
                $this->error('Cette base contient déjà les tables d\'un autre logiciel. Crée une base réservée à Club\'O\'Clock.');

                return false;
            }

            // Le chemin inexistant écarte le dump de database/schema/ : le charger demande le client
            // `mysql` en ligne de commande et proc_open(), absents de certains mutualisés, et il
            // commence par des DROP TABLE. Les migrations jouées une à une donnent le même schéma
            // (schema:check-drift le garantit) et reprennent proprement après une interruption.
            $status = $this->call('migrate', ['--force' => true, '--schema-path' => database_path('schema/aucun')]);

            if ($status !== self::SUCCESS) {
                return false;
            }

            // Une seule fois : rejoués sur une instance vivante, les seeders recréeraient les
            // entrées de catalogue que le club a renommées.
            if (User::query()->doesntExist()) {
                $this->callSilently('db:seed', ['--force' => true]);
                $this->info('Catalogues de départ : en place.');
            }
        } catch (Throwable $e) {
            $this->error('Préparation de la base interrompue : '.$e->getMessage());

            return false;
        }

        return true;
    }

    private function publishAssets(): bool
    {
        $link = public_path('storage');

        // Lien RELATIF : les mutualisés refusent souvent de suivre un lien absolu (INSTALL §5.3).
        if (! file_exists($link)) {
            if (is_link($link)) {
                @unlink($link);
            }

            if (! function_exists('symlink') || ! @symlink('../storage/app/public', $link)) {
                $this->warn('Lien public/storage non créé : le logo du club ne s\'affichera pas. À taper depuis le dossier du site :');
                $this->line('ln -s ../storage/app/public public/storage');
            }
        }

        // Déjà présent dans l'archive ; utile à qui installe depuis les sources.
        if (! is_dir(public_path('vendor/livewire'))) {
            $this->callSilently('vendor:publish', ['--tag' => 'livewire:assets', '--force' => true]);
        }

        if (! is_file(public_path('build/manifest.json'))) {
            $this->error('Le dossier public/build est absent ou incomplet : transfère-le, sinon aucune page ne s\'affichera.');

            return false;
        }

        return true;
    }

    private function ensureAdmin(EnvFile $env): bool
    {
        if (User::query()->whereJsonContains('roles', 'admin')->exists()) {
            $this->line('Compte administrateur : déjà présent, inchangé.');

            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->warn('Aucun compte administrateur. À créer avec : php artisan club:create-admin');

            return true;
        }

        $this->info('Création du premier compte administrateur.');

        do {
            $email = $env->get('BOOTSTRAP_ADMIN_EMAIL') ?: $this->ask('Email du compte');

            if ($this->call('club:create-admin', ['email' => $email]) === self::SUCCESS) {
                return true;
            }
        } while ($this->confirm('Recommencer ?', true));

        return false;
    }

    private function showNextSteps(EnvFile $env): void
    {
        $this->newLine();
        $this->info('Installation terminée.');
        $this->newLine();
        $this->line('1. Créer la tâche planifiée, sans laquelle aucune notification ne part.');
        $this->line('   Hébergement mutualisé : toutes les heures, ce fichier :');
        $this->line('   '.base_path('cron.php'));
        $this->line('   Serveur dédié ou VPS, dans la crontab de l\'utilisateur web :');
        $this->line('   * * * * * cd '.escapeshellarg(base_path()).' && '.escapeshellarg(PHP_BINARY).' artisan schedule:run >> /dev/null 2>&1');

        if ($env->get('NOTIF_EMAIL_DRIVER') === '' || in_array($env->get('MAIL_MAILER'), ['', 'log'], true)) {
            $this->line('2. Régler l\'envoi des emails dans le .env (INSTALL.md §3.1) : pour l\'instant, aucun ne part.');
        } else {
            $this->line('2. Envoi des emails : déjà réglé dans le .env.');
        }

        $this->line('3. Se connecter et paramétrer le club :');
        $this->line('   '.rtrim($env->get('APP_URL'), '/').'/login');
    }

    private function askUrl(?string $default): string
    {
        return $this->askUntil(
            'Adresse du site, par exemple https://planning.monclub.fr',
            $default,
            function (string $value): ?string {
                $url = rtrim(preg_match('#^https?://#i', $value) === 1 ? $value : 'https://'.$value, '/');

                return filter_var($url, FILTER_VALIDATE_URL) && str_contains((string) parse_url($url, PHP_URL_HOST), '.') ? $url : null;
            },
            'Cette adresse n\'est pas valide.',
        );
    }

    /** @param  callable(string): ?string  $normalize  rend la valeur à retenir, ou null si elle est refusée */
    private function askUntil(string $question, ?string $default, callable $normalize, string $refusal): string
    {
        while (true) {
            $value = $normalize(trim((string) $this->ask($question, $default)));

            if ($value !== null) {
                return $value;
            }

            $this->error($refusal);
        }
    }
}
