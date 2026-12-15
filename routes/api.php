<?php

use App\Http\Controllers\Api\PublicDeckController;
use App\Http\Controllers\Auth\EntropyController;
use App\Http\Controllers\CspReportController;
use App\Http\Middleware\PublicApiResponse;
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
 * a later shape can live beside this one. PublicApiResponse wraps the
 * throttle (its place in the priority list, bootstrap/app.php), so a 429
 * carries its headers too.
 */
Route::prefix('v1')
    ->middleware([PublicApiResponse::class, 'throttle:public-api'])
    ->group(function () {
        Route::get('/decks/{id}', PublicDeckController::class)
            ->name('api.v1.decks.show');
    });
