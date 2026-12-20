<?php

namespace App\Services;

use App\Companions\CompanionRegistry;
use App\Enums\Finish;
use App\Formats\FormatProfile;
use App\Models\Deck;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Rulebreakers\RulebreakerRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Searches for cards eligible to be added to a deck.
 *
 * Two public entry points, same response shape, different use cases:
 *
 *  - {@see searchOracleForDeck} — oracle-level search. Ignores
 *    `set:` / `cn:` tokens (a negated one counts, like `r:`) and returns
 *    distinct oracle cards with their newest printing auto-resolved, so
 *    the user types a name and picks an oracle card without worrying
 *    about which printing to show. Quick Add's own search is
 *    {@see searchOracleCardsForDeck}, which honors every token.
 *  - {@see searchPrintingsForDeck} — printing-level search. Honors
 *    `set:` / `cn:` tokens and can return multiple printings of the
 *    same oracle card. Used by the full card-add modal where the user
 *    explicitly picks a specific printing. An optional `includeNonLegal`
 *    flag drops the format-legality filter while keeping color identity
 *    enforcement — for when the user wants to sleeve up something banned
 *    in a Rule 0 / kitchen table context.
 *
 * Both paths:
 *  - Filter by commander color identity when the format enforces it
 *  - AND-match every normalized query segment against `searchable_name`
 *  - Rank exact > prefix > contains on the first segment
 *
 * Legality is applied unconditionally in the oracle path and conditionally
 * in the printings path.
 *
 * @phpstan-import-type CardFilter from CardSearchParser
 */
final class DeckCardSearchService
{
    public const DEFAULT_LIMIT = 20;

    public const PRINTINGS_LIMIT = 100;

    /**
     * Candidate pool size for the quick-add oracle search. Over-fetched so
     * that filtering out cards already at the format's per-card max still
     * leaves a usable page of results when the deck happens to contain many
     * cards matching the query (e.g. searching "land" in a deck with 30+
     * lands already in the 99).
     */
    public const QUICK_ADD_CANDIDATE_LIMIT = 100;

    /**
     * Upper bound on the number of oracle cards considered in phase 1 of
     * {@see searchPrintingsForDeck}. Each oracle has a handful of printings,
     * so 200 oracles maps to ~1–2k printings — comfortably above the 60-row
     * PRINTINGS_LIMIT, while keeping the IN(…) clause small enough for an
     * index lookup on the FK rather than a hash join.
     */
    public const ORACLE_PREFILTER_LIMIT = 200;

    /**
     * Oracle-level search — returns up to $limit distinct oracle cards,
     * each with its newest printing resolved.
     *
     * Any `set:` / `cn:` tokens in the query are ignored; this path is
     * about picking a card, not a specific printing. The card tokens
     * ({@see CardSearchFilters}) apply, the printing tokens (`r:`, a
     * negated `set:` / `cn:`) as "a printing of the card".
     *
     * The newest printing is fetched in a single batched query rather than
     * via an Eloquent `hasOneOfMany` relationship, because Laravel's
     * `ofMany` builder can't express "aggregate on a joined table column"
     * without generating an invalid dotted SQL alias.
     *
     * @return array<int, array{
     *     oracle_id: string,
     *     name: string,
     *     cmc: float,
     *     color_identity: string|null,
     *     printing: array{
     *         id: string,
     *         card_image_0: string|null,
     *         card_image_1: string|null,
     *         set_code: string,
     *         collector_number: string
     *     }|null
     * }>
     */
    public static function searchOracleForDeck(Deck $deck, string $rawQuery, int $limit = self::DEFAULT_LIMIT): array
    {
        $parsed = CardSearchParser::parse($rawQuery);
        if (! $parsed) {
            return [];
        }

        $query = OracleCard::query()->legalIn($deck->format);

        self::applyColorIdentityFilter($query, $deck);
        OracleNameSearch::applyMultiTableNameSegments($query, $parsed['normalized_name_segments']);
        CardSearchFilters::apply($query, $parsed['filters'], 'oracle_cards.id');
        OracleNameSearch::applyNameRanking($query, $parsed['normalized_name_segments']);

        $oracleCards = $query
            ->select('oracle_cards.id', 'oracle_cards.name', 'oracle_cards.cmc', 'oracle_cards.color_identity', 'oracle_cards.searchable_name')
            ->limit($limit)
            ->get();

        if ($oracleCards->isEmpty()) {
            return [];
        }

        $oracleIds = $oracleCards->pluck('id')->all();
        $newestPrintings = self::fetchNewestPrintings(
            $oracleIds,
            $parsed['filters'],
            OracleNameSearch::flavorPrintings($oracleIds, $parsed['normalized_name_segments']),
        );

        return $oracleCards
            ->map(fn (OracleCard $card): array => [
                'oracle_id' => $card->id,
                'name' => $card->name,
                'cmc' => (float) $card->cmc,
                'color_identity' => $card->color_identity,
                'printing' => $newestPrintings[$card->id] ?? null,
            ])
            ->all();
    }

