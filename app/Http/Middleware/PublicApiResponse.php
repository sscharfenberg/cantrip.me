<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What every answer of the public API (`/api/v1/…`) carries, whatever its status: never indexed,
 * never stored by a shared cache, and revalidated by its ETag.
 *
 * - **No CORS:** the API is for servers. A token in a page's script would be every visitor's, so
 *   no `Access-Control-Allow-Origin` is sent and a browser on another site cannot read an answer
 *   (`config/cors.php` covers no path).
 * - **ETag:** a hash of the body. A request naming it in `If-None-Match` gets a 304 without a
 *   body. A hash of what is sent, not a timestamp, catches every change, a removed card included.
 *   Weak comparison, since nginx weakens the tag when it compresses the body.
 * - **Cache-Control:** `private, no-cache` and `Vary: Authorization` — an answer depends on the
 *   token (the account's statistics), so only the caller may keep it, and must ask again before
 *   using it, so a deck made private answers 404 at once. Errors are `no-store`.
 */
class PublicApiResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->setVary('Authorization', false);

        if ($response->getStatusCode() !== Response::HTTP_OK) {
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
