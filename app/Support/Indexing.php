<?php

namespace App\Support;

/**
 * Indexation par les moteurs de recherche.
 *
 * Une instance est l'outil privé d'un club : sans connexion, on n'y voit que l'écran de
 * login, le lien magique et les mentions légales — rien qu'un moteur ait à référencer, et
 * tout ce qui révèle l'adresse de l'instance. Elle est donc fermée par défaut ; un club qui
 * tient à ce qu'on trouve sa page de connexion l'ouvre par CLUB_INDEXABLE. La démo, elle,
 * reste fermée quoi que dise le .env.
 */
final class Indexing
{
    public static function allowed(): bool
    {
        return (bool) config('club.indexable', false) && ! DemoMode::enabled();
    }
}
