<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What every answer of the public API (`/api/v1/…`) carries, whatever its
 * status: readable from a page on any site, never indexed, and revalidated
 * by its ETag.
 *
 * - **CORS:** `Access-Control-Allow-Origin: *` and no credentials, so a page
 *   elsewhere can read a public deck with `fetch()`; the headers a caller
 *   needs to poll politely (ETag, the rate limit's) are exposed.
 * - **ETag:** a hash of the body. A request naming it in `If-None-Match`
 *   gets a 304 without a body. A hash of what is sent, not a timestamp,
 *   catches every change, a removed card included. Weak comparison, since
 *   nginx weakens the tag when it compresses the body.
 * - **Cache-Control:** `no-cache` — a cache may keep the answer but must ask
 *   again before using it, so a deck made private answers 404 at once.
 */
class PublicApiResponse
{
    /** Response headers a script on another site may read. */
    private const EXPOSED_HEADERS = 'ETag, Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Expose-Headers', self::EXPOSED_HEADERS);
        $response->headers->set('X-Robots-Tag', 'noindex');

        if ($response->getStatusCode() !== Response::HTTP_OK) {
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response->headers->set('Cache-Control', 'public, no-cache');
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
