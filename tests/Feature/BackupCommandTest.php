<?php

namespace Tests\Feature;

use App\Support\Backup\BackupStore;
use App\Support\Backup\DatabaseDump;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

// Joué sur deux bases jetables, créées et supprimées ici : jamais sur celle de la suite, et encore
// moins sur celle du poste. Groupe destructif, parce que restaurer supprime et recrée des tables.
#[Group('destructif')]
class BackupCommandTest extends TestCase
{
    private string $dir;

    private string $main;

    private string $source;

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = bin2hex(random_bytes(4));
        $this->dir = sys_get_temp_dir().'/coc-backup-'.$suffix;
        $this->main = (string) config('database.default');
        $this->source = 'coc_backup_src_'.$suffix;
        $this->target = 'coc_backup_dst_'.$suffix;

        foreach ([$this->source, $this->target] as $name) {
            DB::connection($this->main)->statement("create database `{$name}` character set utf8mb4 collate utf8mb4_unicode_ci");
            config(["database.connections.{$name}" => [...(array) config("database.connections.{$this->main}"), 'database' => $name]]);
        }

        File::ensureDirectoryExists($this->dir.'/app/private/gpx');
        File::ensureDirectoryExists($this->dir.'/app/private/livewire-tmp');
        File::ensureDirectoryExists($this->dir.'/app/public');
        File::ensureDirectoryExists($this->dir.'/logs');
        File::put($this->dir.'/app/private/gpx/sortie.gpx', '<gpx>été</gpx>');
        File::put($this->dir.'/app/private/livewire-tmp/en-cours', 'x');
        $this->app->useStoragePath($this->dir);

