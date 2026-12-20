<?php

use App\Http\Controllers\Api\PublicContainerController;
use App\Http\Controllers\Api\PublicDeckController;
use App\Http\Controllers\Api\PublicStatsController;
use App\Http\Controllers\Auth\EntropyController;
use App\Http\Controllers\CspReportController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\PublicApiResponse;
use App\Http\Middleware\ThrottlePublicApi;
use Illuminate\Support\Facades\Route;

/*
 * Stateless routes only: nothing here sees the session, so nothing here may
 * depend on who is signed in or on their locale. The card searches that do
 * live in routes/web.php under /api.
 */

Route::post('/auth/entropy',
    [EntropyController::class, 'calculate']
)->middleware('throttle:60,1');

Route::post('/csp-report', CspReportController::class)
    ->middleware('throttle:30,1')
    ->name('csp-report');

/*
 * The public API, documented in docs/api.md and on /help/api. Versioned, so
 * a later shape can live beside this one. Every request names an API token
 * (AuthenticateApiToken) and counts against its account's limits
 * (ThrottlePublicApi); PublicApiResponse wraps both, so their 401, 403 and
 * 429 carry its headers too.
 */
Route::prefix('v1')
    ->middleware([PublicApiResponse::class, AuthenticateApiToken::class, ThrottlePublicApi::class])
    ->group(function () {
        Route::get('/decks/{id}', PublicDeckController::class)
            ->name('api.v1.decks.show');
        Route::get('/containers/{id}', PublicContainerController::class)
            ->name('api.v1.containers.show');
        Route::get('/stats/account', [PublicStatsController::class, 'account'])
            ->name('api.v1.stats.account');
        Route::get('/stats/site', [PublicStatsController::class, 'site'])
            ->name('api.v1.stats.site');
    });
