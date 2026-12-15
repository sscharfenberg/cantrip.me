<?php

namespace App\Http\Controllers;

use App\Providers\AppServiceProvider;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public help pages under /help, readable without an account.
 */
class HelpController extends Controller
{
    /**
     * The public deck API: how to read a public deck as JSON (docs/api.md
     * holds the same for the repository — change both together).
     */
    public function api(): Response
    {
        return Inertia::render('Guest/Help/ApiHelp', [
            'baseUrl' => url('/api/v1'),
            'perMinute' => AppServiceProvider::PUBLIC_API_PER_MINUTE,
        ]);
    }
}
