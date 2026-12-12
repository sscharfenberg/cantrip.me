<?php

namespace App\Services;

use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the per-deck "collection integration" mode and per-card
 * status that drive collection-aware UI on the deck show page.
 *
 * Three modes, explicitly chosen by the user via the collection-mode
 * modal (the {@see User::$collection_integration_enabled} master switch
 * is a global UI gate that overrides every deck to effective mode A
 * while it's off):
 *
 *   A — off. No badges, no claim UI, no implicit coverage. New decks
 *       start here.
 *   B — implicit deckbox. Coverage is inferred from `decks.container_id`
 *       (cards in that container count as covered). Mode-B *badge
 *       rendering* is gated on the controller side: the implicit-status
 *       payload only ships when `decks.container_id` is set so the
 *       per-row "in this deckbox / elsewhere" count has an anchor.
 *   C — explicit assignment. Per-card pivot rows in
 *       `deck_card_card_stack` drive coverage. Switching C → B/A
 *       cascade-deletes every pivot row attached to this deck (see
 *       {@see DeckCollectionModeService::setMode}).
 *
 * The seven per-card states returned by {@see statusForDeck}, highest
 * priority first:
 *
 *   claimed_for_this_deck > partially_claimed > available
 *     > claimed_by_other_deck > in_other_deckbox > wrong_printing
 *     > not_owned
 *
 * The first two follow from the card's own claims alone; the rest
 * describe a card no stack is claimed for yet.
 *
 * {@see availabilityForDeck} sits alongside those two and answers a
 * different question for *planned* decks — "can my collection cover
 * this slot?" — with a three-value taxonomy that ignores the deck's
 * mode entirely. Planned decks show availability instead of the
 * mode-B/C badges; finished and archived decks show the mode badges.
 */
class DeckCollectionStatusService
{
    public const STATUS_CLAIMED_FOR_THIS_DECK = 'claimed_for_this_deck';

    public const STATUS_PARTIALLY_CLAIMED = 'partially_claimed';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_CLAIMED_BY_OTHER_DECK = 'claimed_by_other_deck';

    public const STATUS_IN_OTHER_DECKBOX = 'in_other_deckbox';

    public const STATUS_WRONG_PRINTING = 'wrong_printing';

    public const STATUS_NOT_OWNED = 'not_owned';

    public const MODE_A = 'A';

    public const MODE_B = 'B';

    public const MODE_C = 'C';

    /**
     * Planned-deck availability states. Deliberately a separate, coarser
     * taxonomy from the mode-C statuses above: a planned deck asks
     * "can my collection cover this slot?", not "which stack backs it?".
     */
    public const AVAILABILITY_AVAILABLE = 'available';

    public const AVAILABILITY_PARTIAL = 'partial';

    public const AVAILABILITY_UNAVAILABLE = 'unavailable';

    /**
     * Determine which of the three collection-integration modes applies
     * to this user/deck combination.
     *
     * The user-level master switch overrides the per-deck choice — while
     * it's off, every deck reports effective mode A regardless of its
     * stored `collection_mode`. The stored value is preserved so flipping
     * the master switch back on restores each deck to its prior mode.
     */
    public static function effectiveMode(User $user, Deck $deck): string
    {
        if (! $user->collection_integration_enabled) {
            return self::MODE_A;
        }

        return $deck->collection_mode ?? self::MODE_A;
    }

    /**
     * Map each deck_card on this deck to its collection status.
     *
     * One batched read of every owned stack that matches any of the
     * deck's `oracle_card_id`s (covers both exact-printing and
     * wrong-printing cases) plus the deck-membership of those stacks, and
     * one of the other decks' deckboxes. Status is then resolved per
     * deck_card row in PHP ({@see resolveStatus}).
     *
     * Each entry carries the `state`, the copies claimed for the row
     * (`claimed`, at most `quantity`), the row's `quantity`, and for
     * `in_other_deckbox` the name of the deck whose deckbox holds the
     * copies (`deck_name`, null in every other state).
     *
     * @return array<string, array{state: string, claimed: int, quantity: int, deck_name: string|null}> Keyed by deck_card_id.
     */
    public static function statusForDeck(Deck $deck): array
    {
        $userId = $deck->user_id;

        $deckCardRows = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->partOfTheDeck()
            ->get(['id', 'oracle_card_id', 'default_card_id', 'quantity']);

        if ($deckCardRows->isEmpty()) {
            return [];
        }

        $oracleIds = $deckCardRows->pluck('oracle_card_id')->unique()->values();
        $deckboxes = self::deckboxesOfOtherDecks($userId, $deck->id);

        // For every owned stack matching any of the deck's oracle cards,
        // collect: stack id, default_card_id, amount, container,
        // oracle_card_id, and the pivot target — *both* deck_id and
        // deck_card_id. The deck_card_id is what distinguishes the row's
        // own claims (stack tied to this exact deck_card row) from a
        // sibling claim within the same deck (stack tied to a different
        // deck_card in the same deck). The sibling case happens after
        // partial-coverage auto-split: the claimed row carries the pivot,
        // the leftover row doesn't, and we don't want the leftover to
        // inherit the sibling's badge. Status resolution happens in PHP
        // below.
        $stacks = DB::table('card_stacks')
            ->leftJoin('default_cards', 'default_cards.id', '=', 'card_stacks.default_card_id')
            ->leftJoin('deck_card_card_stack', 'deck_card_card_stack.card_stack_id', '=', 'card_stacks.id')
            ->leftJoin('deck_cards', 'deck_cards.id', '=', 'deck_card_card_stack.deck_card_id')
            ->where('card_stacks.user_id', $userId)
            ->whereIn('default_cards.oracle_id', $oracleIds)
            ->get([
                'card_stacks.id as stack_id',
                'card_stacks.default_card_id as stack_default_card_id',
                'card_stacks.amount as amount',
                'card_stacks.container_id as container_id',
                'default_cards.oracle_id as stack_oracle_card_id',
                'deck_cards.deck_id as claimed_by_deck_id',
                'deck_cards.id as claimed_by_deck_card_id',
            ]);

        // Group by oracle_card_id, then by default_card_id, so per-row
        // resolution can ask both "is there a same-printing stack?" and
        // "is there any-printing stack of the same oracle card?".
        $byOracle = [];
        foreach ($stacks as $row) {
            $oracleId = $row->stack_oracle_card_id;
            $defaultId = $row->stack_default_card_id;
            $byOracle[$oracleId] ??= [];
            $byOracle[$oracleId][$defaultId] ??= [];
            $byOracle[$oracleId][$defaultId][] = $row;
        }

        $result = [];
        foreach ($deckCardRows as $dc) {
            $result[$dc->id] = self::resolveStatus(
                $byOracle[$dc->oracle_card_id] ?? [],
                $dc,
                $deck->id,
                $deckboxes,
            );
        }

        return $result;
    }

    /**
     * Per-deck-card "implicit deckbox" counts for mode B.
     *
     * For each deck_card row, partition the user's owned stacks of the
     * matching printing into:
     *
     *  - `in_deckbox`   — stacks whose `container_id` matches the deck's
     *                     `container_id` (the implicit-deckbox anchor).
     *  - `elsewhere`    — stacks of the same printing in any other
     *                     container (or unsorted).
     *  - `missing`      — `max(0, deck_card.quantity - (in_deckbox + elsewhere))`.
     *
     * Wrong-printing copies are deliberately not counted. Mode B is
     * per-printing — if the user wants to surface alt-printing
     * coverage, mode C's per-card picker is the path.
     *
     * Counts are at face value: the same 4-stack of a printing shared
     * by two split-row deck_cards (rare but legal) shows up as 4 on
     * each row. Each row's `missing` math still uses its own
     * `quantity`, so each row's signal stays correct in isolation —
     * the user reading both rows gets a total that double-counts the
     * stack, which is an acceptable V1 ambiguity.
     *
     * Caller must check {@see effectiveMode} === MODE_B first; this
     * method does not re-check ownership or container presence.
     *
     * @return array<string, array{in_deckbox: int, elsewhere: int, missing: int}>
     *                                                                             Keyed by deck_card_id.
     */
    public static function implicitStatusForDeck(Deck $deck): array
    {
        $userId = $deck->user_id;
        $deckContainerId = $deck->container_id;

        $deckCardRows = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->partOfTheDeck()
            ->get(['id', 'default_card_id', 'quantity']);

        if ($deckCardRows->isEmpty()) {
            return [];
        }

        $printingIds = $deckCardRows->pluck('default_card_id')->unique()->values();

        $stacks = DB::table('card_stacks')
            ->where('user_id', $userId)
            ->whereIn('default_card_id', $printingIds)
            ->get(['default_card_id', 'amount', 'container_id']);

        $byPrinting = [];
        foreach ($stacks as $row) {
            $printingId = $row->default_card_id;
            $byPrinting[$printingId] ??= ['in_deckbox' => 0, 'elsewhere' => 0];
            if ($row->container_id === $deckContainerId) {
                $byPrinting[$printingId]['in_deckbox'] += (int) $row->amount;
            } else {
                $byPrinting[$printingId]['elsewhere'] += (int) $row->amount;
            }
        }

        $result = [];
        foreach ($deckCardRows as $dc) {
            $counts = $byPrinting[$dc->default_card_id] ?? ['in_deckbox' => 0, 'elsewhere' => 0];
            $owned = $counts['in_deckbox'] + $counts['elsewhere'];
            $result[$dc->id] = [
                'in_deckbox' => $counts['in_deckbox'],
                'elsewhere' => $counts['elsewhere'],
                'missing' => max(0, (int) $dc->quantity - $owned),
            ];
        }

        return $result;
    }

    /**
     * Per-deck-card *availability* for a planned deck.
     *
     * Answers the planning question — "can my collection cover this
     * slot, or do I have to buy / trade for it?" — and is deliberately
     * independent of the deck's collection-integration mode: a planned
     * deck reports availability whether it sits in mode A, B or C. The
     * caller gates on `decks.state` and on the user-level master switch.
     *
     * A stack counts as *available* to this deck unless another deck has
     * a hold on it. Two kinds of hold, mirroring the two tracking modes:
     *
     *  - explicit — a `deck_card_card_stack` pivot row tying the stack to
     *    a deck_card of *another* deck. Pivots pointing at this deck are
     *    this deck's own copies and stay available.
     *  - implicit — the stack sits in a container that is another deck's
     *    `decks.container_id`. Any other deck counts, whatever its mode:
     *    a binder designated as a deck's deckbox holds that deck's cards
     *    regardless of whether the user switched tracking on for it.
     *
     * Per deck_card row the available copies are split into `exact`
     * (the row's own printing) and `other` (any other printing of the
     * same oracle card), and the state follows from the row's quantity:
     *
     *  - `available`   — `exact >= quantity`. The printing in the deck
     *                    list is fully covered.
     *  - `partial`     — something is available but not that: too few
     *                    copies of the printing, other printings only,
     *                    or a mix of both.
     *  - `unavailable` — no free copy of any printing. `blocked` then
     *                    tells the tooltip whether the user owns copies
     *                    that other decks hold, or none at all.
     *
     * `blocked` is the total held by other decks across every printing
     * of the oracle card and is reported in all three states.
     *
     * Counts are at face value, exactly as {@see implicitStatusForDeck}
     * documents: two deck_card rows of the same printing in this deck
     * each see the whole free pool rather than a share of it.
     *
     * A maybeboard row is judged against copies no deck holds, this one
     * included: its claims and its deckbox already serve the cards in the
     * deck, so a copy there is no copy to spare for a card only considered.
     * With `$maybeboardOnly` it answers for the maybeboard rows alone — the
     * badge they carry in every deck state, since they hold no claims and
     * the mode badges never cover them.
     *
     * @return array<string, array{state: string, needed: int, exact: int, other: int, blocked: int}>
     *                                                                                                Keyed by deck_card_id.
     */
    public static function availabilityForDeck(Deck $deck, bool $maybeboardOnly = false): array
    {
        $deckCardRows = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->when($maybeboardOnly, fn ($query) => $query->where('zone', DeckZone::Maybe->value))
            ->get(['id', 'oracle_card_id', 'default_card_id', 'quantity', 'zone']);

        if ($deckCardRows->isEmpty()) {
            return [];
        }

        $result = [];
        foreach ($deckCardRows->groupBy(fn (DeckCard $dc): int => $dc->zone->isPartOfTheDeck() ? 1 : 0) as $partOfTheDeck => $rows) {
            $oracleIds = $rows->pluck('oracle_card_id')->unique()->values()->all();
            ['free' => $freeByOracle, 'held' => $heldByOracle] = self::partitionCopies(
                $deck->user_id,
                $partOfTheDeck === 1 ? $deck->id : null,
                $oracleIds,
            );

            foreach ($rows as $dc) {
                $result[$dc->id] = self::availabilityFor(
                    $freeByOracle[$dc->oracle_card_id] ?? [],
                    $heldByOracle[$dc->oracle_card_id] ?? 0,
                    $dc->default_card_id,
                    (int) $dc->quantity,
                );
            }
        }

        return $result;
    }

    /**
     * The availability of one slot — `$needed` copies of `$printingId` —
     * against one oracle card's free copies.
     *
     * The rule {@see availabilityForDeck} documents, as a pure function so
     * every caller reaches the same verdict: the deck page for its rows, the
     * deck list import for lines of a deck that does not exist yet.
     *
     * @param  array<string, int>  $free  Printing id → free copies of this oracle card.
     * @param  int  $blocked  Copies other decks hold, across every printing.
     * @return array{state: string, needed: int, exact: int, other: int, blocked: int}
     */
    public static function availabilityFor(array $free, int $blocked, ?string $printingId, int $needed): array
    {
        $exact = $printingId === null ? 0 : ($free[$printingId] ?? 0);
        $other = array_sum($free) - $exact;

        return [
            'state' => match (true) {
                $exact >= $needed => self::AVAILABILITY_AVAILABLE,
                $exact + $other > 0 => self::AVAILABILITY_PARTIAL,
                default => self::AVAILABILITY_UNAVAILABLE,
            },
            'needed' => $needed,
            'exact' => $exact,
            'other' => $other,
            'blocked' => $blocked,
        ];
    }

    /**
     * Free and held copies of the given oracle cards for a deck that does not
     * exist yet — the deck list import's view of the collection.
     *
     * Same partition as {@see freeCopiesForOracles} with no deck of its own
     * to except: every deck's claims and every deck's deckbox hold their
     * copies. Takes the user rather than an unsaved `Deck` so "no deck to
     * except" is an explicit null the partition branches on, not an accident
     * of how a null id compares — the query builder happens to turn
     * `id != null` into `IS NOT NULL`, which is right here only by luck.
     *
     * Honours the collection-integration master switch: with it off the
     * collection is invisible, so both maps come back empty.
     *
     * @param  list<string>  $oracleIds
     * @return array{free: array<string, array<string, int>>, held: array<string, int>}
     */
    public static function freeCopiesForUser(User $user, array $oracleIds): array
    {
        if ($oracleIds === [] || ! $user->collection_integration_enabled) {
            return ['free' => [], 'held' => []];
        }

        return self::partitionCopies($user->id, null, $oracleIds);
    }

    /**
     * Free copies of the given oracle cards' printings, from this deck's
     * point of view: `oracle id → printing id → copies`.
     *
     * "Free" is {@see availabilityForDeck}'s definition, shared so the two
     * features can never drift: a copy counts unless another deck holds it,
     * either through a `deck_card_card_stack` pivot row or by sitting in a
     * container that is another deck's `decks.container_id`. Copies this
     * deck itself holds stay free — they are its own.
     *
     * Each oracle's printings come back **newest first** (set release date,
     * then printing id), so a caller breaking a tie by taking the first of
     * several equal maxima gets the newest printing without sorting again.
     *
     * Honours the collection-integration master switch, unlike the private
     * partition underneath: this is the entry point for callers outside the
     * deck page, which have no controller-level gate of their own.
     *
     * @param  list<string>  $oracleIds
     * @return array<string, array<string, int>>
     */
    public static function freeCopiesForOracles(Deck $deck, array $oracleIds): array
    {
        if ($oracleIds === [] || ! ($deck->user?->collection_integration_enabled ?? false)) {
            return [];
        }

        return self::partitionCopies($deck->user_id, $deck->id, $oracleIds)['free'];
    }

    /**
     * Narrow a `default_cards` query to printings this deck has a free copy
     * of — the SQL twin of {@see partitionCopies}'s PHP rule.
     *
     * Same definition, expressed twice because the two are asked different
     * questions: the partition needs per-printing amounts out of rows it has
     * already fetched, while this has to constrain a query *before* its
     * LIMIT so a filtered search still returns a full page. **Change one and
     * you must change the other** — `FreePrintingsConstraintTest` pins
     * them to the same answer on the same fixture for exactly that reason.
     * The deckbox half is {@see deckboxesOfOtherDecks} as a subquery.
     *
     * A printing survives when the owner has at least one stack of it that
     * is neither pivoted to a deck_card of another deck nor sitting in a
     * container that is another deck's `decks.container_id`. This deck's own
     * claims and its own deckbox do not disqualify anything.
     *
     * The caller owns the master-switch gate: this is a query fragment, and
     * silently declining to filter would widen a result set the user asked
     * to narrow.
     */
    public static function constrainToFreePrintings(Builder $query, Deck $deck): void
    {
        $query->whereExists(function (Builder $stacks) use ($deck): void {
            $stacks->from('card_stacks')
                ->whereColumn('card_stacks.default_card_id', 'default_cards.id')
                ->where('card_stacks.user_id', $deck->user_id)
                ->whereNotExists(function (Builder $claims) use ($deck): void {
                    $claims->from('deck_card_card_stack')
                        ->join('deck_cards', 'deck_cards.id', '=', 'deck_card_card_stack.deck_card_id')
                        ->whereColumn('deck_card_card_stack.card_stack_id', 'card_stacks.id')
                        ->where('deck_cards.deck_id', '!=', $deck->id);
                })
                ->where(function (Builder $unreserved) use ($deck): void {
                    $unreserved->whereNull('card_stacks.container_id')
                        ->orWhereNotIn('card_stacks.container_id', function (Builder $boxes) use ($deck): void {
                            $boxes->from('decks')
                                ->select('container_id')
                                ->where('user_id', $deck->user_id)
                                ->where('id', '!=', $deck->id)
                                ->whereNotNull('container_id');
                        });
                });
        });
    }

    /**
     * The owner's containers that hold another deck's cards: every
     * container designated as a deck's deckbox (`decks.container_id`),
     * except the deck `$deckId` itself — container id → that deck.
     *
     * The *implicit* hold of {@see availabilityForDeck}, shared by every
     * reader that asks whether a stack is spoken for: the free/held
     * partition, the mode-C status and the "Assign physical copy" picker.
     * Any other deck counts, whatever its mode or state. Null `$deckId`
     * excepts no deck. A container two decks share names the first of
     * them by name.
     *
     * @return array<string, array{deck_id: string, deck_name: string}>
     */
    public static function deckboxesOfOtherDecks(string $userId, ?string $deckId): array
    {
        $decks = DB::table('decks')
            ->where('user_id', $userId)
            ->when($deckId !== null, fn (Builder $q) => $q->where('id', '!=', $deckId))
            ->whereNotNull('container_id')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'container_id']);

        $deckboxes = [];
        foreach ($decks as $deck) {
            $deckboxes[$deck->container_id] ??= ['deck_id' => $deck->id, 'deck_name' => $deck->name];
        }

        return $deckboxes;
    }

    /**
     * Split the owner's copies of the given oracle cards into the ones this
     * deck may use and the ones another deck holds.
     *
     * `$deckId` is the deck whose own claims and deckbox stay free. Null
     * means no deck is excepted — every deck's holds count — which is what
     * {@see freeCopiesForUser} asks for on behalf of a deck not yet created.
     *
     * One batched read of every owned stack of those oracle cards,
     * left-joined through the pivot so explicit holds come back in the same
     * pass. A stack claimed by several deck_cards fans out into several
     * rows; the fold collapses them back per stack before summing, so an
     * amount is never counted twice.
     *
     * Rows arrive newest-printing-first and the `free` map is built in that
     * order, which is what lets {@see freeCopiesForOracles} promise a
     * newest-first iteration order to its callers.
     *
     * Deliberately ungated: {@see availabilityForDeck}'s caller checks the
     * master switch before it ever gets here, and re-checking would put the
     * same gate in two places.
     *
     * @param  list<string>  $oracleIds
     * @return array{free: array<string, array<string, int>>, held: array<string, int>}
     */
    private static function partitionCopies(string $userId, ?string $deckId, array $oracleIds): array
    {
        $deckboxes = self::deckboxesOfOtherDecks($userId, $deckId);

        $rows = DB::table('card_stacks')
            ->join('default_cards', 'default_cards.id', '=', 'card_stacks.default_card_id')
            ->join('sets', 'sets.id', '=', 'default_cards.set_id')
            ->leftJoin('deck_card_card_stack', 'deck_card_card_stack.card_stack_id', '=', 'card_stacks.id')
            ->leftJoin('deck_cards', 'deck_cards.id', '=', 'deck_card_card_stack.deck_card_id')
            ->where('card_stacks.user_id', $userId)
            ->whereIn('default_cards.oracle_id', $oracleIds)
            ->orderByRaw(Set::newestFirst())
            ->orderByDesc('default_cards.id')
            ->get([
                'card_stacks.id as stack_id',
                'card_stacks.default_card_id as printing_id',
                'card_stacks.amount as amount',
                'card_stacks.container_id as container_id',
                'default_cards.oracle_id as oracle_id',
                'deck_cards.deck_id as claimed_by_deck_id',
            ]);

        $stacks = [];
        foreach ($rows as $row) {
            $stacks[$row->stack_id] ??= [
                'printing_id' => $row->printing_id,
                'oracle_id' => $row->oracle_id,
                'amount' => (int) $row->amount,
                'held' => $row->container_id !== null && isset($deckboxes[$row->container_id]),
            ];

            if ($row->claimed_by_deck_id !== null && $row->claimed_by_deck_id !== $deckId) {
                $stacks[$row->stack_id]['held'] = true;
            }
        }

        $free = [];
        $held = [];
        foreach ($stacks as $stack) {
            if ($stack['held']) {
                $held[$stack['oracle_id']] = ($held[$stack['oracle_id']] ?? 0) + $stack['amount'];

                continue;
            }
            $free[$stack['oracle_id']][$stack['printing_id']] =
                ($free[$stack['oracle_id']][$stack['printing_id']] ?? 0) + $stack['amount'];
        }

        return ['free' => $free, 'held' => $held];
    }

    /**
     * Walk the relevant stacks for one deck_card and pick the
     * highest-priority status.
     *
     * The card's own claims come first. Their copies — every stack
     * pivoted to this deck_card, of any printing, as
     * {@see DeckCard::openCopies} counts them — decide alone once there
     * are any: all of the row's copies → `claimed_for_this_deck`, fewer →
     * `partially_claimed`, whatever the rest of the collection holds.
     *
     * A card no stack is claimed for looks at the same-printing stacks:
     *  1. Pivoted to nothing and not in another deck's deckbox →
     *     `available`.
     *  2. Pivoted to a deck_card in *another* deck → `claimed_by_other_deck`.
     *  3. Pivoted to nothing but lying in another deck's deckbox →
     *     `in_other_deckbox` — the implicit hold {@see availabilityForDeck}
     *     counts too. This deck's own deckbox is no hold.
     *  4. Pivoted to a sibling deck_card in *this same* deck → silently
     *     dropped (treated as consumed). The partial-coverage auto-split
     *     case relies on this: the leftover row must not inherit the
     *     claimed sibling's status.
     *
     * Falling through the same-printing checks means there's no usable
     * same-printing stack, so we report wrong-printing or not-owned
     * based on whether any other-printing stack of the same oracle card
     * exists.
     *
     * @param  array<string, array<int, object>>  $stacksByDefault  Owned stacks of the same oracle card, grouped by default_card_id.
     * @param  array<string, array{deck_id: string, deck_name: string}>  $deckboxes  {@see deckboxesOfOtherDecks}
     * @return array{state: string, claimed: int, quantity: int, deck_name: string|null}
     */
    private static function resolveStatus(array $stacksByDefault, DeckCard $deckCard, string $thisDeckId, array $deckboxes): array
    {
        $quantity = (int) $deckCard->quantity;
        $status = fn (string $state, int $claimed = 0, ?string $deckName = null): array => [
            'state' => $state,
            'claimed' => $claimed,
            'quantity' => $quantity,
            'deck_name' => $deckName,
        ];

        $claimed = 0;
        foreach ($stacksByDefault as $rows) {
            foreach ($rows as $row) {
                if ($row->claimed_by_deck_card_id === $deckCard->id) {
                    $claimed += (int) $row->amount;
                }
            }
        }
        if ($claimed > 0) {
            return $claimed >= $quantity
                ? $status(self::STATUS_CLAIMED_FOR_THIS_DECK, $quantity)
                : $status(self::STATUS_PARTIALLY_CLAIMED, $claimed);
        }

        // Same-printing stacks first — they decide between available,
        // claimed-elsewhere and another deck's deckbox.
        $samePrinting = $stacksByDefault[$deckCard->default_card_id] ?? [];
        $hasFree = false;
        $claimedByOtherDeck = false;
        $heldByDeckbox = null;

        foreach ($samePrinting as $row) {
            if ($row->claimed_by_deck_id === null) {
                $deckbox = $row->container_id === null ? null : ($deckboxes[$row->container_id] ?? null);
                if ($deckbox === null) {
                    $hasFree = true;
                } else {
                    $heldByDeckbox ??= $deckbox['deck_name'];
                }
            } elseif ($row->claimed_by_deck_id !== $thisDeckId) {
                $claimedByOtherDeck = true;
            }
            // else: pivoted to a sibling deck_card in the same deck —
            // intentionally not counted toward any positive state.
        }

        if ($hasFree) {
            return $status(self::STATUS_AVAILABLE);
        }
        if ($claimedByOtherDeck) {
            return $status(self::STATUS_CLAIMED_BY_OTHER_DECK);
        }
        if ($heldByDeckbox !== null) {
            return $status(self::STATUS_IN_OTHER_DECKBOX, deckName: $heldByDeckbox);
        }

        // No usable same-printing stack. Other-printing stacks of the
        // same oracle card exist? Then wrong_printing is the actionable
        // hint (swap the printing). Otherwise the user has nothing left
        // to back this row → not_owned.
        foreach ($stacksByDefault as $printingId => $rows) {
            if ($printingId !== $deckCard->default_card_id && $rows !== []) {
                return $status(self::STATUS_WRONG_PRINTING);
            }
        }

        return $status(self::STATUS_NOT_OWNED);
    }
}