        config(['database.default' => $this->source]);
    }

    protected function tearDown(): void
    {
        config(['database.default' => $this->main]);

        foreach ([$this->source, $this->target] as $name) {
            DB::purge($name);
            DB::connection($this->main)->statement("drop database if exists `{$name}`");
        }

        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function backup(): string
    {
        return $this->app->make(BackupStore::class)->create();
    }

    /** @return array<string, mixed> structure et contenu, tels que le serveur les décrit */
    private function snapshot(string $connection): array
    {
        $db = DB::connection($connection);
        $tables = $db->table('information_schema.tables')->where('table_schema', $db->getDatabaseName())->orderBy('table_name')->selectRaw('table_name as name')->pluck('name');

        return $tables->mapWithKeys(fn (string $table) => [$table => [
            // MySQL répète le jeu de caractères des colonnes d'une table rechargée. La collation, elle,
            // est toujours écrite et le détermine : seule la redondance est ignorée.
            'create' => str_replace(' CHARACTER SET utf8mb4 COLLATE', ' COLLATE', ((array) $db->selectOne("show create table `{$table}`"))['Create Table']),
            'rows' => collect($db->select("select * from `{$table}`"))->map(fn ($row) => json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE))->sort()->values()->all(),
        ]])->all();
    }

    public function test_une_sauvegarde_se_recharge_a_l_identique_dans_une_autre_base(): void
    {
        // Le vrai schéma de l'application, avec ses catalogues de départ.
        $this->artisan('migrate', ['--force' => true, '--schema-path' => database_path('schema/aucun')])->assertSuccessful();
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        // Et ce qui casse un export naïf.
        DB::statement('create table essai_valeurs (
            id bigint unsigned auto_increment primary key,
            texte text null comment \'une ; fin;\',
            brut varbinary(16) null,
            decimale decimal(12,4) null,
            instant timestamp null,
            donnees json null,
            double_texte varchar(600) generated always as (concat(texte, texte)) virtual
        )');
        DB::table('essai_valeurs')->insert([
            ['texte' => "ligne 1;\nligne 2\r\n-- pas un commentaire", 'brut' => null, 'decimale' => '12.3400', 'instant' => '2026-03-29 01:30:00', 'donnees' => '{"a": "é\\"\\\\ü"}'],
            ['texte' => "l'apostrophe \\ 🏊 \0 \x1a \"", 'brut' => "\x00\xff\n;'", 'decimale' => null, 'instant' => null, 'donnees' => null],
            ['texte' => '', 'brut' => '', 'decimale' => '-0.0001', 'instant' => '2026-10-25 00:30:00', 'donnees' => '[]'],
        ]);
        $before = $this->snapshot($this->source);
        $this->assertGreaterThan(30, count($before));
        $this->assertNotEmpty($before['club_settings']['rows']);

        $path = $this->backup();

        config(['database.default' => $this->target]);
        DB::statement('create table reste_d_une_migration (id int primary key)');
        File::delete($this->dir.'/app/private/gpx/sortie.gpx');
        File::put($this->dir.'/app/public/ajoute-apres.png', 'x');

        $this->artisan('club:restore', ['sauvegarde' => $path])
            ->expectsOutputToContain('reste_d_une_migration')
            ->expectsConfirmation('Continuer ?', 'yes')
            ->assertSuccessful();

        $this->assertSame($before, $this->snapshot($this->target));
        $this->assertSame('<gpx>été</gpx>', File::get($this->dir.'/app/private/gpx/sortie.gpx'));
        $this->assertFileDoesNotExist($this->dir.'/app/public/ajoute-apres.png');
        $this->assertDirectoryExists($this->dir.'/app/public');
        $this->assertDirectoryDoesNotExist($this->dir.'/app/private/livewire-tmp');
        $this->assertDirectoryDoesNotExist($this->dir.'/backups/restauration');

        // La base restaurée est utilisable : rien à migrer.
        $this->artisan('migrate:status', ['--pending' => true])->assertSuccessful();
    }

    public function test_refuser_la_confirmation_ne_modifie_rien(): void
    {
        DB::statement('create table t (id int primary key)');
        $path = $this->backup();
        DB::table('t')->insert(['id' => 1]);

        $this->artisan('club:restore', ['sauvegarde' => $path])->expectsConfirmation('Continuer ?', 'no')->assertFailed();

        $this->assertSame(1, DB::table('t')->count());
    }

    public function test_une_sauvegarde_abimee_est_refusee_avant_de_toucher_a_la_base(): void
    {
        DB::statement('create table t (id int primary key)');
        $path = $this->backup();
        DB::table('t')->insert(['id' => 1]);

        // Un octet changé dans les données de base.sql, premier fichier de l'archive.
        $bytes = File::get($path);
        $bytes[60] = chr(ord($bytes[60]) ^ 0xFF);
        File::put($path, $bytes);

        $this->artisan('club:restore', ['sauvegarde' => $path, '--force' => true])
            ->expectsOutputToContain('abîmée')->assertFailed();

        $this->assertSame(1, DB::table('t')->count());
    }

    public function test_la_sauvegarde_n_est_lisible_que_par_son_proprietaire(): void
    {
        $path = $this->backup();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($path))), -4));
        $this->assertFileExists(dirname($path).'/.htaccess');
        $this->assertStringStartsNotWith(public_path(), $path);
    }

    public function test_la_rotation_garde_les_plus_recentes_et_ne_compte_pas_les_fichiers_abimes(): void
    {
        $good = $this->backup();
        $names = ['2026-01-01-100000', '2026-01-02-100000', '2026-01-03-100000'];
        foreach ($names as $name) {
            File::copy($good, $this->dir."/backups/sauvegarde-{$name}.zip");
        }
        File::delete($good);
        // Plus récents que tout le reste, mais inutilisables.
        File::put($this->dir.'/backups/sauvegarde-2099-01-01-100000.zip', 'tronqué');
        File::put($this->dir.'/backups/sauvegarde-2099-01-02-100000.zip', '');

        $store = $this->app->make(BackupStore::class);
        $result = $store->rotate(1);

        $this->assertCount(2, $result['unreadable']);
        $this->assertSame(
            ['sauvegarde-2099-01-02-100000.zip', 'sauvegarde-2099-01-01-100000.zip', 'sauvegarde-2026-01-03-100000.zip'],
            array_map(basename(...), $store->files()),
        );

        // Même appelée à zéro, elle garde la dernière valide.
        $store->rotate(0);
        $this->assertFileExists($this->dir.'/backups/sauvegarde-2026-01-03-100000.zip');
    }

    public function test_une_sauvegarde_echouee_ne_laisse_rien_et_n_en_supprime_aucune(): void
    {
        $good = $this->dir.'/backups/sauvegarde-2026-01-01-100000.zip';
        File::move($this->backup(), $good);
        $this->app->instance(DatabaseDump::class, Mockery::mock(DatabaseDump::class, function ($mock) {
            $mock->shouldReceive('write')->andReturnUsing(function (string $path) {
                File::put($path, 'moitié');
                throw new RuntimeException('disque plein');
            });
        }));

        $this->artisan('club:backup', ['--garder' => 1])->expectsOutputToContain('disque plein')->assertFailed();

        $this->assertSame([$good], File::glob($this->dir.'/backups/sauvegarde-*'));
    }

    public function test_une_seule_sauvegarde_a_la_fois(): void
    {
        $this->backup();
        $lock = fopen($this->dir.'/backups/.verrou', 'c');
        flock($lock, LOCK_EX);

        $this->artisan('club:backup')->expectsOutputToContain('déjà en cours')->assertFailed();
    }

    public function test_le_mode_brut_ne_rend_que_le_chemin(): void
    {
        $this->artisan('club:backup', ['--garder' => '0'])->assertFailed();

        $this->withoutMockingConsoleOutput()->artisan('club:backup', ['--brut' => true]);
        $path = trim($this->app->make(Kernel::class)->output());

        $this->assertFileExists($path);
        $this->assertStringStartsWith($this->dir.'/backups/sauvegarde-', $path);
    }
}