    /**
     * Batch-fetch the newest printing for each given oracle card id, among
     * those the search's printing tokens let through. A card found by a
     * printing's flavor name gets the newest of the printings carrying it,
     * when the tokens let one through ({@see OracleNameSearch::flavorPrintings}).
     *
     * "Newest" is decided by `sets.released_at` (desc), with `default_cards.id`
     * as a deterministic tie-breaker. Returns a map keyed by oracle_id so the
     * caller can look up each printing in O(1) when assembling results.
     *
     * Public for the combo lookup's missing cards, which an add puts in the
     * deck by Quick Add's rule ({@see CommanderSpellbook\DeckCombosService}).
     *
     * @param  string[]  $oracleIds
     * @param  list<CardFilter>  $filters
     * @param  array<string, list<string>>  $flavored  Oracle id → the printings whose flavor name found it.
     * @return array<string, array{id: string, card_image_0: string|null, card_image_1: string|null, set_code: string, collector_number: string}>
     */
    public static function fetchNewestPrintings(array $oracleIds, array $filters = [], array $flavored = []): array
    {
        if ($oracleIds === []) {
            return [];
        }

        $rows = DB::table('default_cards as dc')
            ->join('sets as s', 'dc.set_id', '=', 's.id')
            ->whereIn('dc.oracle_id', $oracleIds)
            ->select(
                'dc.id',
                'dc.oracle_id',
                'dc.card_image_0',
                'dc.card_image_1',
                'dc.collector_number',
                's.code as set_code',
                's.released_at',
            )
            ->orderByRaw(Set::newestFirst('s.released_at'))
            ->orderBy('dc.id', 'desc');
        CardSearchFilters::applyPrinting($rows, $filters, 'dc');
        $rows = $rows->get();

        $flavoredIds = array_map(array_flip(...), $flavored);
        $printings = [];
        $carriesFlavor = [];
        foreach ($rows as $row) {
            $carries = isset($flavoredIds[$row->oracle_id][$row->id]);
            // Newest first: keep the first row, until the first that carries the flavor name.
            if (isset($printings[$row->oracle_id]) && ($carriesFlavor[$row->oracle_id] || ! $carries)) {
                continue;
            }
            $printings[$row->oracle_id] = [
                'id' => $row->id,
                'card_image_0' => $row->card_image_0,
                'card_image_1' => $row->card_image_1,
                'set_code' => $row->set_code,
                'collector_number' => $row->collector_number,
            ];
            $carriesFlavor[$row->oracle_id] = $carries;
        }

        return $printings;
    }

