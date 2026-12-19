<?php

namespace App\Http\Middleware;

use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\User;
use App\Services\DeckHistory\DeckHistoryService;
use App\Services\DeckHistory\NewDecks;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Writes the deck history ({@see DeckHistoryService}) around every request that may change a
 * deck: a snapshot of each such deck before and after, the difference recorded as one batch.
 * Watching the result rather than the writes keeps every path in: Eloquent or not, merges,
 * splits, cascades.
 *
 * Which decks a request may change:
 * - The route's `{deck}`, when it is the user's own.
 * - On the collection routes that can free claims or take copies out of decks, the user's decks
 *   claiming the stacks the request names: the route's card stack, the stacks picked, the
 *   container's stacks, or for the whole collection every one.
 * Each deck is locked from the first snapshot until its batch is written (oldest id first, so two
 * requests never wait for each other), so two requests changing one deck at once are told one
 * after the other, not each with the other's change as well. A deck still locked after
 * {@see self::LOCK_WAIT_SECONDS} goes unwatched for that request.
 *
 * A route that makes decks ({@see self::CREATES}) gives each deck it made one entry saying how.
 * A precognitive request — a form's validation as the user types — changes nothing and is
 * left alone.
 *
 * Never fails a request: a history that cannot be written is reported and left out.
 */
class RecordDeckHistory
{
    /** How long a request waits for another one to finish with a deck it changes. */
    public const LOCK_WAIT_SECONDS = 5;

    /** Routes that make decks → how the history names it. */
    private const CREATES = [
        'decks.store' => 'form',
        'decks.import.store' => 'csv',
        'decks.import-list.store' => 'list',
        'decks.duplicate' => 'duplicate',
    ];

    /** Collection routes that can free a deck's claims or take copies out of decks. */
    private const COLLECTION_ROUTES = [
        'collection.destroy',
        'cardstack.destroy',
        'cardstack.destroySelected',
        'cardstack.unclaim',
        'container.destroy',
        'container.prune',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($request->isMethodSafe() || ! $user instanceof User || $request->isAttemptingPrecognition()) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        $source = self::CREATES[$routeName] ?? null;
        if ($source !== null) {
            app(NewDecks::class)->forget();
        }
        $withClaims = (bool) $user->collection_integration_enabled;

        /** @var list<Lock> $locks */
        $locks = [];
        $snapshots = [];
        foreach (self::attempt(fn () => self::watched($request, $user, $routeName)) ?? [] as $deckId) {
            $lock = self::attempt(function () use ($deckId): ?Lock {
                $lock = Cache::lock("deck-history:{$deckId}", 60);
                try {
                    $lock->block(self::LOCK_WAIT_SECONDS);
                } catch (LockTimeoutException) {
                    return null;
                }

                return $lock;
            });
            if ($lock === null) {
                continue;
            }
            $locks[] = $lock;
            $snapshots[$deckId] = self::attempt(fn () => DeckHistoryService::snapshot($deckId, $withClaims));
        }

        try {
            $response = $next($request);

            foreach ($snapshots as $deckId => $before) {
                if ($before === null) {
                    continue;
                }
                self::attempt(function () use ($deckId, $before, $withClaims): void {
                    if (Deck::query()->whereKey($deckId)->exists()) {
                        DeckHistoryService::record($deckId, $before, DeckHistoryService::snapshot($deckId, $withClaims));
                    }
                });
            }
        } finally {
            foreach ($locks as $lock) {
                self::attempt(fn () => $lock->release());
            }
        }

        if ($source !== null) {
            self::attempt(function () use ($user, $source, $request): void {
                $from = $source === 'duplicate' && $request->route('deck') instanceof Deck ? $request->route('deck')->name : null;
                Deck::query()
                    ->whereIn('id', app(NewDecks::class)->ids())
                    ->where('user_id', $user->id)
                    ->get()
                    ->each(fn (Deck $deck) => DeckHistoryService::recordCreated($deck, $source, $from));
            });
        }

        return $response;
    }

    /**
     * The user's decks the request may change, oldest id first.
     *
     * @return list<string>
     */
    private static function watched(Request $request, User $user, ?string $routeName): array
    {
        $deck = $request->route('deck');
        if ($deck instanceof Deck) {
            return $deck->user_id === $user->id ? [(string) $deck->id] : [];
        }
        if (! in_array($routeName, self::COLLECTION_ROUTES, true)) {
            return [];
        }

        $claims = DB::table('deck_card_card_stack')
            ->join('deck_cards', 'deck_cards.id', '=', 'deck_card_card_stack.deck_card_id')
            ->join('decks', 'decks.id', '=', 'deck_cards.deck_id')
            ->where('decks.user_id', $user->id);
        $stack = $request->route('cardStack');
        $container = $request->route('container');
        if ($stack instanceof CardStack) {
            $claims->where('deck_card_card_stack.card_stack_id', $stack->id);
        } elseif ($container instanceof Container) {
            $claims->whereIn('deck_card_card_stack.card_stack_id', CardStack::query()->select('id')->where('container_id', $container->id));
        } elseif ($routeName === 'cardstack.destroySelected') {
            $ids = $request->input('card_stack_ids');
            $claims->whereIn('deck_card_card_stack.card_stack_id', array_values(array_filter(
                is_array($ids) ? $ids : [],
                fn ($id) => is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1,
            )));
        }

        return $claims->distinct()->orderBy('decks.id')->pluck('decks.id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T|null
     */
    private static function attempt(callable $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
