<?php

namespace Tests\Feature;

use App\Support\Indexing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Une instance est privée : fermée aux moteurs par défaut, ouverte seulement sur demande
// explicite du club, et jamais en démo.
class IndexingTest extends TestCase
{
    use RefreshDatabase;

    public function test_par_defaut_la_connexion_porte_la_balise_et_l_en_tete(): void
    {
        config(['club.indexable' => false, 'club.demo.enabled' => false]);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_l_en_tete_couvre_aussi_ce_qui_n_est_pas_du_html(): void
    {
        config(['club.indexable' => false]);

        $this->get(route('manifest'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_un_club_qui_l_ouvre_n_a_ni_balise_ni_en_tete(): void
    {
        config(['club.indexable' => true, 'club.demo.enabled' => false]);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('csrf-token', false) // contrôle positif : le head est bien rendu
            ->assertDontSee('name="robots"', false)
            ->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_la_demo_reste_fermee_meme_si_le_env_l_ouvre(): void
    {
        config(['club.indexable' => true, 'club.demo.enabled' => true]);

        $this->assertFalse(Indexing::allowed());
        $this->get(route('login'))->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
