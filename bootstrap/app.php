<?php

use App\Http\Middleware\ConfigureLocale;
use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PublicApiResponse;
use App\Http\Middleware\RecordDeckHistory;
use App\Http\Middleware\UseLocalDevServer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('web')
                ->group(base_path('routes/web.auth.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so error pages (a 404 never reaches the web group) carry it too.
        // UseLocalDevServer first: the policy is left out while Vite runs hot.
        $middleware->append([UseLocalDevServer::class, ContentSecurityPolicy::class]);
        $middleware->encryptCookies(except: [UseLocalDevServer::NAME]);
        $middleware->web(append: [
            ConfigureLocale::class, // determine the correct locale
            HandleInertiaRequests::class, // handle inertia requests
            RecordDeckHistory::class, // the history of the decks a request changes
        ]);
        // Laravel sorts a route's middleware by priority, the throttle near
        // the front: the public API's headers wrap it, so a 429 carries them.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: PublicApiResponse::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The public API answers JSON, whatever the caller accepts — an
        // unknown path or method under it included, which no route's
        // middleware sees.
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/v1', 'api/v1/*') || $request->expectsJson());
        // Its 404, 405 and 429 are answers, not faults: their reason alone,
        // the same on every server, never a debug trace — and a reason
        // always, where Laravel's would be empty ("abort(404)").
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request): ?JsonResponse => $request->is('api/v1', 'api/v1/*')
            ? new JsonResponse(
                ['message' => $e->getMessage() !== '' ? $e->getMessage() : (Response::$statusTexts[$e->getStatusCode()] ?? 'Error')],
                $e->getStatusCode(),
                $e->getHeaders(),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            )
            : null);
    })->create();
