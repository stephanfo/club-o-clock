<?php

namespace App\Http\Middleware;

use App\Support\Indexing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pose `X-Robots-Tag: noindex, nofollow` sur toute réponse servie par Laravel.
 *
 * La balise <meta> ne couvre que le HTML : le flux .ics, les redirections et les liens à
 * jeton n'en portent pas. L'en-tête, si. Les fichiers statiques (robots.txt, build/) ne
 * passent pas par PHP et restent hors de portée — d'où la consigne de laisser robots.txt
 * ouvert : un `Disallow: /` empêcherait le moteur de lire ce noindex (cf. INSTALL).
 */
final class NoIndex
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! Indexing::allowed()) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
