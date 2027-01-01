<?php

namespace Tests\Feature;

use App\Support\Backup\BackupStore;
use App\Support\FrontBuild;
use App\Support\Install\PublicAssets;
use App\Support\Install\ServerRequirements;
use App\Support\Update\Caches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

// La sauvegarde et les caches sont remplacés : l'une est éprouvée par BackupCommandTest, les autres
// écriraient dans le bootstrap/cache du dépôt. Le parcours réel est celui de bin/essayer-mise-a-jour.sh.
class UpdateCommandTest extends TestCase
{
    use RefreshDatabase;

    private const BACKUP = '/sauvegardes/sauvegarde-2026-10-04-120000.zip';

    private string $dir;

    private BackupStore&MockInterface $backups;

    private Caches&MockInterface $caches;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/coc-update-'.bin2hex(random_bytes(6));

        foreach (['public/build', 'storage/app/public', 'storage/framework/views', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/logs', 'storage/mise-a-jour'] as $sub) {
            File::ensureDirectoryExists($this->dir.'/'.$sub);
        }

        File::put($this->dir.'/public/build/manifest.json', '{}');
        $this->app->usePublicPath($this->dir.'/public');
        $this->app->useStoragePath($this->dir.'/storage');
        $front = new FrontBuild(base_path(), $this->dir.'/public/build');
        $front->writeStamp();
        $this->app->instance(FrontBuild::class, $front);
        $this->withoutVite();

        $this->mock(ServerRequirements::class, function (MockInterface $mock) {
            $mock->shouldReceive('warnings')->andReturn([])->byDefault();
            $mock->shouldReceive('blocking')->andReturn([])->byDefault();
        });
        $this->backups = $this->mock(BackupStore::class);
        $this->caches = $this->mock(Caches::class, function (MockInterface $mock) {
            $mock->shouldReceive('clear')->byDefault();
            $mock->shouldReceive('build')->byDefault();
        });
        // Livewire fixe sa destination au démarrage : publié ici, il irait dans le public/ du dépôt.
        $this->partialMock(PublicAssets::class, function (MockInterface $mock) {
            $mock->shouldReceive('publishLivewire')->byDefault();
        });
        Http::fake(['*' => Http::response('ok')]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function backupSucceeds(): void
    {
        $this->backups->shouldReceive('create')->once()->andReturn(self::BACKUP);
        $this->backups->shouldReceive('rotate')->once()->andReturn(['deleted' => [], 'unreadable' => []]);
    }

    /** Retire une migration du registre : elle redevient « en attente ». */
    private function forgetLastMigration(): string
    {
        $name = (string) DB::table('migrations')->orderByDesc('id')->value('migration');
        DB::table('migrations')->where('migration', $name)->delete();

        return $name;
    }

    public function test_une_mise_a_jour_reussie_va_jusqu_aux_caches(): void
    {
        $this->backupSucceeds();
        $this->caches->shouldReceive('build')->once();

        $this->artisan('club:update')->expectsOutputToContain('Mise à jour terminée et vérifiée.')->assertSuccessful();

        $this->assertSame('../storage/app/public', readlink($this->dir.'/public/storage'));
    }

    public function test_sans_sauvegarde_reussie_rien_n_est_migre(): void
    {
        $pending = $this->forgetLastMigration();
        $this->backups->shouldReceive('create')->once()->andThrow(new RuntimeException('disque plein'));
        $this->caches->shouldNotReceive('build');

        $this->artisan('club:update')
            ->expectsOutputToContain('disque plein')
            ->expectsOutputToContain('La base de données n\'a pas été modifiée.')
            ->assertFailed();

        $this->assertFalse(DB::table('migrations')->where('migration', $pending)->exists());
    }

    public function test_une_sauvegarde_fournie_mais_abimee_ou_trop_vieille_est_refusee(): void
    {
        $pending = $this->forgetLastMigration();
        $this->backups->shouldReceive('verify')->with('abimee.zip')->andThrow(new RuntimeException('abimee.zip est abîmée'));
        $this->backups->shouldReceive('verify')->with('vieille.zip')->andReturn(['created_at' => now()->subHours(25)->toIso8601String()]);
        $this->backups->shouldNotReceive('create');

        $this->artisan('club:update', ['--sauvegarde' => 'abimee.zip'])->expectsOutputToContain('est abîmée')->assertFailed();
        $this->artisan('club:update', ['--sauvegarde' => 'vieille.zip'])->expectsOutputToContain('plus de 24 heures')->assertFailed();

        $this->assertFalse(DB::table('migrations')->where('migration', $pending)->exists());
    }

    public function test_une_sauvegarde_fournie_et_valide_suffit(): void
    {
        $this->backups->shouldReceive('verify')->with(self::BACKUP)->andReturn(['created_at' => now()->subMinute()->toIso8601String()]);
        $this->backups->shouldNotReceive('create');

        $this->artisan('club:update', ['--sauvegarde' => self::BACKUP])->assertSuccessful();
    }

    public function test_un_serveur_insuffisant_arrete_tout_avant_la_sauvegarde(): void
    {
        $this->mock(ServerRequirements::class, function (MockInterface $mock) {
            $mock->shouldReceive('warnings')->andReturn([]);
            $mock->shouldReceive('blocking')->andReturn(['PHP trop ancien']);
        });
        $this->backups->shouldNotReceive('create');

        $this->artisan('club:update')->expectsOutputToContain('PHP trop ancien')->assertFailed();
    }

    public function test_un_front_perime_ou_absent_fait_echouer_avec_la_marche_de_restauration(): void
    {
        $this->backups->shouldReceive('create')->twice()->andReturn(self::BACKUP);
        $this->backups->shouldReceive('rotate')->twice();
        $this->caches->shouldNotReceive('build');

        File::put($this->dir.'/public/build/'.FrontBuild::STAMP, '{"files":{"resources/css/disparu.css":"x"}}');
        $this->artisan('club:update')
            ->expectsOutputToContain('Le front compilé ne correspond pas au code')
            ->expectsOutputToContain("php artisan club:restore '".self::BACKUP."'")
            ->assertFailed();

        File::delete($this->dir.'/public/build/manifest.json');
        $this->artisan('club:update')->expectsOutputToContain('public/build est absent')->assertFailed();
    }

    public function test_une_page_de_connexion_en_erreur_fait_echouer(): void
    {
        $this->backupSucceeds();
        $this->app['router']->get('/login', fn () => abort(500));
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->artisan('club:update')->expectsOutputToContain('répond 500')->assertFailed();
    }

    public function test_une_erreur_vue_seulement_par_le_web_fait_echouer(): void
    {
        $this->backupSucceeds();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 500)]);

