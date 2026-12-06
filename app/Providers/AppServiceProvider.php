<?php

namespace App\Providers;

use Illuminate\Mail\Markdown;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * Mail lines carry user text (the username reminder names the account),
     * and the mail layout runs Markdown over them: secured encoding escapes
     * the values a template echoes, so a username like `[Verify](https://…)`
     * reads as text instead of becoming a link in a mail from our domain.
     */
    public function boot(): void
    {
        Markdown::withSecuredEncoding();
    }
}
