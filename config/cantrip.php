<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Content-Security-Policy
    |--------------------------------------------------------------------------
    |
    | App\Http\Middleware\ContentSecurityPolicy sends the policy on every
    | response, enforced. With `enforce` off it is report-only: violations are
    | reported (`ct logs --csp`) and show in the browser console, nothing is
    | blocked.
    |
    */
    'csp' => [
        'enforce' => (bool) env('CSP_ENFORCE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Local dev server
    |--------------------------------------------------------------------------
    |
    | Staging only: the URL of the Vite dev server on the developer's machine
    | (`http://localhost:5173`). A browser that opts in with `?dev-server=on`
    | loads the frontend from there; see App\Http\Middleware\UseLocalDevServer
    | and docs/development.md. Unset everywhere else; production ignores it.
    |
    */
    'dev_server' => [
        'url' => env('DEV_SERVER_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Import file settings (collection and deck imports)
    |--------------------------------------------------------------------------
    */
    'csv_upload' => [
        'max_bytes' => 2 * 1024 * 1024, // 2 MB
        'allowed_types' => ['.csv', '.txt'],
    ],

    /*
    |--------------------------------------------------------------------------
    | scryfall settings
    |--------------------------------------------------------------------------
    |
    | basic settings for scryfall imports.
    |
    */
    'scryfall' => [
        'header' => [
            // Scryfall enforces a User-Agent naming the app as `Name/version`
            // (blog post of 2026-10-14); the comment adds where to reach us.
            'User-Agent' => 'cantrip.me/'.ltrim(config('app.version'), 'v')
                .' (+'.config('app.url').'; '.config('app.contact').')',
            'Accept' => 'application/json',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | deck sites
    |--------------------------------------------------------------------------
    |
    | The deck import's requests to the deck-building sites
    | (App\Services\DeckSites\DeckSiteReader): an honest User-Agent naming
    | cantrip.me and where to reach us, as for Scryfall.
    |
    */
    'deck_sites' => [
        'user_agent' => 'cantrip.me/'.ltrim(config('app.version'), 'v')
            .' deck import (+'.config('app.url').'; '.config('app.contact').')',
    ],

    /*
    |--------------------------------------------------------------------------
    | Commander Spellbook
    |--------------------------------------------------------------------------
    |
    | The deck page's combo lookup (App\Services\CommanderSpellbook):
    | Commander Spellbook's API, asked with a User-Agent naming cantrip.me, as
    | its documentation asks, and the site the combos link to.
    |
    */
    'commander_spellbook' => [
        'api_url' => 'https://backend.commanderspellbook.com',
        'site_url' => 'https://commanderspellbook.com',
        'user_agent' => 'cantrip.me/'.ltrim(config('app.version'), 'v')
            .' combo lookup (+'.config('app.url').'; '.config('app.contact').')',
    ],

    /*
    |--------------------------------------------------------------------------
    | Deck alerts
    |--------------------------------------------------------------------------
    |
    | Whether the nightly Scryfall update mails deck owners who turned the
    | alert mails on (DeckAlertService). Production only by default, so
    | staging's nightly update sends none; DECK_ALERT_MAILS=true turns them
    | on to test them there. The alerts are stored and shown everywhere.
    |
    */
    'deck_alerts' => [
        'mail' => (bool) env('DECK_ALERT_MAILS', env('APP_ENV') === 'production'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database backup settings
    |--------------------------------------------------------------------------
    |
    | Drives the `db:backup` artisan command (scheduled daily). One
    | compressed pg_dump file per day lands in `path`; anything older than
    | `retention_days` is pruned. `db:restore` reads them back.
    |
    */
    'db_backup' => [
        'retention_days' => env('DB_BACKUP_RETENTION_DAYS', 7),
        'path' => storage_path('app/db-backups'),
    ],

];
