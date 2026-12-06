<?php

use App\Http\Controllers\Auth\EntropyController;
use App\Http\Controllers\CspReportController;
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