        $this->artisan('club:update')->expectsOutputToContain('répond 500')->assertFailed();
    }

    public function test_un_site_injoignable_depuis_le_serveur_n_est_qu_un_avertissement(): void
    {
        $this->backupSucceeds();
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('pas de réseau'));

        $this->artisan('club:update')->expectsOutputToContain('ouvre cette page toi-même')->assertSuccessful();
    }

    public function test_la_maintenance_est_traversee_sans_etre_levee(): void
    {
        $this->backupSucceeds();
        $down = '{"retry":null,"status":503}';
        File::put($this->dir.'/storage/framework/down', $down);

        $this->artisan('club:update')->assertSuccessful();

        $this->assertSame($down, File::get($this->dir.'/storage/framework/down'));
        $this->get('/login')->assertStatus(503);
        Http::assertSent(fn ($request) => str_contains($request->header('Cookie')[0] ?? '', 'laravel_maintenance='));
    }

    public function test_lancee_par_le_script_elle_lui_laisse_annoncer_le_retour(): void
    {
        $this->backupSucceeds();
        File::put($this->dir.'/storage/mise-a-jour/en-cours', '');
        File::delete($this->dir.'/public/build/manifest.json');

        $this->artisan('club:update')
            ->expectsOutputToContain(self::BACKUP)
            ->doesntExpectOutputToContain('club:restore')
            ->assertFailed();
    }
}
