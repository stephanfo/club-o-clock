<?php

namespace Tests\Feature;

use App\Models\Discipline;
use App\Models\User;
use App\Support\Install\EnvFile;
use App\Support\Install\ServerRequirements;
use App\Support\PasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

// Le .env et le dossier public visés sont ceux d'une arborescence jetable : ces tests ne doivent
// jamais pouvoir toucher au .env du poste.
class InstallCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/coc-install-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->dir.'/public/build');
        File::ensureDirectoryExists($this->dir.'/public/vendor/livewire');
        File::put($this->dir.'/public/build/manifest.json', '{}');

        $this->app->useEnvironmentPath($this->dir);
        $this->app->loadEnvironmentFrom('.env');
        $this->app->usePublicPath($this->dir.'/public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, string> accès à la base de test, tels qu'un club les saisirait */
    private function access(): array
    {
        $c = config('database.connections.'.config('database.default'));

        return [
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_HOST' => (string) $c['host'],
            'DB_PORT' => (string) $c['port'],
            'DB_DATABASE' => (string) $c['database'],
            'DB_USERNAME' => (string) $c['username'],
            'DB_PASSWORD' => (string) $c['password'],
        ];
    }

    /** @param  array<string, string>  $values */
    private function writeEnv(array $values): string
    {
        File::put($this->dir.'/.env', "# Notes du club\n");
        $env = EnvFile::open($this->dir.'/.env', '');

        foreach ($values as $key => $value) {
            $env->set($key, $value);
        }

        $env->save();

        return File::get($this->dir.'/.env');
    }

    /** @return array<string, string> */
    private function completeEnv(): array
    {
        return [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'APP_URL' => 'https://planning.exemple.fr',
            'BOOTSTRAP_ADMIN_EMAIL' => 'bureau@exemple.fr',
            'VAPID_PUBLIC_KEY' => 'publique',
            'VAPID_PRIVATE_KEY' => 'privee',
            ...$this->access(),
        ];
    }

    private function env(string $key): string
    {
        return EnvFile::open($this->dir.'/.env', '')->get($key);
    }

    public function test_premiere_installation_de_bout_en_bout(): void
    {
        $db = $this->access();

        $this->artisan('club:install')
            ->expectsQuestion('Email du premier compte administrateur', 'Bureau@Exemple.fr')
            ->expectsQuestion('Adresse du site, par exemple https://planning.monclub.fr', 'planning.exemple.fr/')
            ->expectsQuestion('Hôte', $db['DB_HOST'])
            ->expectsQuestion('Port', $db['DB_PORT'])
            ->expectsQuestion('Nom de la base', $db['DB_DATABASE'])
            ->expectsQuestion('Utilisateur', $db['DB_USERNAME'])
            ->expectsQuestion('Mot de passe (la saisie reste invisible)', $db['DB_PASSWORD'])
            ->expectsQuestion('Prénom', 'Alex')
            ->expectsQuestion('Nom', 'Martin')
            ->expectsQuestion('Mot de passe (min. '.PasswordPolicy::MIN.' caractères)', 'une phrase de passe longue')
            ->expectsOutputToContain(base_path('cron.php'))
            ->expectsOutputToContain('https://planning.exemple.fr/login')
            ->assertSuccessful();

        $this->assertSame('production', $this->env('APP_ENV'));
        $this->assertSame('false', $this->env('APP_DEBUG'));
        $this->assertSame('https://planning.exemple.fr', $this->env('APP_URL'));
        $this->assertSame($db['DB_CONNECTION'], $this->env('DB_CONNECTION'));
        $this->assertSame($db['DB_PASSWORD'], $this->env('DB_PASSWORD'));
        $this->assertStringStartsWith('base64:', $this->env('APP_KEY'));
        $this->assertNotSame('', $this->env('VAPID_PRIVATE_KEY'));
        $this->assertTrue(Discipline::query()->exists());
        $this->assertSame('../storage/app/public', readlink($this->dir.'/public/storage'));

        $admin = User::where('email', 'bureau@exemple.fr')->sole();
        $this->assertContains('admin', collect($admin->roles)->map(fn ($r) => $r->value ?? $r)->all());
    }

    public function test_relancee_sur_une_instance_complete_elle_ne_change_rien(): void
    {
        $before = $this->writeEnv($this->completeEnv());
        $admin = User::factory()->create(['roles' => ['admin']]);
        $password = $admin->password;

        $this->artisan('club:install')
            ->expectsOutputToContain('Fichier .env inchangé.')
            ->expectsOutputToContain('déjà présent, inchangé')
            ->assertSuccessful();

        $this->assertSame($before, File::get($this->dir.'/.env'));
        $this->assertSame(1, User::count());
        $this->assertSame($password, $admin->fresh()->password);
        // Une instance vivante n'est pas resemée : le club a pu renommer ses catalogues.
        $this->assertFalse(Discipline::query()->exists());
    }

    public function test_elle_ne_complete_que_ce_qui_manque(): void
    {
        $this->writeEnv([...$this->completeEnv(), 'APP_KEY' => '', 'PERSO' => 'garde moi']);
        User::factory()->create(['roles' => ['admin']]);

        $this->artisan('club:install')->assertSuccessful();

        $this->assertStringStartsWith('base64:', $this->env('APP_KEY'));
        $this->assertSame('publique', $this->env('VAPID_PUBLIC_KEY'));
        $this->assertSame('garde moi', $this->env('PERSO'));
        $this->assertStringContainsString('# Notes du club', File::get($this->dir.'/.env'));
    }

    public function test_base_injoignable_a_la_premiere_installation_aucun_fichier_cree(): void
    {
        $this->artisan('club:install')
            ->expectsQuestion('Email du premier compte administrateur', 'bureau@exemple.fr')
            ->expectsQuestion('Adresse du site, par exemple https://planning.monclub.fr', 'https://planning.exemple.fr')
            ->expectsQuestion('Hôte', '127.0.0.1')
            ->expectsQuestion('Port', '1')
            ->expectsQuestion('Nom de la base', 'club')
            ->expectsQuestion('Utilisateur', 'club')
            ->expectsQuestion('Mot de passe (la saisie reste invisible)', 'faux')
            ->expectsConfirmation('Saisir à nouveau les accès à la base ?', 'no')
            ->expectsOutputToContain('Rien n\'a été écrit')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->dir.'/.env');
        $this->assertSame(0, User::count());
    }

    public function test_base_injoignable_avec_un_env_existant_le_laisse_intact(): void
    {
        $before = $this->writeEnv([...$this->completeEnv(), 'APP_KEY' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']);

        $this->artisan('club:install')
            ->expectsConfirmation('Remplacer les accès à la base inscrits dans le .env ?', 'no')
            ->assertFailed();

        $this->assertSame($before, File::get($this->dir.'/.env'));
    }

    public function test_un_refus_laisse_les_valeurs_de_developpement(): void
    {
        $this->writeEnv([...$this->completeEnv(), 'APP_ENV' => 'local', 'APP_URL' => 'http://localhost']);
        User::factory()->create(['roles' => ['admin']]);

        $this->artisan('club:install')
            ->expectsConfirmation('Le .env est réglé pour un poste de développement. Passer en production (APP_ENV=production, APP_DEBUG=false) ?', 'no')
            ->expectsConfirmation('L\'adresse du site (APP_URL) n\'est pas renseignée. La saisir maintenant ?', 'no')
            ->assertSuccessful();

        $this->assertSame('local', $this->env('APP_ENV'));
        $this->assertSame('http://localhost', $this->env('APP_URL'));
    }

    public function test_sans_interaction_elle_exige_un_env_et_ne_cree_pas_de_compte(): void
    {
        $this->artisan('club:install', ['--no-interaction' => true])->assertFailed();
        $this->assertFileDoesNotExist($this->dir.'/.env');

        $this->writeEnv($this->completeEnv());

        $this->artisan('club:install', ['--no-interaction' => true])
            ->expectsOutputToContain('php artisan club:create-admin')
            ->assertSuccessful();

        $this->assertSame(0, User::count());
        $this->assertTrue(Discipline::query()->exists());
    }

    public function test_un_serveur_inadapte_arrete_tout_avant_la_premiere_question(): void
    {
        $this->mock(ServerRequirements::class, function ($mock) {
            $mock->shouldReceive('blocking')->andReturn(['Extension gd : absente.']);
            $mock->shouldReceive('warnings')->andReturn([]);
        });

        $this->artisan('club:install')->expectsOutputToContain('Extension gd : absente.')->assertFailed();

        $this->assertFileDoesNotExist($this->dir.'/.env');
    }

    public function test_un_stockage_dans_le_dossier_public_est_refuse(): void
    {
        $this->assertSame([], app(ServerRequirements::class)->blocking());

        config(['filesystems.disks.local.root' => public_path('fichiers')]);

        $this->assertStringContainsString('lisible sans connexion', implode(' ', app(ServerRequirements::class)->blocking()));
    }
}
