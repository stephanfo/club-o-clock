<?php

namespace App\Support\Update;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

// La page de connexion répond-elle ? Demandée deux fois, parce que chaque voie a un angle mort :
//   • dans ce processus : voit une erreur de l'application, mais ni le serveur web ni son PHP ;
//   • par le web : voit tout, mais le SSH de certains mutualisés n'a pas d'accès réseau sortant.
//
// Le site est en maintenance à ce moment-là. Le laissez-passer prévu par Laravel permet de voir la
// vraie page sans rouvrir le site aux adhérents.
class LoginPage
{
    /** @return int code HTTP */
    public function fromInside(): int
    {
        return $this->withPass(function (?string $cookie) {
            $request = Request::create(url('/login'), 'GET', [], $cookie === null ? [] : ['laravel_maintenance' => $cookie]);

            return app(Kernel::class)->handle($request)->getStatusCode();
        });
    }

    /** @return int|null code HTTP, ou null si le site est injoignable depuis le serveur */
    public function fromWeb(): ?int
    {
        return $this->withPass(function (?string $cookie) {
            try {
                // OVH refuse (403) les clients qui ne s'annoncent pas comme un navigateur (INSTALL §10).
                $http = Http::timeout(20)->connectTimeout(5)->withUserAgent('Mozilla/5.0 (compatible; ClubOClock)');

                if ($cookie !== null) {
                    $http->withHeaders(['Cookie' => 'laravel_maintenance='.rawurlencode($cookie)]);
                }

                return $http->get(url('/login'))->status();
            } catch (Throwable) {
                return null;
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(?string): T  $work
     * @return T
     */
    private function withPass(callable $work): mixed
    {
        $file = storage_path('framework/down');
        $before = is_file($file) ? (string) file_get_contents($file) : null;
        $down = $before === null ? null : json_decode($before, true);

        if (! is_array($down)) {
            return $work(null);
        }

        $secret = bin2hex(random_bytes(20));

        try {
            file_put_contents($file, json_encode([...$down, 'secret' => $secret], JSON_PRETTY_PRINT));

            return $work((string) MaintenanceModeBypassCookie::create($secret)->getValue());
        } finally {
            file_put_contents($file, $before);
        }
    }
}
