<?php

namespace App\Services\CommanderSpellbook;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Commander Spellbook's "find my combos" (`POST /find-my-combos`): the combos
 * a deck list holds, and those it is one card short of.
 *
 * Its API asks for sparse, unauthenticated requests naming the service in the
 * User-Agent (`cantrip.commander_spellbook.user_agent`), names 80 requests a
 * minute a safe rate, asks for a 429 to be handled, and for credit with a link
 * back — the deck page's combo section gives both; its terms welcome building
 * on the API used reasonably: caching what can be, no needless requests, no
 * crawling. So a deck list is asked once a day at most: the answer is cached
 * by the list itself, the cards sorted, whoever asks; a failure is not cached.
 * Every request counts against {@see REQUESTS_PER_MINUTE} for the whole app,
 * whoever caused it, and after a 429 no request goes out until its
 * `Retry-After` has passed ({@see coolDownSeconds()}); either refusal fails the
 * lookup as Commander Spellbook not answering would.
 * The answer is paginated across all of its lists together; at most
 * {@see MAX_PAGES} pages of {@see PAGE_SIZE} are read, and `more` says whether
 * Commander Spellbook knows more combos than that.
 *
 * Only what the deck page shows is kept of each combo ({@see combo()}), so the
 * cache holds a few kilobytes where the API answers with hundreds.
 *
 * @phpstan-type SpellbookCard array{oracle_id: string|null, name: string}
 * @phpstan-type SpellbookCombo array{id: string, cards: list<SpellbookCard>, requirements: list<string>, produces: list<string>, popularity: int}
 * @phpstan-type SpellbookCombos array{included: list<SpellbookCombo>, almost_included: list<SpellbookCombo>, more: bool}
 */
class CommanderSpellbookClient
{
    public const TIMEOUT_SECONDS = 15;

    /** Combos asked for per request. */
    public const PAGE_SIZE = 100;

    /** Requests one lookup makes at most. */
    public const MAX_PAGES = 3;

    /** How long an answer is kept for the same deck list. */
    public const CACHE_SECONDS = 86_400;

    /** Requests to Commander Spellbook a minute from the whole app, every user's lookups together: below the 80 its API names safe. */
    public const REQUESTS_PER_MINUTE = 60;

    /** The rate limiter's key for those requests. */
    public const RATE_LIMITER_KEY = 'commander-spellbook:requests';

    /** How long no request goes out after a 429 without a usable `Retry-After`. */
    public const COOL_DOWN_SECONDS = 60;

    /** The longest `Retry-After` heeded, so a garbled header cannot switch the lookup off for days. */
    public const MAX_COOL_DOWN_SECONDS = 900;

    /** Until when (a Unix timestamp) no request goes out, after a 429. */
    private const COOL_DOWN_KEY = 'commander-spellbook:cool-down-until';

    /** The API's own limits on a deck list. */
    public const MAX_COMMANDERS = 12;

    public const MAX_MAIN = 600;

    /** A combo's id, as its page on commanderspellbook.com names it ("742-1295", "513-5034--46"). */
    private const COMBO_ID = '/^[0-9A-Za-z-]{1,128}$/';

    /** Feature statuses that are the engine's bookkeeping, not a result a player reads. */
    private const UTILITY_FEATURES = ['HU', 'PU'];

    private const CACHE_PREFIX = 'commander-spellbook:find-my-combos:';

    /**
     * The combos in a deck list, and those it is one card short of.
     *
     * @param  array<string, int>  $commanders  Card name → copies, for the command zone.
     * @param  array<string, int>  $main  Card name → copies, for the rest of the deck.
     * @return SpellbookCombos
     *
     * @throws CommanderSpellbookUnavailable when Commander Spellbook does not answer as documented
     */
    public function findMyCombos(array $commanders, array $main): array
    {
        $body = [
            'commanders' => self::cardList($commanders, self::MAX_COMMANDERS),
            'main' => self::cardList($main, self::MAX_MAIN),
        ];

        return Cache::remember(
            self::CACHE_PREFIX.hash('sha256', (string) json_encode($body)),
            self::CACHE_SECONDS,
            fn (): array => $this->fetch($body),
        );
    }

    /**
     * A list the API reads, sorted by name so the same cards make the same
     * request — and the same cache key — whatever order the deck lists them in.
     *
     * @param  array<string, int>  $cards
     * @return list<array{card: string, quantity: int}>
     */
    private static function cardList(array $cards, int $limit): array
    {
        ksort($cards, SORT_STRING);
        $list = [];
        foreach ($cards as $name => $quantity) {
            $list[] = ['card' => (string) $name, 'quantity' => max(1, $quantity)];
        }

        return array_slice($list, 0, $limit);
    }

    /**
     * @param  array{commanders: list<array{card: string, quantity: int}>, main: list<array{card: string, quantity: int}>}  $body
     * @return SpellbookCombos
     */
    private function fetch(array $body): array
    {
        $included = [];
        $almostIncluded = [];
        $more = false;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $results = $this->page($body, $page * self::PAGE_SIZE, $more);
            foreach ($results['included'] as $variant) {
                if (($combo = self::combo($variant)) !== null) {
                    $included[] = $combo;
                }
            }
            foreach ($results['almostIncluded'] as $variant) {
                if (($combo = self::combo($variant)) !== null) {
                    $almostIncluded[] = $combo;
                }
            }
            if (! $more) {
                break;
            }
        }

