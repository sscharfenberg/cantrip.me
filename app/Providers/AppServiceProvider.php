<?php

namespace App\Providers;

use App\Enums\ContainerVisibility;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Services\DeckHistory\NewDecks;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** Requests a minute one address may make to the public API (`/api/v1/…`). */
    public const PUBLIC_API_PER_MINUTE = 60;

    /** Combo lookups a minute one user — a guest by address — may make (`/api/decks/{deck}/combos`). */
    public const DECK_COMBOS_PER_MINUTE = 10;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(NewDecks::class);
    }

    /**
     * Bootstrap any application services.
     *
     * Mail lines carry user text (the username reminder names the account),
     * and the mail layout runs Markdown over them: secured encoding escapes
     * the values a template echoes, so a username like `[Verify](https://…)`
     * reads as text instead of becoming a link in a mail from our domain.
     *
     * Another user's private deck, container or card stack does not exist
     * for the requester: route binding answers 404 for it on every route, so
     * no endpoint confirms it with a 403. Public ones bind as before — what
     * a non-owner may do with them is each request's `authorize()`.
     *
     * Every deck made is noted for the deck history, which gives the decks a request made their
     * first entry ({@see NewDecks}).
     */
    public function boot(): void
    {
        Markdown::withSecuredEncoding();

        Deck::created(fn (Deck $deck) => $this->app->make(NewDecks::class)->add((string) $deck->id));

        self::bindVisible('deck', Deck::class, fn (Deck $deck, ?string $userId): bool => $deck->user_id === $userId
            || $deck->visibility === ContainerVisibility::Public);
        self::bindVisible('container', Container::class, fn (Container $container, ?string $userId): bool => $container->user_id === $userId
            || $container->visibility === ContainerVisibility::Public);
        self::bindVisible('cardStack', CardStack::class, fn (CardStack $stack, ?string $userId): bool => $stack->user_id === $userId
            || $stack->container?->visibility === ContainerVisibility::Public);

        // The public API (`/api/v1/…`): per client address, on top of nginx's
        // own limit. docs/api.md names the number — change both together.
        RateLimiter::for('public-api', fn (Request $request): Limit => Limit::perMinute(self::PUBLIC_API_PER_MINUTE)->by((string) $request->ip()));

        // The combo lookup reaches Commander Spellbook. A limiter of its own,
        // because an unnamed `throttle:n,m` counts every unnamed route's hits
        // against one key per user, so searching elsewhere would use it up.
        RateLimiter::for('deck-combos', fn (Request $request): Limit => Limit::perMinute(self::DECK_COMBOS_PER_MINUTE)
            ->by($request->user()?->getAuthIdentifier() ?? 'ip:'.$request->ip()));
    }

    /**
     * Bind a route parameter to its model as implicit binding does
     * (`resolveRouteBinding`, so a malformed uuid is a 404 too), and answer
     * 404 when the requester may not see it.
     *
     * @param  class-string<Model>  $model
     * @param  Closure(Model, ?string): bool  $visible  The resource and the requester's id.
     */
    private static function bindVisible(string $parameter, string $model, Closure $visible): void
    {
        Route::bind($parameter, function (string $value) use ($model, $visible): Model {
            $resource = (new $model)->resolveRouteBinding($value);
            if ($resource === null || ! $visible($resource, request()->user()?->id)) {
                throw (new ModelNotFoundException)->setModel($model, [$value]);
            }

            return $resource;
        });
    }
}
