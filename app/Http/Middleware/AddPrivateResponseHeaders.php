<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AddPrivateResponseHeaders
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($request->routeIs('ppdb.documents.preview')) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");
        } elseif (app()->environment('local')) {
            // Local-only: allow mobile simulator extensions/devtools iframe while keeping private/no-store.
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self' http://127.0.0.1:* http://localhost:* chrome-extension:*");
        } else {
            $response->headers->set('X-Frame-Options', 'DENY');
        }
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