    /**
     * Narrow the free copies of each card to the printings the search's
     * printing tokens let through.
     *
     * @param  array<string, array<string, int>>  $freeCopies  Oracle id → printing id → free copies.
     * @param  list<string>  $oracleIds
     * @param  list<CardFilter>  $filters
     * @return array<string, array<string, int>>
     */
    private static function onlyMatchingPrintings(array $freeCopies, array $oracleIds, array $filters): array
    {
        $printingFilters = CardSearchFilters::printingFilters($filters);
        if ($freeCopies === [] || $printingFilters === []) {
            return $freeCopies;
        }

        $matching = DB::table('default_cards')->whereIn('default_cards.oracle_id', $oracleIds);
        CardSearchFilters::applyPrinting($matching, $printingFilters, 'default_cards');
        $matchingIds = array_flip($matching->pluck('default_cards.id')->all());

        return array_map(fn (array $copies): array => array_intersect_key($copies, $matchingIds), $freeCopies);
    }

    /**
     * Pick the printing a quick-add should use for one oracle card.
     *
     * The printing with the most free copies wins. `$freeCopies` arrives
     * newest-printing-first from
     * {@see DeckCollectionStatusService::freeCopiesForOracles}, and the
     * comparison below is a strict `>`, so a tie between equal counts keeps
     * the first — i.e. the newest of the tied printings.
     *
     * An empty map means the collection has nothing free for this card, or
     * the master switch is off: fall back to `$newestPrintingId`, the rule
     * that governed every add before this.
     *
     * Public because it is the quick-add preference rule and the only part
     * of it that can be tested directly: `searchOracleCardsForDeck` orders
     * by `CHAR_LENGTH`, so the whole search path is Postgres-only, while this
     * is a pure function over the two inputs.
     *
     * @param  array<string, int>  $freeCopies  Printing id → free copies, newest printing first.
     */
    public static function preferredPrintingId(array $freeCopies, ?string $newestPrintingId): ?string
    {
        $bestId = null;
        $bestCount = 0;
        foreach ($freeCopies as $printingId => $copies) {
            if ($copies > $bestCount) {
                $bestId = $printingId;
                $bestCount = $copies;
            }
        }

        return $bestId ?? $newestPrintingId;
    }

