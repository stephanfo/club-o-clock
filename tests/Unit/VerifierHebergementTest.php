<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Le script que les clubs déposent sur leur hébergement, et sa concordance avec les prérequis réels.
 */
class VerifierHebergementTest extends TestCase
{
    private const RACINE = __DIR__.'/../..';

    public static function setUpBeforeClass(): void
    {
        defined('CLUBOCLOCK_CONTROLES_SEULS') || define('CLUBOCLOCK_CONTROLES_SEULS', true);
        require_once self::RACINE.'/site/verifier-hebergement.php';
    }

    private function etatConforme(): array
    {
        return [
            'php' => '8.3.0',
            'extensions' => [...array_keys(cluboclock_extensions_requises()), 'exif'],
            'webp' => true,
            'ecriture' => true,
        ];
    }

    /** @return list<array{nom: string, etat: string, message: string}> */
    private function echecs(array $etat): array
    {
        return array_values(array_filter(cluboclock_controles($etat), fn ($c) => $c['etat'] === 'echec'));
    }

    public function test_un_hebergement_conforme_passe(): void
    {
        $this->assertSame([], $this->echecs($this->etatConforme()));
        $this->assertSame(0, cluboclock_nombre_echecs(cluboclock_controles($this->etatConforme())));
    }

    public function test_chaque_manque_est_signale_et_dit_quoi_faire(): void
    {
        $conforme = $this->etatConforme();
        $cas = [
            'PHP' => ['php' => '8.2.29'] + $conforme,
            'WebP' => ['webp' => false] + $conforme,
            'Écriture' => ['ecriture' => false] + $conforme,
        ];
        foreach (array_keys(cluboclock_extensions_requises()) as $nom) {
            $cas['Extension '.$nom] = ['extensions' => array_values(array_diff($conforme['extensions'], [$nom]))] + $conforme;
        }

        foreach ($cas as $attendu => $etat) {
            $echecs = $this->echecs($etat);
            $this->assertCount(1, $echecs, $attendu);
            $this->assertStringContainsString($attendu, $echecs[0]['nom']);
            $this->assertNotSame('', $echecs[0]['message'], $attendu);
        }
    }

    public function test_exif_absente_est_un_conseil_et_pas_un_blocage(): void
    {
        $etat = ['extensions' => array_keys(cluboclock_extensions_requises())] + $this->etatConforme();

        $this->assertSame([], $this->echecs($etat));
        $this->assertContains('conseil', array_column(cluboclock_controles($etat), 'etat'));
    }

    public function test_les_extensions_couvrent_celles_exigees_par_les_dependances(): void
    {
        $lock = json_decode((string) file_get_contents(self::RACINE.'/composer.lock'), true);
        $exigees = [];
        foreach ($lock['packages'] as $paquet) {
            foreach (array_keys($paquet['require'] ?? []) as $nom) {
                if (str_starts_with($nom, 'ext-')) {
                    $exigees[] = substr($nom, 4);
                }
            }
        }
        // Compilées dans PHP 8, impossibles à désactiver.
        $exigees = array_diff(array_unique($exigees), ['date', 'hash', 'json', 'pcre']);

        $this->assertNotEmpty($exigees);
        $this->assertSame([], array_values(array_diff($exigees, array_keys(cluboclock_extensions_requises()))));
    }

    public function test_les_prerequis_concordent_avec_install_md(): void
    {
        $doc = (string) file_get_contents(self::RACINE.'/doc/INSTALL.md');
        $this->assertSame(1, preg_match('/^\| \*\*PHP\*\* \| ≥ ([\d.]+) \| (.+) \|$/mu', $doc, $ligne));

        $this->assertSame(CLUBOCLOCK_PHP_MIN, $ligne[1].'.0');
        preg_match_all('/`([a-z_]+)`/', $ligne[2], $noms);
        $this->assertEqualsCanonicalizing(
            [...array_keys(cluboclock_extensions_requises()), 'exif'],
            $noms[1],
        );

        $page = (string) file_get_contents(self::RACINE.'/site/hebergement.html');
        $this->assertSame(1, preg_match('/MariaDB ≥ ([\d.]+) · MySQL ≥ ([\d.]+)/u', $doc, $base));
        foreach ([$page, implode(' ', cluboclock_non_verifies())] as $texte) {
            $this->assertStringContainsString('MariaDB '.$base[1], $texte);
            $this->assertStringContainsString('MySQL '.$base[2], $texte);
        }
        $this->assertStringContainsString('PHP '.$ligne[1], $page);
    }
}
