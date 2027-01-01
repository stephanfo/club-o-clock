<?php

namespace App\Support\Update;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use RuntimeException;

// Caches de production, à part pour que les tests puissent s'y substituer : joués pour de vrai, ils
// écriraient dans le bootstrap/cache du dépôt.
class Caches
{
    public function __construct(private Application $app) {}

    public function clear(): void
    {
        $this->run('optimize:clear');
    }

    public function build(): void
    {
        try {
            foreach (['config:cache', 'route:cache', 'view:cache'] as $command) {
                $this->run($command);
            }
        } finally {
            // config:cache et route:cache démarrent une SECONDE application, qui prend la place de
            // celle-ci dans les façades. Ce qui suit doit continuer avec la première.
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
        }
    }

    private function run(string $command): void
    {
        if (Artisan::call($command) !== 0) {
            throw new RuntimeException("php artisan {$command} a échoué : ".trim(Artisan::output()));
        }
    }
}