    /**
     * Quick-add oracle search — returns oracle cards with each face's
     * `type_line` and `mana_cost`, shaped like the commander-search response.
     *
     * Honors `set:` / `cn:` tokens so the user can narrow by printing
     * provenance even though the result itself is oracle-level (a single
     * row per oracle card, not per printing).
     *
     * Two-phase performance pattern: SQL handles only the cheap, indexed
     * predicates on `oracle_cards` (name, legality, color identity), with
     * `set:` / `cn:` pushed into a `whereHas('defaults')` correlated
     * subquery. Faces are eager-loaded with the minimum columns needed for
     * the response so the mapper doesn't trigger N+1 queries.
     *
     * @return array<int, array{
     *     id: string,
     *     name: string,
     *     color_identity: string|null,
     *     default_card_id: string|null,
     *     is_basic_land: bool,
     *     has_unlimited_copies: bool,
     *     copy_limit: int|null,
     *     flavor_name: string|null,
     *     faces: array<int, array{type_line: string|null, mana_cost: string|null}>
     * }>
     */
    public static function searchOracleCardsForDeck(Deck $deck, string $rawQuery, int $limit = self::DEFAULT_LIMIT): array
    {
        $parsed = CardSearchParser::parse($rawQuery);
        if (! $parsed) {
            return [];
        }

        $query = OracleCard::query()->legalIn($deck->format);

        self::applyColorIdentityFilter($query, $deck);
        OracleNameSearch::applyMultiTableNameSegments($query, $parsed['normalized_name_segments']);

        $filters = CardSearchFilters::of($parsed);
        CardSearchFilters::apply($query, $filters, 'oracle_cards.id');

        OracleNameSearch::applyNameRanking($query, $parsed['normalized_name_segments']);

        // Over-fetch so the per-card-max filter below still produces a full
        // page when the deck already contains many matching cards.
        // `oracle_text` is included on the faces select so `hasUnlimitedCopiesRule`
        // (called inside canAddCopy) doesn't trigger an N+1 lazy-load, and the
        // format's legality row so a restricted card is held to one copy.
        $candidates = $query
            ->select('oracle_cards.id', 'oracle_cards.name', 'oracle_cards.color_identity')
            ->with([
                'faces' => fn ($q) => $q->select('oracle_card_id', 'face_index', 'mana_cost', 'type_line', 'oracle_text')
                    ->orderBy('face_index'),
                'legalities' => fn ($q) => $q->where('format', $deck->format->value),
            ])
            ->limit(self::QUICK_ADD_CANDIDATE_LIMIT)
            ->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        // Drop cards the deck already has at the format's per-card maximum:
        // singleton (already in the deck) for commander-likes, max-copies
        // (4 of any non-basic, non-unlimited card) for constructed. The deck
        // size plays no part — adding past the format's maximum is allowed —
        // and neither does the maybeboard, which is no part of the deck.
        $copiesByOracleId = $deck->deckCards()
            ->partOfTheDeck()
            ->whereIn('oracle_card_id', $candidates->pluck('id'))
            ->selectRaw('oracle_card_id, SUM(quantity) as total')
            ->groupBy('oracle_card_id')
            ->pluck('total', 'oracle_card_id');

        $profile = $deck->format->rules();

        $survivors = $candidates
            ->filter(fn (OracleCard $card): bool => $profile->canAddCopy(
                $card,
                (int) ($copiesByOracleId[$card->id] ?? 0),
                $card->legalities->first()?->legality,
            )->allowed)
            ->take($limit)
            ->values();

        // Resolve each survivor's printing so the quick-add click can POST a
        // `default_card_id` to /api/decks/{deck}/cards without an
        // intermediate lookup. Preference order:
        //
        //   1. the printing this deck has most copies of free in the
        //      collection — quick-adding a card you own should reach for the
        //      cardboard you can actually put in the deck, not whatever came
        //      out most recently;
        //   2. failing that, the newest printing, which is the rule that
        //      applied to every add before this and still applies whenever
        //      the collection has nothing to offer or the
        //      collection-integration master switch is off.
        //
        // Both only among the printings the search's printing tokens let
        // through: `bolt -set:sld` never adds the Secret Lair one. A card
        // found by a printing's flavor name, not its own, is added as a
        // printing carrying it, as the list import adds it: both rules then
        // choose among those.
        $survivorOracleIds = $survivors->pluck('id')->all();
        $flavored = OracleNameSearch::flavorPrintings($survivorOracleIds, $parsed['normalized_name_segments']);
        $newestPrintings = self::fetchNewestPrintings($survivorOracleIds, $filters, $flavored);
        $freeCopies = self::onlyMatchingPrintings(
            DeckCollectionStatusService::freeCopiesForOracles($deck, $survivorOracleIds),
            $survivorOracleIds,
            $filters,
        );
        foreach ($flavored as $oracleId => $printingIds) {
            // Only where the printing tokens let one of them through.
            if (in_array($newestPrintings[$oracleId]['id'] ?? null, $printingIds, true)) {
                $freeCopies[$oracleId] = array_intersect_key($freeCopies[$oracleId] ?? [], array_flip($printingIds));
            }
        }
        $flavorNames = $flavored === []
            ? []
            : DB::table('default_cards')->whereIn('id', array_merge(...array_values($flavored)))->pluck('flavor_name', 'id')->all();

        return $survivors
            ->map(function (OracleCard $card) use ($freeCopies, $newestPrintings, $flavorNames, $profile): array {
                $printingId = self::preferredPrintingId($freeCopies[$card->id] ?? [], $newestPrintings[$card->id]['id'] ?? null);

                return [
                    'id' => $card->id,
                    'name' => $card->name,
                    'color_identity' => $card->color_identity,
                    'default_card_id' => $printingId,
                    // Cards exempt from per-card copy limits — the frontend uses these
                    // to decide when a result row should stick around past the max.
                    'is_basic_land' => in_array($card->name, FormatProfile::BASIC_LANDS, true),
                    'has_unlimited_copies' => $card->hasUnlimitedCopiesRule(),
                    'copy_limit' => $profile->ownCopyLimit($card, $card->legalities->first()?->legality),
                    // The flavor name the card was found by, where the printing
                    // added carries it ($flavorNames holds only those printings);
                    // null when its own name explains the match.
                    'flavor_name' => $flavorNames[$printingId] ?? null,
                    'faces' => $card->faces->map(fn ($face) => [
                        'type_line' => $face->type_line,
                        'mana_cost' => $face->mana_cost,
                    ])->values()->all(),
                ];
            })
            ->all();
    }