        return ['included' => $included, 'almost_included' => $almostIncluded, 'more' => $more];
    }

    /**
     * One page of the answer. `$more` says whether another follows: the
     * offset of the next is computed here, never read from the answer's
     * `next` address, so the lookup only ever asks Commander Spellbook.
     *
     * @param  array{commanders: list<array{card: string, quantity: int}>, main: list<array{card: string, quantity: int}>}  $body
     * @return array{included: list<mixed>, almostIncluded: list<mixed>}
     *
     * @throws CommanderSpellbookUnavailable
     */
    private function page(array $body, int $offset, ?bool &$more): array
    {
        $coolDownUntil = Cache::get(self::COOL_DOWN_KEY);
        if (is_int($coolDownUntil) && $coolDownUntil > now()->getTimestamp()) {
            throw new CommanderSpellbookUnavailable('Commander Spellbook asked for a pause (429).');
        }
        if (RateLimiter::tooManyAttempts(self::RATE_LIMITER_KEY, self::REQUESTS_PER_MINUTE)) {
            throw new CommanderSpellbookUnavailable('The lookups used up their requests to Commander Spellbook for this minute.');
        }
        RateLimiter::hit(self::RATE_LIMITER_KEY, 60);

        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) config('cantrip.commander_spellbook.user_agent'),
                'Accept' => 'application/json',
            ])
                ->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->withQueryParameters(['limit' => self::PAGE_SIZE, 'offset' => $offset])
                ->post(rtrim((string) config('cantrip.commander_spellbook.api_url'), '/').'/find-my-combos', $body);
        } catch (ConnectionException) {
            throw new CommanderSpellbookUnavailable('Commander Spellbook did not answer.');
        }

        if ($response->status() === 429) {
            $seconds = self::coolDownSeconds($response);
            Cache::put(self::COOL_DOWN_KEY, now()->getTimestamp() + $seconds, $seconds);

            throw new CommanderSpellbookUnavailable("Commander Spellbook answered 429; no request for {$seconds} s.");
        }
        if (! $response->successful()) {
            throw new CommanderSpellbookUnavailable("Commander Spellbook answered {$response->status()}.");
        }

        $data = $response->json();
        $results = is_array($data) ? ($data['results'] ?? null) : null;
        if (! is_array($results) || ! self::isList($results['included'] ?? null) || ! self::isList($results['almostIncluded'] ?? null)) {
            throw new CommanderSpellbookUnavailable('Commander Spellbook answered in a shape the lookup cannot read.');
        }

        $more = ($data['next'] ?? null) !== null;

        return ['included' => $results['included'], 'almostIncluded' => $results['almostIncluded']];
    }

    /**
     * How long to leave Commander Spellbook alone after a 429: its
     * `Retry-After`, in seconds or as a date, held to
     * {@see MAX_COOL_DOWN_SECONDS}; {@see COOL_DOWN_SECONDS} without one.
     */
    public static function coolDownSeconds(Response $response): int
    {
        $retryAfter = trim($response->header('Retry-After'));
        if (ctype_digit($retryAfter)) {
            $seconds = (int) $retryAfter;
        } elseif ($retryAfter !== '' && ($date = strtotime($retryAfter)) !== false) {
            $seconds = $date - now()->getTimestamp();
        } else {
            $seconds = self::COOL_DOWN_SECONDS;
        }

        return max(1, min(self::MAX_COOL_DOWN_SECONDS, $seconds));
    }

    /** @phpstan-assert-if-true list<mixed> $value */
    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /**
     * What the deck page shows of a combo: its cards, the other pieces it
     * requires ("A creature with power 3 or greater"), what it produces and
     * how many decks on EDHREC play it. Null for a combo without a usable id
     * or cards — a link and a list of cards are the least a combo row needs.
     *
     * @return SpellbookCombo|null
     */
    public static function combo(mixed $variant): ?array
    {
        if (! is_array($variant) || ! is_string($variant['id'] ?? null) || preg_match(self::COMBO_ID, $variant['id']) !== 1) {
            return null;
        }

        $cards = [];
        foreach (is_array($variant['uses'] ?? null) ? $variant['uses'] : [] as $use) {
            $card = is_array($use) ? ($use['card'] ?? null) : null;
            if (! is_array($card) || ! is_string($card['name'] ?? null) || trim($card['name']) === '') {
                continue;
            }
            $oracleId = $card['oracleId'] ?? null;
            $cards[] = [
                'oracle_id' => is_string($oracleId) && preg_match('/^[0-9a-f-]{36}$/i', $oracleId) === 1 ? strtolower($oracleId) : null,
                'name' => $card['name'],
            ];
        }
        if ($cards === []) {
            return null;
        }

        $requirements = [];
        foreach (is_array($variant['requires'] ?? null) ? $variant['requires'] : [] as $require) {
            $name = is_array($require) ? ($require['template']['name'] ?? null) : null;
            if (is_string($name) && trim($name) !== '') {
                $requirements[] = $name;
            }
        }

        $produces = [];
        foreach (is_array($variant['produces'] ?? null) ? $variant['produces'] : [] as $produced) {
            $feature = is_array($produced) ? ($produced['feature'] ?? null) : null;
            if (is_array($feature) && is_string($feature['name'] ?? null) && ! in_array($feature['status'] ?? null, self::UTILITY_FEATURES, true)) {
                $produces[] = $feature['name'];
            }
        }

        return [
            'id' => $variant['id'],
            'cards' => $cards,
            'requirements' => $requirements,
            'produces' => $produces,
            'popularity' => is_int($variant['popularity'] ?? null) ? $variant['popularity'] : 0,
        ];
    }
}
