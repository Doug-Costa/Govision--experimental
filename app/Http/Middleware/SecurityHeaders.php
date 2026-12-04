<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

// Mesmo perfil do Admin Laravel + noindex: a demo é escondida e não indexável.
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $h = $response->headers;
        if (! $h->has('Cache-Control') || ! str_contains((string) $h->get('Cache-Control'), 'immutable')) {
            $h->set('Cache-Control', 'private, no-store');
        }
        $h->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'no-referrer');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // Casca do DentalGO: fonte Inter do Google (como o portal) e, só em
        // desenvolvimento, imagens do portal de outra origem.
        $portal = (string) config('govision_portal.origin');
        $img = "'self' data: blob:".($portal !== '' ? ' '.$portal : '');
        // Visualizador (experimento, fase 3): decodificadores em WebAssembly e workers do Cornerstone3D;
        // as anotações SVG usam atributo style. Só nessa página.
        $viewer = $request->routeIs('gv.cases.viewer', 'gv.cases.volumes', 'gv.cases.studio');
        $script = $viewer ? "'self' 'wasm-unsafe-eval'" : "'self'";
        $extra = $viewer ? " worker-src 'self' blob:; style-src-attr 'unsafe-inline'; style-src-elem 'self' 'unsafe-inline' https://fonts.googleapis.com;" : '';
        $h->set('Content-Security-Policy', "default-src 'self'; script-src {$script}; style-src 'self' https://fonts.googleapis.com; img-src {$img}; font-src 'self' https://fonts.gstatic.com; connect-src 'self';{$extra} frame-ancestors 'none'; object-src 'none'; base-uri 'none'; form-action 'self'");

        return $response;
    }
}