    /**
     * Printing-level search — returns all matching printings.
     * Filters push into the related oracle card so legality + CI still apply.
     *
     * Honors `set:` / `cn:` tokens from the query so the user can pin
     * results to a specific printing. When `$includeNonLegal` is true,
     * both the format-legality filter AND the color-identity filter are
     * dropped — it's the full Rule 0 / kitchen-table escape hatch.
     *
     * @return array<int, array{
     *     oracle_id: string,
     *     name: string,
     *     cmc: float,
     *     color_identity: string|null,
     *     printing: array{
     *         id: string,
     *         name: string,
     *         card_image_0: string|null,
     *         card_image_1: string|null,
     *         artist: string|null,
     *         cn: string,
     *         finishes: array<string>,
     *         set: array{name: string, code: string, path: string|null}|null
     *     }
     * }>
     */
    public static function searchPrintingsForDeck(
        Deck $deck,
        string $rawQuery,
        bool $includeNonLegal = false,
        bool $onlyAvailable = false,
    ): array {
        $parsed = CardSearchParser::parse($rawQuery);
        if (! $parsed) {
            return [];
        }

        // Resolve the companion's profile once (if any). Each result is
        // probed against `failsAddingCard()` so the frontend can render a
        // soft warning badge on cards that would break the rule. Post-
        // consolidation, `$deck->companion` is a DeckCard row; the profile
        // lookup wants the underlying OracleCard.
        $deck->loadMissing('companion.oracleCard');
        $companionOracle = $deck->companion?->oracleCard;
        $companionProfile = $companionOracle !== null
            ? CompanionRegistry::profileFor($companionOracle)
            : null;

        // Two-phase search to avoid the `LIKE '%term%'` running on the much
        // larger default_cards table (the leading wildcard prevents any
        // index from helping, so a direct query forced a full table scan
        // followed by per-row EXISTS evaluation — multi-second for common
        // terms like "face").
        //
        // Phase 1: filter on oracle_cards. CardNameNormalizer runs on both
        // import paths (OracleCardsService, DefaultCardsService) using the
        // same pipeline, so an oracle whose searchable_name matches always
        // has matching printings — and oracle_cards is ~30k rows, so even
        // a leading-wildcard scan completes in milliseconds. We pull the
        // full oracle row (and faces, when a companion is set) so phase 2
        // doesn't need to re-fetch it as an eager load on each printing.
        $oracleQuery = OracleCard::query();
        if (! $includeNonLegal) {
            $oracleQuery->legalIn($deck->format);
            self::applyColorIdentityFilter($oracleQuery, $deck);
        }
        OracleNameSearch::applyMultiTableNameSegments($oracleQuery, $parsed['normalized_name_segments']);

        // Push every token, `set:` / `cn:` among them, down to phase 1 so the
        // 200-oracle prefilter only considers oracles that actually have a
        // matching printing. Without this, a token-only query like `cn:144`
        // returns the first 200 oracles in arbitrary order, and most don't
        // have a cn=144 printing, so phase 2's filter leaves a tiny, biased
        // result set.
        CardSearchFilters::apply($oracleQuery, CardSearchFilters::of($parsed), 'oracle_cards.id');

        if ($companionProfile !== null) {
            $oracleQuery->with('faces:oracle_card_id,face_index,type_line,mana_cost,oracle_text');
        }

        // Order phase 1 deterministically so the 200-oracle slice is stable.
        // For name queries, this ranks exact > prefix > contains; for token-
        // only queries, it falls through to the alphabetical tiebreaker.
        OracleNameSearch::applyNameRanking($oracleQuery, $parsed['normalized_name_segments']);

        /** @var Collection<string, OracleCard> $oraclesById */
        $oraclesById = $oracleQuery
            ->limit(self::ORACLE_PREFILTER_LIMIT)
            ->get(['oracle_cards.id', 'oracle_cards.name', 'oracle_cards.searchable_name', 'oracle_cards.cmc', 'oracle_cards.color_identity'])
            ->keyBy('id');

        if ($oraclesById->isEmpty()) {
            return [];
        }

        // Per-oracle "matched by translated name" badge — only present
        // when the English searchable_name didn't already explain the
        // match. Attached to each printing below so the frontend can
        // render the foreign printed_name + flag without a separate
        // lookup. Empty when no name segments were provided (pure
        // set:/cn: query has nothing to match against translations).
        $matchedTranslations = OracleNameSearch::resolveMatchedTranslations(
            $oraclesById->mapWithKeys(fn (OracleCard $oc) => [$oc->id => (string) $oc->searchable_name])->all(),
            $parsed['normalized_name_segments'],
            Auth::user()?->locale->value,
        );

        // Phase 2: load printings for those oracle ids via the query builder
        // with explicit joins to `sets` and `artists`, bypassing Eloquent
        // hydration entirely. A 60-row result set means we'd otherwise be
        // building 60 DefaultCard models + their `set` and `artist` relations,
        // which dominates the request's PHP time once the SQL is fast. The
        // result mapping resolves name/cmc/color_identity from the phase-1
        // OracleCard map (still Eloquent — small, and faces are needed for
        // the companion-violation probe).
        $query = DB::table('default_cards')
            ->leftJoin('sets', 'sets.id', '=', 'default_cards.set_id')
            ->leftJoin('artists', 'artists.id', '=', 'default_cards.artist_id')
            ->whereIn('default_cards.oracle_id', $oraclesById->keys());

        if ($parsed['set_code']) {
            $query->where('sets.code', $parsed['set_code']);
        }

        if ($parsed['collector_number']) {
            FoldedSearch::whereEqualsIgnoringCase($query, 'default_cards.collector_number', $parsed['collector_number']);
        }
        CardSearchFilters::applyPrinting($query, $parsed['filters'], 'default_cards');

        // "Only printings available in my collection" — applied here, before
        // the LIMIT, so a narrowed search still returns a full page instead
        // of whatever survived an unfiltered page. Gated on the master
        // switch as well as the flag: the toggle is hidden while the switch
        // is off, so a request arriving anyway is not one to honour.
        if ($onlyAvailable && ($deck->user?->collection_integration_enabled ?? false)) {
            DeckCollectionStatusService::constrainToFreePrintings($query, $deck);
        }

        // Printings, so no translation branches — this query is rooted at
        // `default_cards`, which the translation tables do not key on. Same
        // tiers otherwise, so the two phases cannot disagree about which
        // oracle ranks higher for a multi-word query; each printing ranks by
        // its own flavor name besides, so the one found by it comes first.
        OracleNameSearch::applyNameRanking(
            $query,
            $parsed['normalized_name_segments'],
            'default_cards.searchable_name',
            'default_cards.name',
            withTranslations: false,
            flavorColumn: 'default_cards.searchable_flavor_name',
            rankColumn: OracleNameSearch::PRINTING_RANK,
        );

        $rows = $query
            ->limit(self::PRINTINGS_LIMIT)
            ->get([
                'default_cards.id',
                'default_cards.oracle_id',
                'default_cards.name as printing_name',
                'default_cards.card_image_0',
                'default_cards.card_image_1',
                'default_cards.collector_number',
                'default_cards.finishes',
                'sets.name as set_name',
                'sets.code as set_code',
                'sets.path as set_path',
                'artists.name as artist_name',
            ]);

        $ownedAmounts = CardStackService::ownedAmountsFor(Auth::user(), $rows->pluck('id')->all());

        return $rows
            ->map(function (object $row) use ($oraclesById, $companionProfile, $deck, $matchedTranslations, $ownedAmounts): array {
                $oracle = $oraclesById->get($row->oracle_id);

                return [
                    'oracle_id' => $row->oracle_id,
                    'name' => $oracle?->name ?? $row->printing_name,
                    'cmc' => (float) ($oracle?->cmc ?? 0),
                    'color_identity' => $oracle?->color_identity,
                    'violates_companion' => $companionProfile !== null
                        && $oracle !== null
                        && $companionProfile->failsAddingCard($deck, $oracle),
                    'printing' => [
                        'id' => $row->id,
                        'name' => $row->printing_name,
                        'card_image_0' => $row->card_image_0,
                        'card_image_1' => $row->card_image_1,
                        'artist' => $row->artist_name,
                        'cn' => $row->collector_number,
                        'finishes' => Finish::labelsFromMask((int) $row->finishes),
                        'set' => $row->set_code !== null ? [
                            'name' => $row->set_name,
                            'code' => $row->set_code,
                            'path' => $row->set_path,
                        ] : null,
                        'matched_translation' => $matchedTranslations[$row->oracle_id] ?? null,
                        'owned' => $ownedAmounts[$row->id] ?? null,
                    ],
                ];
            })
            ->all();
    }

