<?php

namespace App\Support\Install;

use Illuminate\Support\Facades\Artisan;

// Ce que public/ contient sans venir du dépôt, commun à club:install et club:update.
class PublicAssets
{
    public const MANUAL_LINK = 'ln -s ../storage/app/public public/storage';

    /** Lien RELATIF : les mutualisés refusent souvent de suivre un lien absolu (INSTALL §5.3). */
    public function linkStorage(): bool
    {
        $link = public_path('storage');

        if (file_exists($link)) {
            return true;
        }

        // Un lien cassé existe sans que file_exists() le voie.
        if (is_link($link)) {
            @unlink($link);
        }

        return function_exists('symlink') && @symlink('../storage/app/public', $link);
    }

    /** Servis en statique : sur OVH, la route PHP de Livewire casse en HTTP/2 (INSTALL §5.3). */
    public function publishLivewire(): void
    {
        Artisan::call('vendor:publish', ['--tag' => 'livewire:assets', '--force' => true]);
    }
}
