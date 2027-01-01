<?php

namespace Tests\Unit;

use App\Support\Install\EnvFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class EnvFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/coc-env-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (array_diff((array) scandir($this->dir), ['.', '..']) as $file) {
            unlink($this->dir.'/'.$file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function open(string $content): EnvFile
    {
        file_put_contents($this->dir.'/.env', $content);

        return EnvFile::open($this->dir.'/.env', $this->dir.'/absent');
    }

    /** @return array<string, array{string}> */
    public static function motsDePasse(): array
    {
        return [
            'simple' => ['abc123'],
            'vide' => [''],
            'espace et dièse' => ['a b #c'],
            'dollar' => ['pa$$wd${APP_NAME}$1'],
            'guillemets' => ['a"b\'c'],
            'antislash' => ['a\\b\\n\\\\1'],
            'accent' => ['été=!&*()'],
        ];
    }

    #[DataProvider('motsDePasse')]
    public function test_la_valeur_ecrite_est_relue_a_l_identique(string $value): void
    {
        $env = $this->open("APP_NAME=Club\nDB_PASSWORD=ancien\n");
        $env->set('DB_PASSWORD', $value);
        $env->save();

        $this->assertSame($value, EnvFile::open($this->dir.'/.env', '')->get('DB_PASSWORD'));
    }

    public function test_le_reste_du_fichier_ressort_intact(): void
    {
        $env = $this->open("# Commentaire\nAPP_NAME=\"Mon club\"\n\n#DB_HOST=exemple\nDB_HOST=ancien\nFIN=1\n");
        $env->set('DB_HOST', 'neuf');
        $env->set('AJOUT', 'x');
        $env->save();

        $this->assertSame(
            "# Commentaire\nAPP_NAME=\"Mon club\"\n\n#DB_HOST=exemple\nDB_HOST=neuf\nFIN=1\nAJOUT=x\n",
            file_get_contents($this->dir.'/.env'),
        );
    }

    public function test_un_fichier_neuf_n_est_lisible_que_de_son_proprietaire(): void
    {
        file_put_contents($this->dir.'/modele', "A=\n");
        EnvFile::open($this->dir.'/.env', $this->dir.'/modele')->save();

        $this->assertSame(0600, fileperms($this->dir.'/.env') & 0777);
    }

    public function test_les_droits_d_un_fichier_existant_sont_conserves(): void
    {
        $env = $this->open("A=1\n");
        chmod($this->dir.'/.env', 0640);
        $env->set('A', '2');
        $env->save();

        $this->assertSame(0640, fileperms($this->dir.'/.env') & 0777);
    }

    public function test_sans_fichier_ni_modele_l_ouverture_echoue(): void
    {
        $this->expectException(RuntimeException::class);
        EnvFile::open($this->dir.'/.env', $this->dir.'/absent');
    }
}