    /**
     * Constrain the query to cards inside the deck's color identity.
     *
     * Only applies when the format enforces color identity (Commander,
     * Oathbreaker, Brawl, etc.). The identity comes from
     * {@see Deck::colorIdentity()} — the same accessor
     * {@see DeckValidator} judges against, so search cannot offer a card the
     * validator will then flag. Empty `color_identity` (colorless) is always
     * allowed — the regex `^[WUBRG]*$` matches the empty string.
     *
     * @param  Builder<OracleCard>  $query
     */
    private static function applyColorIdentityFilter(Builder $query, Deck $deck): void
    {
        $profile = $deck->format->rules();
        if (! $profile->enforcesColorIdentity()) {
            return;
        }

        // Hydrated once, here, because both reads below walk the command zone:
        // colorIdentity() when `colors` is empty, and the Rulebreaker lookup
        // always. The search endpoints resolve `$deck` straight from route-model
        // binding with nothing eager-loaded, so without this every keystroke
        // pays a query for the relation plus one per commander. `loadMissing` is
        // a no-op where a caller already loaded it — DecksController::show does.
        $deck->loadMissing('commanders.oracleCard');

        $colors = $deck->colorIdentity();
        // Whitelist to WUBRG to defeat any injection; `colors` is already
        // enum-like in the app but this is the regex character class.
        $safeColors = preg_replace('/[^WUBRG]/', '', $colors) ?? '';

        // A Rulebreaker commander relaxes the identity for some class of card,
        // and search has to relax with it — otherwise the deck is told a card
        // is legal by the validator while the picker refuses to offer it, which
        // is the same drift {@see Deck::colorIdentity()} was made to close, just
        // in the other direction.
        $rulebreaker = RulebreakerRegistry::forDeck($deck);

        $query->where(function (Builder $q) use ($safeColors, $rulebreaker, $deck, $colors): void {
            $q->whereNull('color_identity')
                ->orWhere('color_identity', '');

            // Only add the regex branch when the deck actually has colors.
            // For colorless decks the NULL / empty checks above are enough,
            // and an empty character class (`[]`) is invalid regex anyway.
            if ($safeColors !== '') {
                $q->orWhereRaw('color_identity ~ ?', ['^['.$safeColors.']*$']);
            }

            $rulebreaker?->applyExemptionsTo($q, $deck, $colors);
        });
    }
}
