<?php

namespace App\Http\Controllers\Decks;

use App\Companions\CompanionRegistry;
use App\Enums\CardFormat;
use App\Enums\ContainerType;
use App\Enums\ContainerVisibility;
use App\Enums\DeckCardRole;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Enums\Scryfall\ScryfallCardLayout;
use App\Enums\Scryfall\ScryfallRelatedComponent;
use App\Formats\FormatProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Decks\AddAllToCollectionRequest;
use App\Http\Requests\Decks\BulkClaimRequest;
use App\Http\Requests\Decks\BuyUnclaimedCardsRequest;
use App\Http\Requests\Decks\DeckCreationRules;
use App\Http\Requests\Decks\DeckQrSvgRequest;
use App\Http\Requests\Decks\DeleteDeckRequest;
use App\Http\Requests\Decks\DuplicateDeckRequest;
use App\Http\Requests\Decks\EditDeckRequest;
use App\Http\Requests\Decks\GenerateDeckQrRequest;
use App\Http\Requests\Decks\ModifyDeckCardRequest;
use App\Http\Requests\Decks\SetDeckBracketRequest;
use App\Http\Requests\Decks\SetDeckCollectionModeRequest;
use App\Http\Requests\Decks\SetDeckHeroImageRequest;
use App\Http\Requests\Decks\SetDeckRulebreakerColorRequest;
use App\Http\Requests\Decks\SetDeckStateRequest;
use App\Http\Requests\Decks\SetDeckVisibilityRequest;
use App\Http\Requests\Decks\ShowDeckRequest;
use App\Http\Requests\Decks\UnclaimedCardsRequest;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\DefaultCard;
use App\Models\DefaultCardRelation;
use App\Models\OracleCard;
use App\Models\Set;
use App\Rulebreakers\RulebreakerRegistry;
use App\Rules\CommandZonePick;
use App\Rules\DifferentCard;
use App\Services\BracketSuggestionService;
use App\Services\CardStackClaimService;
use App\Services\CardStackService;
use App\Services\CommandZoneService;
use App\Services\DeckAlertService;
use App\Services\DeckBulkAddCollectionService;
use App\Services\DeckCardCopiesService;
use App\Services\DeckCollectionModeService;
use App\Services\DeckCollectionStatusService;
use App\Services\DeckDuplicateService;
use App\Services\DeckFinalizeService;
use App\Services\DeckService;
use App\Services\DeckValidator;
use App\Services\DeckWorthService;
use App\Services\QrCodeService;
use App\Services\StatsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DecksController extends Controller
{
    /**
     * Display the user decks page (active decks only).
     *
     * Archived decks live on a separate `/decks/archived` page so they
     * don't clutter the main list. Also ships a `hasArchived` flag so the
     * page can decide whether to render the "Archived decks" link.
     */
    public function list(Request $request): Response
    {
        $userId = $request->user()->id;

        return Inertia::render('Decks/DecksPage', [
            'decksByFormat' => $this->groupedDecksForUser(
                $request,
                fn ($query) => $query->where('state', '!=', DeckState::Archived->value),
            ),
            'hasArchived' => Deck::query()
                ->where('user_id', $userId)
                ->where('state', DeckState::Archived->value)
                ->exists(),
            'stats' => StatsService::forUserDecks($request->user()),
            'deckAlerts' => DeckAlertService::forUser($request->user()),
        ]);
    }

    /**
     * Display the archived-decks page.
     *
     * Same format-folder layout as the main list, but scoped to archived
     * decks only — keeps the active list clean while still letting users
     * browse / restore archived decks with the familiar UI.
     */
    public function archived(Request $request): Response
    {
        return Inertia::render('Decks/ArchivedDecksPage', [
            'decksByFormat' => $this->groupedDecksForUser(
                $request,
                fn ($query) => $query->where('state', DeckState::Archived->value),
            ),
        ]);
    }

    /**
     * Build the format-grouped deck-row payload for the deck list pages.
     *
     * Shared by `list()` (active decks) and `archived()` (archived decks);
     * the caller passes a state filter so we don't duplicate the loading +
     * worth-aggregation pipeline.
     *
     * Post-consolidation, every card in the deck (mainboard, sideboard,
     * command zone, companion) lives in `deck_cards`. `card_count` is
     * shipped as a `{ main, companion, side }` object so the badge can
     * render "main + companion / side" instead of one opaque total;
     * `total_worth` aggregates the same rows (excluding maybeboard).
     *
     * @param  callable(Builder): Builder  $stateFilter
     * @return Collection<string, Collection<int, array<string, mixed>>>
     */
    private function groupedDecksForUser(Request $request, callable $stateFilter): Collection
    {
        // Three subqueries instead of one withSum: the badge wants the
        // counts split by zone (main + companion / side). Mainboard
        // bundles `main` and `command` together so the legal-deck total
        // (e.g. 100 = 99 + commander) shows on the badge. Maybeboard is
        // intentionally excluded — it's a scratch pile, not part of the
        // deck.
        $zoneSum = fn (array $zones) => DB::table('deck_cards')
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('deck_cards.deck_id', 'decks.id')
            ->whereIn('deck_cards.zone', $zones);

        $query = Deck::query()
            ->where('user_id', $request->user()->id)
            ->addSelect([
                'main_count' => $zoneSum([DeckZone::Main->value, DeckZone::Command->value]),
                'companion_count' => $zoneSum([DeckZone::Companion->value]),
                'side_count' => $zoneSum([DeckZone::Side->value]),
                'last_card_update' => DB::table('deck_cards')
                    ->selectRaw('MAX(deck_cards.updated_at)')
                    ->whereColumn('deck_cards.deck_id', 'decks.id'),
                'has_companion_count' => DB::table('deck_cards')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('deck_cards.deck_id', 'decks.id')
                    ->where('deck_cards.role', DeckCardRole::Companion->value),
            ]);

        $decks = $stateFilter($query)
            ->get()
            ->each(function (Deck $deck) {
                $deck->card_count = [
                    'main' => (int) $deck->main_count,
                    'companion' => (int) $deck->companion_count,
                    'side' => (int) $deck->side_count,
                ];
                $deck->last_activity = max(array_filter([
                    $deck->updated_at,
                    $deck->last_card_update,
                ]));
            })
            ->sortByDesc('last_activity');

        // Per-deck total worth in the user's currency. Single aggregate
        // delegated to DeckWorthService so the proxy-clamp formula stays
        // in lockstep with the deck-show and stats-header totals.
        $worthByDeck = DeckWorthService::perDeckTotals(
            $request->user(),
            $decks->pluck('id')->all(),
        );

        return $decks
            ->groupBy(fn (Deck $deck) => $deck->format->value)
            ->sortKeys()
            ->map(fn ($formatDecks) => $formatDecks->map(fn (Deck $deck) => [
                'id' => $deck->id,
                'name' => $deck->name,
                'state' => $deck->state->value,
                'visibility' => $deck->visibility->value,
                'colors' => $deck->colors,
                'bracket' => $deck->bracket,
                'card_count' => $deck->card_count,
                'total_worth' => round((float) ($worthByDeck[$deck->id] ?? 0), 2),
                'last_activity' => $deck->last_activity,
                // Non-destructive flags: the delete-confirm modal uses these
                // to decide whether to prompt (deck has content worth losing)
                // or delete immediately (deck is effectively empty).
                'has_description' => $deck->description !== null && $deck->description !== '',
                'has_image' => $deck->default_card_id !== null,
                'has_companion' => (int) $deck->has_companion_count > 0,
            ])->values());
    }

    /**
     * Validate and store a newly created deck.
     *
     * Wraps validation in a precognitive block so the frontend can perform
     * real-time field validation without triggering the actual store.
     * Command zone cards are validated structurally here (exists in oracle_cards),
     * domain validation (legal commander, valid pairing) is handled by DeckService.
     */
    public function store(Request $request): RedirectResponse
    {
        precognitive(function () use ($request) {
            $request->validate(DeckCreationRules::for(
                CardFormat::tryFrom((string) $request->input('format', '')),
            ));
        });

        $deck = DeckService::createDeck($request->user(), $request->only([
            'format', 'deck_name', 'deck_description', 'bracket',
            'commander_id', 'companion_id', 'signature_spell_id', 'partner_signature_spell_id', 'command_zone_printings',
        ]));

        $request->session()->flash('message', __('decks.deck_created', ['name' => $deck->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Copy a deck into a new deck of the request user's and open it
     * ({@see DeckDuplicateService}). The owner may copy their own deck, any
     * signed-in user a public one ({@see DuplicateDeckRequest}).
     */
    public function duplicate(DuplicateDeckRequest $request, Deck $deck): RedirectResponse
    {
        $copy = DeckDuplicateService::duplicate($deck, $request->user());

        $request->session()->flash('message', __('decks.deck_duplicated', ['name' => $copy->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $copy));
    }

    /**
     * Display a single deck with all its data.
     *
     * Loads commanders (with default card image), deck cards (with default card),
     * and categories. Computes card count and last-activity timestamp the same way
     * the list does.
     */
    public function show(ShowDeckRequest $request, Deck $deck): Response
    {
        // Post-consolidation, command-zone + companion live in `deck_cards`.
        // The eager-load chain therefore folds into a single `deckCards.*`
        // path; the prior split between `commanders.*` / `companion.*`
        // and the now-removed `companionDefaultCard` is gone.
        $deck->load([
            'defaultCard:id,name,art_crop,artist_id,set_id',
            'defaultCard.set:id,name,code,path',
            'defaultCard.artist:id,name',
            'deckCards.oracleCard',
            'deckCards.oracleCard.faces:oracle_card_id,face_index,type_line,mana_cost,oracle_text,power,toughness,loyalty',
            'deckCards.oracleCard.legalities' => fn ($q) => $q->where('format', $deck->format->value),
            'deckCards.defaultCard:id,name,flavor_name,card_image_0,card_image_1,collector_number,set_id,oracle_id',
            'deckCards.defaultCard.set:id,name,code,path',
            // DeckValidator documents that it performs no queries of its own,
            // which only holds if the command zone arrives hydrated. It reads
            // these to resolve a Rulebreaker commander and, when `colors` is
            // empty, to derive the deck's identity — both of which would
            // otherwise lazy-load the relation plus one query per commander on
            // every deck view.
            'commanders.oracleCard',
            'categories',
        ]);

        $violations = DeckValidator::validate($deck);
        $illegalDeckCardIds = DeckValidator::illegalDeckCardIds($violations);

        // What the Rulebreaker popover needs: whether this deck is led by one,
        // whether it asks the pilot to nominate a colour, and what is nominated
        // now. Null for the overwhelming majority of decks, which is what the
        // frontend switches on — it never matches on commander names.
        $rulebreakerRow = RulebreakerRegistry::commanderRowFor($deck);
        $rulebreakerProfile = RulebreakerRegistry::forDeck($deck);
        $rulebreaker = $rulebreakerRow === null ? null : [
            'name' => $rulebreakerRow->oracleCard?->name,
            // False while a card is known but its rule is not modelled yet —
            // the set is not out, so the UI names the card without claiming to
            // enforce it. See RulebreakerRegistry.
            'enforced' => $rulebreakerProfile !== null,
            'messageKey' => $rulebreakerProfile?->messageKey(),
            'requiresColorChoice' => (bool) $rulebreakerProfile?->requiresColorChoice(),
            // Only surfaced when the CURRENT commander asks for a choice. The
            // column survives a commander swap by design — swapping back
            // restores the pick — but showing "Red" on a Seluma deck would
            // claim a widening that is not in effect, with no picker to
            // correct it.
            'color' => $rulebreakerProfile?->requiresColorChoice() === true
                ? $deck->rulebreaker_color
                : null,
            'deckIdentity' => $deck->colorIdentity(),
        ];

        $profile = $deck->format->rules();
        $allowsCompanion = $profile->allowsCompanion();
        $rosterOracles = $allowsCompanion ? CompanionRegistry::all() : collect();
        $rosterDefaults = $rosterOracles->isEmpty()
            ? collect()
            : DB::table('default_cards')
                ->join('sets', 'sets.id', '=', 'default_cards.set_id')
                ->whereIn('default_cards.oracle_id', $rosterOracles->pluck('id'))
                ->orderByRaw(Set::newestFirst())
                ->get(['default_cards.id', 'default_cards.oracle_id', 'default_cards.card_image_0', 'default_cards.card_image_1'])
                ->groupBy('oracle_id')
                ->map(fn ($group) => $group->first());

        $companionRoster = $rosterOracles->map(fn (OracleCard $oracle) => [
            'oracle_card_id' => $oracle->id,
            'name' => $oracle->name,
            'color_identity' => $oracle->color_identity,
            'cmc' => $oracle->cmc,
            'mana_cost' => $oracle->faces->sortBy('face_index')->pluck('mana_cost')->values()->all(),
            'default_card' => [
                'id' => $rosterDefaults[$oracle->id]->id ?? null,
                'card_image_0' => $rosterDefaults[$oracle->id]->card_image_0 ?? null,
                'card_image_1' => $rosterDefaults[$oracle->id]->card_image_1 ?? null,
            ],
        ])->values();

        // `firstWhere` does loose equality, but PHP enum cases never
        // loose-compare equal to their backing string value — so we
        // compare against the enum case itself, not `->value`.
        // The full `$companion` array is built later, after the
        // collection-integration statuses have been resolved, so the
        // claim badge can be folded in alongside the rest of the shape.
        $companionRow = $deck->deckCards->firstWhere('role', DeckCardRole::Companion);

        // Collection-integration mode + per-card status. Owners only —
        // viewers never see collection state for someone else's deck.
        //
        // Which per-row badge ships depends first on the deck's *state*,
        // not its mode. A planned deck is being assembled, so every row
        // carries collection *availability* ("can I cover this slot?")
        // whatever tracking mode it sits in. A finished or archived deck
        // is about coverage of the physical build, so the mode badges
        // take over: mode C ships the five-way explicit status, mode B
        // the deckbox counts, mode A stays silent. The maybeboard holds
        // no claims and is no part of the build, so its rows carry
        // availability in every state and mode. A row only ever appears
        // in one of the three maps.
        $collectionMode = DeckCollectionStatusService::MODE_A;
        $collectionBadgeMode = DeckCollectionStatusService::MODE_A;
        $collectionStatuses = [];
        $collectionImplicitStatuses = [];
        $collectionAvailability = [];
        $claimedStacks = [];
        $collectionModeContext = null;
        $containers = collect();
        $hasUnclaimedCards = false;
        if ($request->user()?->id === $deck->user_id) {
            $collectionMode = DeckCollectionStatusService::effectiveMode($request->user(), $deck);
            if ($deck->state === DeckState::Planned) {
                // Availability ignores `collection_mode` but still obeys
                // the user-level master switch — while that is off, no
                // collection-derived UI renders anywhere in the app.
                if ($request->user()->collection_integration_enabled) {
                    $collectionAvailability = DeckCollectionStatusService::availabilityForDeck($deck);
                }
            } else {
                if ($request->user()->collection_integration_enabled) {
                    $collectionAvailability = DeckCollectionStatusService::availabilityForDeck($deck, maybeboardOnly: true);
                }
                if ($collectionMode === DeckCollectionStatusService::MODE_C) {
                    $collectionStatuses = DeckCollectionStatusService::statusForDeck($deck);
                } elseif ($collectionMode === DeckCollectionStatusService::MODE_B && $deck->container_id !== null) {
                    // Mode B's per-row "in this deckbox / elsewhere" partition
                    // needs `decks.container_id` as the anchor. Without one,
                    // the deck still resolves to mode B (so the planned→built
                    // wizard fires correctly — that's where the user picks a
                    // container), but per-card badges stay silent until an
                    // anchor exists.
                    $collectionImplicitStatuses = DeckCollectionStatusService::implicitStatusForDeck($deck);
                }
            }

            // Badge presents the user's explicitly chosen mode — no
            // longer downgraded to A when mode B has no container_id,
            // since the user actively picked B and the badge should
            // reflect their choice.
            $collectionBadgeMode = $collectionMode;

            // The stacks claimed for each card, for the card menu's
            // "Unclaim". Any state and mode — a planned deck can still hold
            // claims — but, like every collection-derived UI, only while the
            // master switch is on.
            if ($request->user()->collection_integration_enabled) {
                $claimedStacks = CardStackClaimService::claimedStacksForDeck($deck);
            }

            // Context for the collection-mode badge popover: just the
            // master switch flag. When off, the parent hides the badge
            // entirely (no popover trigger surface).
            $collectionModeContext = [
                'master_switch_enabled' => (bool) $request->user()->collection_integration_enabled,
            ];

            // Container picker options for the owner-only "Add all to
            // collection" modal — same shape as the finalize wizard ships
            // (deckboxes pinned to the top via `is_deckbox`).
            $containers = $request->user()->containers()
                ->orderBy('sort_order')
                ->get(['id', 'name', 'type'])
                ->map(fn (Container $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'type' => $c->type->value,
                    'is_deckbox' => $c->type === ContainerType::Deckbox,
                ])
                ->sortByDesc('is_deckbox')
                ->values();

            // Gate for the "Unclaimed cards" entry in DeckActionsMenu —
            // visible only when coverage is incomplete in modes B/C.
            if ($collectionMode === DeckCollectionStatusService::MODE_B
                || $collectionMode === DeckCollectionStatusService::MODE_C) {
                $hasUnclaimedCards = $this->collectUnclaimedRows($deck, $collectionMode)->isNotEmpty();
            }
        }

        // Finish, language and proxy of every card's copies, for the deck
        // page's markers: claimed copies as their stacks have them, the
        // rest as the deck plans them (DeckCardCopiesService). Claims show
        // under the same gate as `claimed_stacks` — owner, master switch
        // on; anyone else sees every copy as planned.
        $copies = DeckCardCopiesService::groupsFor(
            $deck->deckCards,
            $request->user()?->id === $deck->user_id && (bool) $request->user()?->collection_integration_enabled,
        );

        // Build the `$companion` shape now that collection statuses are
        // available — the claim badge looks up by `deck_card_id`, so it
        // depends on `$collectionStatuses` / `$collectionImplicitStatuses`
        // having been populated above.
        $companion = null;
        if ($companionRow !== null && $companionRow->oracleCard !== null) {
            $companionOracle = $companionRow->oracleCard;
            $companionDefault = $companionRow->defaultCard
                ?? $rosterDefaults[$companionOracle->id]
                ?? null;

            $companion = [
                // `deck_card_id` is new: powers the unified hero-image
                // endpoint from the companion-actions menu.
                'deck_card_id' => $companionRow->id,
                'oracle_card_id' => $companionOracle->id,
                'name' => $companionOracle->name,
                'color_identity' => $companionOracle->color_identity,
                'produced_mana' => $companionOracle->produced_mana ? str_split($companionOracle->produced_mana) : null,
                'mana_source' => $companionOracle->manaSource(),
                'cmc' => $companionOracle->cmc,
                'type_line' => $companionOracle->faces->firstWhere('face_index', 0)?->type_line ?? '',
                'mana_cost' => $companionOracle->faces->sortBy('face_index')->pluck('mana_cost')->values()->all(),
                'collection_status' => $collectionStatuses[$companionRow->id] ?? null,
                'collection_implicit_status' => $collectionImplicitStatuses[$companionRow->id] ?? null,
                'collection_availability' => $collectionAvailability[$companionRow->id] ?? null,
                'copies' => $copies[$companionRow->id] ?? [],
                'default_card' => [
                    'id' => $companionDefault->id ?? null,
                    'flavor_name' => $companionDefault->flavor_name ?? null,
                    'card_image_0' => $companionDefault->card_image_0 ?? null,
                    'card_image_1' => $companionDefault->card_image_1 ?? null,
                    'collector_number' => $companionDefault->collector_number ?? null,
                    'set' => isset($companionDefault->set) ? [
                        'name' => $companionDefault->set->name,
                        'code' => $companionDefault->set->code,
                        'path' => $companionDefault->set->path,
                    ] : null,
                ],
            ];
        }

        $cardCount = $this->cardCountFor($deck);
        $cardCountTotal = $cardCount['main'] + $cardCount['companion'] + $cardCount['side'];
        $lastActivity = max(array_filter([
            $deck->updated_at?->toIso8601String(),
            $deck->deckCards->max('updated_at')?->toIso8601String(),
        ]));

        // Total deck worth in the request user's currency (or the
        // locale default when a guest views a public deck). Delegated
        // to DeckWorthService so the proxy-clamp formula stays in
        // lockstep with the deck-list rows and stats-header totals.
        $totalWorth = DeckWorthService::totalForDeck($request->user(), $deck);

        // Command-zone deck_cards in the command zone's order
        // ({@see DeckCardRole::commandZoneOrder()}): the primary commander
        // first, each Oathbreaker beside its own signature spell.
        // `is_partner` retains the legacy meaning ("any non-primary
        // command-zone slot") so the frontend's existing commander block
        // doesn't have to learn the role taxonomy.
        $commanderRows = $deck->deckCards
            ->where('zone', DeckZone::Command)
            ->sortBy(fn (DeckCard $dc): int => $dc->role?->commandZoneOrder() ?? 9)
            ->values();
        $commanders = $commanderRows->map(function (DeckCard $dc) use ($illegalDeckCardIds, $collectionStatuses, $collectionImplicitStatuses, $collectionAvailability, $copies) {
            $oracle = $dc->oracleCard;
            $printing = $dc->defaultCard;

            return [
                // `deck_card_id` is new: the unified hero-image endpoint
                // takes a deck_card id, so the frontend menu needs the
                // command-zone row's id alongside the oracle-level fields
                // it already consumed.
                'deck_card_id' => $dc->id,
                'oracle_card_id' => $oracle->id,
                'name' => $oracle->name,
                'color_identity' => $oracle->color_identity,
                'produced_mana' => $oracle->produced_mana ? str_split($oracle->produced_mana) : null,
                'mana_source' => $oracle->manaSource(),
                'cmc' => $oracle->cmc,
                'type_line' => $oracle->faces->firstWhere('face_index', 0)?->type_line ?? '',
                'mana_cost' => $oracle->faces->sortBy('face_index')->pluck('mana_cost')->values()->all(),
                'is_split' => $oracle->layout === ScryfallCardLayout::Split,
                'is_partner' => $dc->role !== DeckCardRole::Commander,
                // True when this command-zone row appears in any per-card
                // violation — today that's the banned-as-commander overlay
                // surfacing through the rule-0 escape hatch.
                'is_illegal' => isset($illegalDeckCardIds[$dc->id]),
                // Same per-row collection-integration statuses we ship
                // for mainboard rows — the finalize wizard, bulk-add and
                // per-card picker can all attach pivots to command-zone
                // and companion deck_cards post-consolidation, so the
                // badges have to track them.
                'collection_status' => $collectionStatuses[$dc->id] ?? null,
                'collection_implicit_status' => $collectionImplicitStatuses[$dc->id] ?? null,
                'collection_availability' => $collectionAvailability[$dc->id] ?? null,
                'copies' => $copies[$dc->id] ?? [],
                'default_card' => [
                    'id' => $printing?->id,
                    'flavor_name' => $printing?->flavor_name,
                    'card_image_0' => $printing?->card_image_0,
                    'card_image_1' => $printing?->card_image_1,
                    'collector_number' => $printing?->collector_number,
                    'set' => $printing?->set !== null ? [
                        'name' => $printing->set->name,
                        'code' => $printing->set->code,
                        'path' => $printing->set->path,
                    ] : null,
                ],
            ];
        })->values();

        // `cards` only carries the non-special rows (mainboard / sideboard
        // / maybeboard). Command-zone + companion get their own props so
        // the frontend's existing per-section rendering stays unchanged.
        $cards = $deck->deckCards
            ->whereNotIn('zone', [DeckZone::Command, DeckZone::Companion])
            ->map(fn (DeckCard $dc) => [
                'id' => $dc->id,
                'oracle_card_id' => $dc->oracle_card_id,
                'name' => $dc->oracleCard->name,
                'color_identity' => $dc->oracleCard->color_identity,
                'produced_mana' => $dc->oracleCard->produced_mana ? str_split($dc->oracleCard->produced_mana) : null,
                'fetch_pattern' => $dc->oracleCard->fetch_pattern,
                'land_search_pattern' => $dc->oracleCard->land_search_pattern,
                'cmc' => $dc->oracleCard->cmc,
                'type_line' => $dc->oracleCard->faces->firstWhere('face_index', 0)?->type_line ?? '',
                'mana_cost' => $dc->oracleCard->faces->sortBy('face_index')->pluck('mana_cost')->values()->all(),
                'is_basic_land' => in_array($dc->oracleCard->name, FormatProfile::BASIC_LANDS, true),
                'is_mdfc_land' => $dc->oracleCard->isModalLand(),
                'is_split' => $dc->oracleCard->layout === ScryfallCardLayout::Split,
                'mana_source' => $dc->oracleCard->manaSource(),
                'is_unlimited' => $dc->oracleCard->hasUnlimitedCopiesRule(),
                'copy_limit' => $profile->ownCopyLimit($dc->oracleCard, $dc->oracleCard->legalities->first()?->legality),
                'is_illegal' => isset($illegalDeckCardIds[$dc->id]),
                'is_game_changer' => (bool) $dc->oracleCard->game_changer,
                'is_fast_mana' => $dc->oracleCard->isPermanentFastMana(),
                'is_mld' => (bool) $dc->oracleCard->mld,
                'zone' => $dc->zone->value,
                'quantity' => $dc->quantity,
                'category_id' => $dc->category_id,
                'collection_status' => $collectionStatuses[$dc->id] ?? null,
                'collection_implicit_status' => $collectionImplicitStatuses[$dc->id] ?? null,
                'collection_availability' => $collectionAvailability[$dc->id] ?? null,
                'claimed_stacks' => $claimedStacks[$dc->id] ?? [],
                'copies' => $copies[$dc->id] ?? [],
                'default_card' => [
                    'id' => $dc->defaultCard?->id,
                    'name' => $dc->defaultCard?->name,
                    'flavor_name' => $dc->defaultCard?->flavor_name,
                    'card_image_0' => $dc->defaultCard?->card_image_0,
                    'card_image_1' => $dc->defaultCard?->card_image_1,
                    'collector_number' => $dc->defaultCard?->collector_number,
                    'set' => $dc->defaultCard?->set ? [
                        'name' => $dc->defaultCard->set->name,
                        'code' => $dc->defaultCard->set->code,
                        'path' => $dc->defaultCard->set->path,
                    ] : null,
                ],
            ])->values();

        $categories = $deck->categories->sortBy('name')->map(fn (DeckCategory $cat) => [
            'id' => $cat->id,
            'name' => $cat->name,
        ])->values();

        // Hero image fallback: in commander-like formats, decks frequently
        // don't have an explicit `default_card_id` set — pick the primary
        // commander's printing so the banner shows the commander's art by
        // default rather than rendering a blank header. Loaded inline so
        // the result carries art_crop / set / artist, which the eager-load
        // chain on deckCards omits.
        $heroCard = $deck->defaultCard;
        if ($heroCard === null && $profile->requiresCommander()) {
            $primaryCommander = $commanderRows->firstWhere('role', DeckCardRole::Commander);
            if ($primaryCommander !== null && $primaryCommander->default_card_id !== null) {
                $heroCard = DefaultCard::query()
                    ->with(['set:id,name,code,path', 'artist:id,name'])
                    ->find(
                        $primaryCommander->default_card_id,
                        ['id', 'name', 'art_crop', 'artist_id', 'set_id']
                    );
            }
        }

        // Tokens (and other `all_parts` printing edges) for every card
        // in the deck — commanders, companion, deck cards. Captured at
        // the printing layer so a deck running MM2 Bitterblossom shows
        // the matching MM2 Faerie Rogue token, not a random reprint.
        // Deduped on the related printing id so the same token only
        // appears once even if multiple deck cards reference it.
        // Single source: every card in the deck (mainboard, sideboard,
        // command zone, companion) lives in `deck_cards` and has a
        // `default_card_id`, so one pluck covers them all. The maybeboard
        // is no part of the deck and makes no tokens.
        $sourceDefaultCardIds = $deck->deckCards
            ->filter(fn (DeckCard $dc): bool => $dc->zone->isPartOfTheDeck())
            ->pluck('default_card_id')
            ->filter()
            ->unique()
            ->values();

        // Group by token printing id; ship the source `default_card_id`s
        // alongside each token so the panel can render a "Needed for: …"
        // tooltip without an extra eager-load — names get resolved
        // client-side from props the deck page already holds.
        // Owned counts for the token printings, resolved in one query before
        // the grouping below so the per-token closure doesn't issue one each.
        $tokenPrintingIds = DefaultCardRelation::query()
            ->where('component', ScryfallRelatedComponent::Token->value)
            ->whereIn('source_default_card_id', $sourceDefaultCardIds)
            ->pluck('related_default_card_id')
            ->unique()
            ->values()
            ->all();
        $tokenOwnedAmounts = CardStackService::ownedAmountsFor($request->user(), $tokenPrintingIds);

        $tokens = DefaultCardRelation::query()
            ->where('component', ScryfallRelatedComponent::Token->value)
            ->whereIn('source_default_card_id', $sourceDefaultCardIds)
            ->with([
                'relatedCard:id,oracle_id,name,card_image_0,card_image_1,collector_number,finishes,artist_id,set_id',
                'relatedCard.oracle:id,color_identity',
                'relatedCard.set:id,name,code,path',
                'relatedCard.artist:id,name',
            ])
            ->get()
            ->groupBy(fn (DefaultCardRelation $rel) => $rel->relatedCard->id)
            ->map(function ($group) use ($tokenOwnedAmounts) {
                $token = $group->first()->relatedCard;

                return [
                    'id' => $token->id,
                    'name' => $token->name,
                    'card_image_0' => $token->card_image_0,
                    'card_image_1' => $token->card_image_1,
                    'artist' => $token->artist?->name,
                    'cn' => $token->collector_number,
                    'finishes' => Finish::labelsFromMask($token->finishes),
                    'color_identity' => $token->oracle?->color_identity,
                    'set' => $token->set ? [
                        'name' => $token->set->name,
                        'code' => $token->set->code,
                        'path' => $token->set->path,
                    ] : null,
                    'source_default_card_ids' => $group
                        ->pluck('source_default_card_id')
                        ->unique()
                        ->values()
                        ->all(),
                    'owned' => $tokenOwnedAmounts[$token->id] ?? null,
                ];
            })
            ->values();

        $response = Inertia::render('Deck/DeckPage', [
            'isOwner' => $request->user()?->id === $deck->user_id,
            'deck' => [
                'id' => $deck->id,
                'name' => $deck->name,
                'description' => $deck->description,
                'format' => $deck->format->value,
                'state' => $deck->state->value,
                'visibility' => $deck->visibility->value,
                'colors' => $deck->colors,
                'bracket' => $deck->bracket,
                // The bracket picker's hint, for the owner of a deck with
                // brackets only — see {@see BracketSuggestionService}.
                'suggested_bracket' => $request->user()?->id === $deck->user_id && $profile->usesGameChangerList()
                    ? BracketSuggestionService::suggest($deck)
                    : null,
                'card_count' => $cardCount,
                'total_worth' => $totalWorth,
                'max_sideboard_size' => $profile->maxSideboardSize(),
                'max_copies' => $profile->maxCopies(),
                'is_singleton' => $profile->maxCopies() === 1,
                'enforces_color_identity' => $profile->enforcesColorIdentity(),
                'allows_companion' => $allowsCompanion,
                'requires_commander' => $profile->requiresCommander(),
                'banned_as_companion' => $profile->bannedAsCompanion(),
                'uses_game_changer_list' => $profile->usesGameChangerList(),
                'last_activity' => $lastActivity,
                'hero_card' => $heroCard ? [
                    'id' => $heroCard->id,
                    'name' => $heroCard->name,
                    'art_crop' => $heroCard->art_crop,
                    'artist' => $heroCard->artist?->name,
                    'set' => $heroCard->set ? [
                        'name' => $heroCard->set->name,
                        'code' => $heroCard->set->code,
                        'path' => $heroCard->set->path,
                    ] : null,
                ] : null,
            ],
            'commanders' => $commanders,
            'companion' => $companion,
            'companionRoster' => $companionRoster,
            'cards' => $cards,
            'categories' => $categories,
            'categoryNameMax' => DeckCategory::NAME_MAX,
            'violations' => $violations,
            'rulebreaker' => $rulebreaker,
            'collectionMode' => $collectionMode,
            'collectionBadgeMode' => $collectionBadgeMode,
            'collectionModeContext' => $collectionModeContext,
            'hasUnclaimedCards' => $hasUnclaimedCards,
            'containers' => $containers,
            'tokens' => $tokens,
            // What the nightly Scryfall update changed under the deck — owner only.
            'alerts' => $request->user()?->id === $deck->user_id ? DeckAlertService::forDeck($deck) : [],
        ]);

        // Per-page OpenGraph metadata for public decks. Scrapers don't
        // execute JS and can only fetch publicly-reachable URLs, so we
        // only override the static defaults when visibility is Public.
        // Private decks fall back to the site-wide title/description in
        // app.blade.php. Prefer the user's own description when set —
        // OG previews allow ~200 chars, longer copy gets truncated by
        // the social platform anyway. Falls back to a synthesised
        // format/count line when the description is empty.
        if ($deck->visibility === ContainerVisibility::Public) {
            $userDescription = trim((string) $deck->description);
            if ($userDescription !== '') {
                $ogDescription = Str::limit(preg_replace('/\s+/', ' ', $userDescription), 200);
            } else {
                $format = ucfirst($deck->format->value);
                $ogDescription = "{$format} deck with {$cardCountTotal} cards on cantrip.me.";
            }
            $response->withViewData([
                'ogTitle' => "{$deck->name} – cantrip.me",
                'ogDescription' => $ogDescription,
            ]);
        }

        return $response;
    }

    /**
     * Render the BulkClaim page (route `/decks/{deck}/bulk-claim`).
     *
     * Owner-only AND gated to mode C via {@see BulkClaimRequest}. Each
     * deck_card row with open copies ({@see DeckCard::openCopies}) is
     * listed with that count as its `quantity` (`claimed` names the copies
     * stacks already cover) and partitioned into one of three sections:
     *
     *  - §1 `exact` — the user owns at least one eligible stack of the
     *    same `default_card_id` as the deck_card.
     *  - §2 `alt`   — the user owns at least one eligible stack of a
     *    different printing of the same oracle card. Picking one swaps
     *    `deck_cards.default_card_id` to the picked printing. Only while
     *    nothing is claimed: a partly claimed card keeps its printing.
     *  - §3 `missing` — the user owns no eligible stacks of any printing
     *    of this oracle card (the printings it may take).
     *
     * "Eligible stack" = owned by the user + no pivot row in
     * `deck_card_card_stack` + not living in another deck's deckbox
     * container (cross-deck poaching guard).
     */
    public function bulkClaim(BulkClaimRequest $request, Deck $deck): Response
    {
        $deck->load([
            'deckCards.cardStacks:id,amount',
            'deckCards.oracleCard:id,name',
            'deckCards.defaultCard:id,name,card_image_0,card_image_1,collector_number,set_id,oracle_id',
            'deckCards.defaultCard.set:id,name,code',
        ]);

        // Deck cards with copies left to claim — fully claimed rows hide
        // here (they're surfaced by the per-card status badges instead),
        // and the maybeboard, which holds no claims, never shows.
        $unclaimedDeckCards = $deck->deckCards->filter(
            fn (DeckCard $dc) => $dc->zone->isPartOfTheDeck() && $dc->openCopies() > 0
        )->values();

        $oracleIds = $unclaimedDeckCards->pluck('oracle_card_id')->unique()->values();
        if ($oracleIds->isEmpty()) {
            return Inertia::render('Deck/BulkClaim/BulkClaimCardsPage', [
                'deck' => [
                    'id' => $deck->id,
                    'name' => $deck->name,
                    'container_id' => $deck->container_id,
                ],
                'cards' => [],
                'containers' => $this->containerPickerOptions($request->user()),
            ]);
        }

        // Containers that act as another deck's deckbox, whatever their
        // type — used to skip stacks the other deck holds implicitly, even
        // though the pivot table doesn't bind them (the availability
        // badges' rule).
        $otherDecksDeckboxes = Deck::query()
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $deck->id)
            ->whereNotNull('container_id')
            ->pluck('container_id');

        // All eligible stacks of any printing of any oracle card in the
        // deck — one query, partitioned in PHP.
        $stacksQuery = CardStack::query()
            ->where('user_id', $request->user()->id)
            ->whereNotIn('id', DB::table('deck_card_card_stack')->select('card_stack_id'))
            ->whereHas('defaultCard', fn ($q) => $q->whereIn('oracle_id', $oracleIds))
            ->with([
                'container:id,name,type',
                'defaultCard:id,collector_number,set_id,oracle_id,card_image_0',
                'defaultCard.set:id,code',
            ]);
        if ($otherDecksDeckboxes->isNotEmpty()) {
            // SQL three-valued logic: `container_id NOT IN (...)` evaluates
            // to UNKNOWN (≠ TRUE) for rows with `container_id IS NULL`,
            // so a bare `whereNotIn` silently drops every unsorted stack.
            // Add an explicit OR-null branch to keep unsorted stacks in.
            $stacksQuery->where(function ($q) use ($otherDecksDeckboxes): void {
                $q->whereNull('container_id')
                    ->orWhereNotIn('container_id', $otherDecksDeckboxes);
            });
        }
        $stacks = $stacksQuery->get(['id', 'default_card_id', 'container_id', 'amount']);

        $stacksByOracle = $stacks->groupBy(fn (CardStack $s) => $s->defaultCard->oracle_id);

        $cards = $unclaimedDeckCards->map(function (DeckCard $dc) use ($stacksByOracle) {
            $matching = $stacksByOracle->get($dc->oracle_card_id, collect());

            $exactStacks = $matching
                ->filter(fn (CardStack $s) => $s->default_card_id === $dc->default_card_id)
                ->map(fn (CardStack $s) => $this->shapeExactStack($s))
                ->values();

            $claimed = (int) $dc->cardStacks->sum('amount');
            $altStacks = $claimed > 0 ? collect() : $matching
                ->reject(fn (CardStack $s) => $s->default_card_id === $dc->default_card_id)
                ->map(fn (CardStack $s) => $this->shapeAltStack($s))
                ->values();

            $section = match (true) {
                $exactStacks->isNotEmpty() => 'exact',
                $altStacks->isNotEmpty() => 'alt',
                default => 'missing',
            };

            return [
                'id' => $dc->id,
                'name' => $dc->oracleCard->name,
                'quantity' => $dc->openCopies(),
                'claimed' => $claimed,
                'set_code' => $dc->defaultCard?->set?->code,
                'collector_number' => $dc->defaultCard?->collector_number,
                'card_image_0' => $dc->defaultCard?->card_image_0,
                'section' => $section,
                'exact_stacks' => $exactStacks,
                'alt_stacks' => $altStacks,
            ];
        })->values();

        return Inertia::render('Deck/BulkClaim/BulkClaimCardsPage', [
            'deck' => [
                'id' => $deck->id,
                'name' => $deck->name,
                'container_id' => $deck->container_id,
            ],
            'cards' => $cards,
            'containers' => $this->containerPickerOptions($request->user()),
        ]);
    }

    /**
     * Persist the BulkClaim submission. Always routes through
     * {@see DeckFinalizeService::persistAssignments}; an empty body is
     * still a valid submit (user just opened the page, picked nothing,
     * clicked "Claim cards" — no-op).
     *
     * State is NOT touched here — state transitions are decoupled from
     * claim activity since PR 1. After persisting, redirects to the
     * UnclaimedCardStacks page so the user can immediately see what's
     * still missing and either mark "just bought" or download the CSV.
     */
    public function storeBulkClaim(BulkClaimRequest $request, Deck $deck): RedirectResponse
    {
        $validated = $request->validated();
        /** @var array<string, array<int, string>> $assignments */
        $assignments = $validated['assignments'] ?? [];
        /** @var array<string, bool> $buyNew */
        $buyNew = $validated['buy_new'] ?? [];
        $containerId = $validated['container_id'] ?? null;

        if ($assignments !== [] || array_filter($buyNew) !== [] || $containerId !== null) {
            DeckFinalizeService::persistAssignments($deck, $assignments, $buyNew, $containerId);
        }

        $request->session()->flash('message', __('decks.bulk_claim.flash', ['name' => $deck->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.unclaimed', $deck->id));
    }

    /**
     * Render the UnclaimedCardStacks page (route
     * `/decks/{deck}/unclaimed`). Lists every deck slot that isn't
     * covered yet:
     *
     *  - Mode B: a slot is uncovered when the card isn't in the deck's
     *    `container_id` deckbox. The page is read-only; the user is
     *    expected to physically buy / move cards into the deckbox.
     *  - Mode C: a slot is uncovered when the deck_card's pivot
     *    coverage is less than its quantity. The page surfaces a per-
     *    row "I just bought this" checkbox plus a master "I bought all
     *    of these" toggle that submits {@see buyUnclaimed} to mint
     *    fresh stacks and claim them.
     *
     * Both modes get a "Download CSV of unclaimed stacks" link
     * pointing at {@see exportUnclaimed}.
     */
    public function unclaimed(UnclaimedCardsRequest $request, Deck $deck): Response
    {
        $mode = DeckCollectionStatusService::effectiveMode($request->user(), $deck);
        $cards = $this->collectUnclaimedRows($deck, $mode);

        return Inertia::render('Deck/Unclaimed/UnclaimedCardStacksPage', [
            'deck' => [
                'id' => $deck->id,
                'name' => $deck->name,
                'container_id' => $deck->container_id,
            ],
            'mode' => $mode,
            'cards' => $cards->values(),
        ]);
    }

    /**
     * Persist the mode-C "just bought these" submission from the
     * UnclaimedCardStacks page. For each ticked deck_card, mints a
     * fresh stack of the row's outstanding `unclaimed` count and
     * attaches it via the pivot. The new stack lands in the deck's
     * `container_id` (if set) so bought cards are physically in the
     * deckbox.
     */
    public function buyUnclaimed(BuyUnclaimedCardsRequest $request, Deck $deck): RedirectResponse
    {
        $boughtIds = (array) $request->validated('bought');
        $buyNew = [];
        foreach ($boughtIds as $deckCardId) {
            $buyNew[$deckCardId] = true;
        }

        DeckFinalizeService::persistAssignments($deck, [], $buyNew, $deck->container_id);

        $request->session()->flash('message', __('decks.bulk_claim.flash', ['name' => $deck->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.unclaimed', $deck->id));
    }

    /**
     * Stream a CSV of the deck's unclaimed slots (one row per uncovered
     * slot). Columns: name, edition, collector_number, qty, scryfall id,
     * zone, role, and the planned finish, language and proxy flag of the
     * open copies. Triggered by the same-page "Download CSV" link on the
     * UnclaimedCardStacks page.
     */
    public function exportUnclaimed(UnclaimedCardsRequest $request, Deck $deck): StreamedResponse
    {
        $mode = DeckCollectionStatusService::effectiveMode($request->user(), $deck);
        $cards = $this->collectUnclaimedRows($deck, $mode);

        $filename = Str::slug($deck->name).'-unclaimed-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($cards): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['name', 'edition', 'collector_number', 'qty', 'scryfall_id', 'zone', 'role', 'finish', 'language', 'proxy']);
            foreach ($cards as $card) {
                fputcsv($handle, [
                    $card['name'],
                    $card['set_code'],
                    $card['collector_number'],
                    $card['unclaimed'],
                    $card['default_card_id'],
                    $card['zone'],
                    $card['role'] ?? '',
                    $card['finish'],
                    $card['language'],
                    $card['proxy'] ? 'true' : 'false',
                ]);
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Collect uncovered deck_card rows per mode. Mode B counts in-
     * deckbox coverage from `card_stacks.container_id`; mode C counts
     * pivot coverage from `deck_card_card_stack.amount` summed across
     * attached stacks.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function collectUnclaimedRows(Deck $deck, string $mode): Collection
    {
        // `loadMissing` instead of `load` is load-bearing here: when this
        // helper is called from `show()` to drive the `hasUnclaimedCards`
        // flag, the deck's `deckCards.defaultCard` relation has already
        // been eager-loaded with a richer column set (including
        // `card_image_0` / `card_image_1` / `name` that the card hover
        // preview reads). A bare `load()` would re-fetch with this
        // narrower subset and drop those columns, breaking the hover
        // preview in the text deck view.
        $deck->loadMissing([
            'deckCards.oracleCard:id,name',
            'deckCards.defaultCard:id,collector_number,set_id,oracle_id,card_image_0,flavor_name',
            'deckCards.defaultCard.set:id,code',
            'deckCards.cardStacks:id,amount',
        ]);

        // Per-row "the user owns at least one printing of this oracle
        // card" flag — drives the optional "View your copies" link that
        // points at the collection list filtered by card name.
        $allOracleIds = $deck->deckCards->pluck('oracle_card_id')->unique()->values();
        $ownedOracleIds = $allOracleIds->isEmpty() ? [] : array_flip(
            DB::table('card_stacks')
                ->join('default_cards', 'default_cards.id', '=', 'card_stacks.default_card_id')
                ->where('card_stacks.user_id', $deck->user_id)
                ->whereIn('default_cards.oracle_id', $allOracleIds)
                ->pluck('default_cards.oracle_id')
                ->unique()
                ->all()
        );

        $inDeckboxByPrinting = [];
        if ($mode === DeckCollectionStatusService::MODE_B && $deck->container_id !== null) {
            $inDeckboxByPrinting = DB::table('card_stacks')
                ->where('user_id', $deck->user_id)
                ->where('container_id', $deck->container_id)
                ->whereIn('default_card_id', $deck->deckCards->pluck('default_card_id')->unique()->values())
                ->selectRaw('default_card_id, SUM(amount) as total')
                ->groupBy('default_card_id')
                ->pluck('total', 'default_card_id')
                ->all();
        }

        return $deck->deckCards
            ->map(function (DeckCard $dc) use ($mode, $inDeckboxByPrinting, $ownedOracleIds): ?array {
                $needed = (int) $dc->quantity;
                if ($needed <= 0 || ! $dc->zone->isPartOfTheDeck()) {
                    return null;
                }

                $unclaimed = $mode === DeckCollectionStatusService::MODE_C
                    ? $dc->openCopies()
                    : max(0, $needed - (int) ($inDeckboxByPrinting[$dc->default_card_id] ?? 0));
                if ($unclaimed === 0) {
                    return null;
                }

                return [
                    'id' => $dc->id,
                    'name' => $dc->oracleCard?->name ?? '',
                    'set_code' => $dc->defaultCard?->set?->code,
                    'collector_number' => $dc->defaultCard?->collector_number,
                    'default_card_id' => $dc->default_card_id,
                    'card_image_0' => $dc->defaultCard?->card_image_0,
                    'flavor_name' => $dc->defaultCard?->flavor_name,
                    'unclaimed' => $unclaimed,
                    'zone' => $dc->zone->value,
                    'role' => $dc->role?->value,
                    'has_any_printing' => isset($ownedOracleIds[$dc->oracle_card_id]),
                    // The open copies are the planned ones, so the
                    // shopping list says what to buy: foil, German, proxy.
                    'finish' => $dc->finish->label(),
                    'language' => $dc->language->value,
                    'proxy' => $dc->proxy,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Container-picker payload reused by both the GET (initial render)
     * and the empty-deck early-return branch. Deckboxes pinned to the
     * top so the implicit-tracking anchor is the obvious pick.
     *
     * @return Collection<int, array{id: string, name: string, type: string, is_deckbox: bool}>
     */
    private function containerPickerOptions($user): Collection
    {
        return $user->containers()
            ->orderBy('sort_order')
            ->get(['id', 'name', 'type'])
            ->map(fn (Container $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'type' => $c->type->value,
                'is_deckbox' => $c->type === ContainerType::Deckbox,
            ])
            ->sortByDesc('is_deckbox')
            ->values();
    }

    /**
     * Shape an exact-printing stack option for the §1 dropdown.
     *
     * @return array{id: string, amount: int, container: array{id: string, name: string, type: string}|null}
     */
    private function shapeExactStack(CardStack $stack): array
    {
        return [
            'id' => $stack->id,
            'amount' => (int) $stack->amount,
            'container' => $stack->container ? [
                'id' => $stack->container->id,
                'name' => $stack->container->name,
                'type' => $stack->container->type->value,
            ] : null,
        ];
    }

    /**
     * Shape an alternate-printing stack option for the §2 dropdown.
     * Includes the printing's set + collector number + thumbnail so the
     * dropdown can render which printing the user owns.
     *
     * @return array{id: string, amount: int, container: array{id: string, name: string, type: string}|null, default_card_id: string, set_code: string|null, collector_number: string|null, card_image_0: string|null}
     */
    private function shapeAltStack(CardStack $stack): array
    {
        return [
            'id' => $stack->id,
            'amount' => (int) $stack->amount,
            'container' => $stack->container ? [
                'id' => $stack->container->id,
                'name' => $stack->container->name,
                'type' => $stack->container->type->value,
            ] : null,
            'default_card_id' => $stack->default_card_id,
            'set_code' => $stack->defaultCard?->set?->code,
            'collector_number' => $stack->defaultCard?->collector_number,
            'card_image_0' => $stack->defaultCard?->card_image_0,
        ];
    }

    /**
     * Display the "create deck" page.
     */
    public function create(Request $request): Response
    {
        $capabilities = [];
        foreach (CardFormat::cases() as $format) {
            $capabilities[$format->value] = $format->rules()->toArray();
        }

        return Inertia::render('Deck/Create/CreateEditDeckPage', [
            'mode' => 'create',
            'formats' => array_column(CardFormat::cases(), 'value'),
            'capabilities' => $capabilities,
            'nameMax' => Deck::NAME_MAX,
            'descriptionMax' => Deck::DESCRIPTION_MAX,
        ]);
    }

    /**
     * Persist edited deck settings.
     *
     * Format is locked in edit mode (the form's MonoSelect is disabled);
     * even if the request carries a different format we ignore it and
     * keep the deck's existing one. Name and description update directly.
     * The command zone is delegated to {@see DeckService::setCommandZone}
     * — but only when something actually changed there, so users who
     * edited only the name/description don't get their commander's
     * chosen printing reset to the newest one.
     */
    public function update(Request $request, Deck $deck): RedirectResponse
    {
        abort_unless($deck->user_id === $request->user()->id, 403);

        // Compare the requested command zone against the current rows: only
        // a changed command zone is held to what the picker offers, and only
        // a changed one is re-set. A deck saved before the picks were checked
        // keeps saving its other fields — its legality panel names a pair
        // that does not pair — and setCommandZone() for a no-op edit would
        // still recompute the colours and the hero image for nothing.
        $newCommanderId = $request->input('commander_id');
        $newCompanionId = $request->input('companion_id');
        $newSignatureSpellId = $request->input('signature_spell_id');
        $newPartnerSignatureSpellId = $request->input('partner_signature_spell_id');

        $deck->load('commanders');
        $primaryRow = $deck->commanders->firstWhere('role', DeckCardRole::Commander);
        $partnerRow = $deck->commanders->firstWhere('role', DeckCardRole::Partner);
        $spellRow = $deck->commanders->firstWhere('role', DeckCardRole::SignatureSpell);
        $partnerSpellRow = $deck->commanders->firstWhere('role', DeckCardRole::PartnerSignatureSpell);

        $commandZoneChanged = $newCommanderId !== $primaryRow?->oracle_card_id
            || $newCompanionId !== $partnerRow?->oracle_card_id
            || $newSignatureSpellId !== $spellRow?->oracle_card_id
            || $newPartnerSignatureSpellId !== $partnerSpellRow?->oracle_card_id;

        precognitive(function () use ($request, $deck, $commandZoneChanged): void {
            $profile = $deck->format->rules();
            $requiresCommander = $profile->requiresCommander();
            $requiresSignatureSpell = $requiresCommander && $profile->hasSignatureSpell();
            $usesGameChangerList = $profile->usesGameChangerList();

            $request->validate([
                'deck_name' => ['required', 'string', 'max:'.Deck::NAME_MAX],
                'deck_description' => ['nullable', 'string', 'max:'.Deck::DESCRIPTION_MAX],
                'deck_visibility' => ['required', Rule::enum(ContainerVisibility::class)],
                'bracket' => $usesGameChangerList
                    ? ['nullable', 'integer', 'between:1,5']
                    : ['prohibited'],
                // Every id below is checked to be a uuid before a query sees
                // it: Postgres rejects a malformed uuid with an error (a 500),
                // not an empty result. `exists` is skipped once `uuid` has
                // failed; the closures run regardless and check it themselves.
                'commander_id' => [
                    $requiresCommander ? 'required' : 'nullable',
                    'string',
                    'uuid',
                    Rule::exists(OracleCard::class, 'id'),
                    ...DeckCreationRules::pick($deck->format, $commandZoneChanged && $requiresCommander, CommandZonePick::COMMANDER),
                ],
                'companion_id' => [
                    'nullable',
                    'string',
                    'uuid',
                    new DifferentCard('commander_id'),
                    Rule::exists(OracleCard::class, 'id'),
                    ...DeckCreationRules::pick($deck->format, $commandZoneChanged && $requiresCommander, CommandZonePick::PARTNER),
                ],
                'signature_spell_id' => [
                    $requiresSignatureSpell ? 'required' : 'nullable',
                    'string',
                    'uuid',
                    Rule::exists(OracleCard::class, 'id'),
                    ...DeckCreationRules::pick($deck->format, $commandZoneChanged && $requiresSignatureSpell, CommandZonePick::SIGNATURE_SPELL),
                ],
                'partner_signature_spell_id' => DeckCreationRules::partnerSignatureSpell(
                    $deck->format,
                    $requiresSignatureSpell,
                    $commandZoneChanged && $requiresSignatureSpell,
                ),
                ...DeckCreationRules::commandZonePrintings(),
                // Hero image: must be a default_card_id attached to this
                // deck in any role, so users can't point the banner at a
                // printing the deck doesn't actually carry.
                // {@see Deck::carriesPrinting()} covers every role in one
                // lookup and is shared with Deck::syncHeroImage().
                'default_card_id' => [
                    'nullable',
                    'string',
                    function (string $attribute, mixed $value, \Closure $fail) use ($deck): void {
                        if (! is_string($value) || ! Str::isUuid($value) || ! $deck->carriesPrinting($value)) {
                            $fail("The selected {$attribute} is invalid.");
                        }
                    },
                ],
                // Container picker (Phase 2.3). Nullable so the user can
                // unset the deck's deckbox; existence + ownership checked
                // inline so a foreign container id can't be smuggled in.
                'container_id' => [
                    'nullable',
                    'string',
                    'uuid',
                    Rule::exists('containers', 'id')->where('user_id', $request->user()->id),
                ],
                // Where the claimed copies of cards leaving the command
                // zone go, once the form has asked (see below).
                'move_to' => [
                    'nullable',
                    'string',
                    function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                        if ($value !== ModifyDeckCardRequest::UNSORTED
                            && (! is_string($value) || ! Str::isUuid($value)
                                || ! Container::query()->whereKey($value)->where('user_id', $request->user()->id)->exists())) {
                            $fail(__('collection.errors.container_not_found'));
                        }
                    },
                ],
            ]);
        });

        // Cards leaving the command zone free their claimed copies, and
        // those lying in the deck's deckbox — the one this edit leaves it
        // with — need a place first: the form asks with a `move_to` field,
        // as "Remove" asks on the deck page. Checked before anything is
        // written.
        $moveTo = match ($request->input('move_to')) {
            null, '' => false,
            ModifyDeckCardRequest::UNSORTED => null,
            default => (string) $request->input('move_to'),
        };
        if ($commandZoneChanged) {
            $deck->container_id = $request->input('container_id') ?: null;
            $leaving = DeckService::commandZoneLeaving($deck, $newCommanderId, $newCompanionId, $newSignatureSpellId, $newPartnerSignatureSpellId)
                ->map(fn (DeckCard $row): array => [$row, 0])
                ->all();
            $freed = CardStackClaimService::freedCopiesNeedingAPlace($deck, $leaving, $moveTo);
            if ($freed !== null) {
                throw ValidationException::withMessages(['move_to' => __('decks.freed_copies_need_a_place', [
                    'count' => $freed['count'],
                    'name' => $freed['name'],
                    'container' => Container::query()->whereKey($freed['container_id'])->value('name'),
                ])]);
            }
        }

        $bracket = $request->input('bracket');
        $deck->update([
            'name' => $request->input('deck_name'),
            'description' => $request->input('deck_description'),
            'visibility' => ContainerVisibility::from($request->input('deck_visibility')),
            'bracket' => $bracket === null || $bracket === '' ? null : (int) $bracket,
            'default_card_id' => $request->input('default_card_id') ?: null,
            'container_id' => $request->input('container_id') ?: null,
        ]);

        if ($commandZoneChanged) {
            DeckService::setCommandZone(
                $deck,
                $newCommanderId,
                $newCompanionId,
                $newSignatureSpellId,
                $newPartnerSignatureSpellId,
                $moveTo,
                (array) ($request->input('command_zone_printings') ?? []),
            );
        }

        $request->session()->flash('message', __('decks.deck_updated', ['name' => $deck->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Display the deck-settings edit page — same Vue component as the
     * create flow, just rendered in `mode: "edit"` with the deck's current
     * values pre-filled (name, description, format, command-zone cards).
     *
     * The format option in the form is rendered as disabled when in edit
     * mode (changing format on an existing deck would invalidate every
     * card and isn't supported yet); changing the command zone uses the
     * same picker modals as the create flow.
     *
     * Commanders are routed through {@see CommandZoneService::mapCommanderCard}
     * so the pre-fill payload matches the `CommanderResult` shape the rest
     * of the form already understands.
     */
    public function edit(EditDeckRequest $request, Deck $deck): Response
    {
        // Post-consolidation, every card in the deck (mainboard / sideboard
        // / command zone / companion) lives in `deck_cards`. The eager-load
        // chain therefore folds into one path; the hero-image picker reads
        // its options from the same source.
        $deck->load([
            'deckCards:id,deck_id,default_card_id,oracle_card_id,zone,role',
            'deckCards.oracleCard.faces:oracle_card_id,face_index,type_line,mana_cost,oracle_text',
            'defaultCard:id,name,art_crop,artist_id,set_id',
            'defaultCard.set:id,name,code,path',
            'defaultCard.artist:id,name',
        ]);

        $profile = $deck->format->rules();

        // Shape the command zone in the form the existing CreateEditDeckPage
        // expects. `commander` = primary command-zone slot; `companion` is the
        // form's name for the second command-zone slot (partner, background,
        // friends forever, the partner Oathbreaker, …), which it sends back
        // as `companion_id` and `update()` compares against the partner row.
        // The keyword companion is no field of this form: shipping it there
        // made a plain save turn it into a partner.
        $commander = null;
        $companion = null;
        $signatureSpell = null;
        $partnerSignatureSpell = null;
        foreach ($deck->deckCards as $row) {
            if ($row->zone !== DeckZone::Command) {
                continue;
            }
            $oracle = $row->oracleCard;
            if ($oracle === null) {
                continue;
            }
            $shaped = CommandZoneService::mapCommanderCard($oracle);
            match ($row->role) {
                DeckCardRole::Commander => $commander = $shaped,
                DeckCardRole::SignatureSpell => $signatureSpell = $shaped,
                DeckCardRole::PartnerSignatureSpell => $partnerSignatureSpell = $shaped,
                DeckCardRole::Partner => $companion = $shaped,
                default => null,
            };
        }

        // Card options for the deck-hero-image picker — every printing
        // attached to the deck in any role. Single source post-consolidation;
        // shaped as DefaultCardArtCrop on the frontend so ArtCropImage can
        // render the thumbnail directly.
        $shapeArtCrop = fn (DefaultCard $card) => [
            'id' => $card->id,
            'name' => $card->name,
            'art_crop' => $card->art_crop,
            'artist' => $card->artist?->name,
            'set' => $card->set ? [
                'name' => $card->set->name,
                'code' => $card->set->code,
                'path' => $card->set->path,
            ] : null,
        ];

        $optionIds = $deck->deckCards
            ->pluck('default_card_id')
            ->filter()
            ->unique()
            ->values();

        $cardOptions = DefaultCard::query()
            ->with(['set:id,name,code,path', 'artist:id,name'])
            ->whereIn('id', $optionIds)
            ->get(['id', 'name', 'art_crop', 'artist_id', 'set_id'])
            ->map($shapeArtCrop)
            ->values()
            ->all();

        $heroCard = $deck->defaultCard ? $shapeArtCrop($deck->defaultCard) : null;

        $capabilities = [];
        foreach (CardFormat::cases() as $format) {
            $capabilities[$format->value] = $format->rules()->toArray();
        }

        // User containers for the optional deckbox picker. Same shape as
        // the finalize wizard ships (`is_deckbox` flag + deckbox-sorting)
        // so the picker UX stays consistent across the two surfaces.
        $containers = $request->user()->containers()
            ->orderBy('sort_order')
            ->get(['id', 'name', 'type'])
            ->map(fn (Container $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'type' => $c->type->value,
                'is_deckbox' => $c->type === ContainerType::Deckbox,
            ])
            ->sortByDesc('is_deckbox')
            ->values();

        return Inertia::render('Deck/Create/CreateEditDeckPage', [
            'mode' => 'edit',
            'formats' => array_column(CardFormat::cases(), 'value'),
            'capabilities' => $capabilities,
            'nameMax' => Deck::NAME_MAX,
            'descriptionMax' => Deck::DESCRIPTION_MAX,
            'containers' => $containers,
            'existingDeck' => [
                'id' => $deck->id,
                'name' => $deck->name,
                'description' => $deck->description,
                'format' => $deck->format->value,
                'visibility' => $deck->visibility->value,
                'bracket' => $deck->bracket,
                // Auto-suggested *minimum* bracket based on the cards
                // currently in the deck (game changers, fast mana, MLD). Null when
                // there's nothing to suggest. Surfaced as a hint, never a
                // forced value — see {@see BracketSuggestionService}.
                'suggestedBracket' => BracketSuggestionService::suggest($deck),
                'container_id' => $deck->container_id,
                'commander' => $commander,
                'companion' => $companion,
                'signatureSpell' => $signatureSpell,
                'partnerSignatureSpell' => $partnerSignatureSpell,
                'cards' => $cardOptions,
                'heroCard' => $heroCard,
            ],
        ]);
    }

    /**
     * Toggle the deck's visibility between public and private.
     *
     * Triggered from the deck actions menu — a one-click flip without
     * going through the full edit-deck form. Owner check lives in
     * {@see SetDeckVisibilityRequest::authorize}.
     */
    public function setVisibility(SetDeckVisibilityRequest $request, Deck $deck): RedirectResponse
    {
        $visibility = ContainerVisibility::from($request->input('visibility'));

        $deck->update(['visibility' => $visibility]);

        $request->session()->flash('message', __(
            'decks.deck_visibility_'.$visibility->value,
            ['name' => $deck->name]
        ));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Set the deck's `collection_mode` to one of A / B / C, chosen by
     * the owner via the collection-mode modal's radio + submit.
     *
     * Transition semantics — including the C → B/A cascade-delete of
     * every `deck_card_card_stack` pivot row attached to this deck —
     * live in {@see DeckCollectionModeService::setMode}. No-op when the
     * requested mode equals the current one.
     */
    public function setCollectionMode(SetDeckCollectionModeRequest $request, Deck $deck): RedirectResponse
    {
        $mode = (string) $request->validated('mode');

        DeckCollectionModeService::setMode($deck, $mode);

        $request->session()->flash('message', __(
            'decks.collection_mode.set_flash',
            [
                'name' => $deck->name,
                'mode' => __('decks.collection_mode.modes.'.$mode),
            ],
        ));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Set the deck's Commander Bracket, or clear it with null — owner-only,
     * fired from the bracket picker in the deck header.
     */
    public function setBracket(SetDeckBracketRequest $request, Deck $deck): RedirectResponse
    {
        $bracket = $request->validated('bracket');

        $deck->update(['bracket' => $bracket === null ? null : (int) $bracket]);

        $request->session()->flash('message', $bracket === null
            ? __('decks.bracket.cleared_flash', ['name' => $deck->name])
            : __('decks.bracket.set_flash', [
                'name' => $deck->name,
                'bracket' => (int) $bracket,
                'label' => __('decks.bracket.names.'.(int) $bracket),
            ]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Store the colour a Rulebreaker commander lets the pilot nominate —
     * owner-only, fired from the Rulebreaker popover.
     *
     * Null clears the choice, which withdraws the widening. Cards already in
     * the deck are not touched: any that the nomination had been legalising
     * simply start reporting a colour-identity violation again, which is the
     * honest outcome and matches how every other legality change behaves here.
     */
    public function setRulebreakerColor(SetDeckRulebreakerColorRequest $request, Deck $deck): RedirectResponse
    {
        $color = $request->validated('color');

        $deck->update(['rulebreaker_color' => $color === '' ? null : $color]);

        $request->session()->flash('message', $color === null || $color === ''
            ? __('decks.rulebreaker.cleared_flash', ['name' => $deck->name])
            : __('decks.rulebreaker.set_flash', [
                'name' => $deck->name,
                'color' => __('decks.rulebreaker.colors.'.$color),
            ]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Add the copies of every deck card no stack claims yet to the user's
     * collection — the owner-only "Add all cards to collection" action,
     * refused while the collection integration is off.
     *
     * For each deck_card with open copies, mints a fresh card_stack of them
     * as the card plans them (finish, language, proxy; no condition;
     * optional container_id) and attaches it via the pivot
     * ({@see DeckBulkAddCollectionService::addAll}). Pins the deck to mode C
     * as a side effect whenever any pivot row is written. With `set_built`
     * true, also flips planned → built.
     */
    public function addAllToCollection(AddAllToCollectionRequest $request, Deck $deck): RedirectResponse
    {
        $validated = $request->validated();
        $containerId = $validated['container_id'] ?? null;
        $setBuilt = (bool) ($validated['set_built'] ?? false);

        DeckBulkAddCollectionService::addAll($deck, $containerId, $setBuilt);

        $request->session()->flash('message', __(
            'decks.add_all_to_collection.flash_success',
            ['name' => $deck->name],
        ));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Set the deck's lifecycle state to one of `planned` / `built` /
     * `archived`. Free flip — any state can transition to any other
     * via the deck-actions menu's "Set to X" entries.
     *
     * State changes are independent of collection-integration mode and
     * of pivot rows: claims survive across state transitions. Users
     * who want to clear claims do it via the collection-tracking badge
     * (C → B/A cascade-delete).
     */
    public function setState(SetDeckStateRequest $request, Deck $deck): RedirectResponse
    {
        $state = DeckState::from($request->input('state'));

        $deck->update(['state' => $state->value]);

        $request->session()->flash('message', __(
            'decks.deck_state_'.$state->value,
            ['name' => $deck->name],
        ));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Set the deck's hero/banner image to a given deck card's printing.
     *
     * Triggered from the per-card actions menu — a one-click way to swap
     * the banner art without going through the full edit-deck form. The
     * deck's `default_card_id` is updated to the deck card's chosen
     * printing; deck-card-belongs-to-deck and ownership checks live in
     * {@see SetDeckHeroImageRequest::authorize}.
     */
    public function setHeroImage(SetDeckHeroImageRequest $request, Deck $deck, DeckCard $deckCard): RedirectResponse
    {
        $deckCard->loadMissing('defaultCard:id,name');

        $deck->update(['default_card_id' => $deckCard->default_card_id]);

        $request->session()->flash('message', __('decks.deck_hero_changed', [
            'name' => $deck->name,
            'card' => $deckCard->defaultCard?->name ?? '',
        ]));
        $request->session()->flash('type', 'success');

        return redirect(route('decks.show', $deck));
    }

    /**
     * Delete the deck and all its dependent rows.
     *
     * Commanders, deck_cards and deck_categories cascade on FK delete, so a
     * single `$deck->delete()` wipes the deck and all its attached content.
     * Authorisation (owner check) is handled by {@see DeleteDeckRequest}.
     */
    public function destroy(DeleteDeckRequest $request, Deck $deck): RedirectResponse
    {
        $name = $deck->name;
        $deck->delete();

        return to_route('decks')
            ->with('message', __('decks.deck_deleted', ['name' => $name]))
            ->with('type', 'success');
    }

    /**
     * Display the QR code generation page.
     *
     * When a deck is provided via route model binding, it is pre-selected
     * and ownership is verified by {@see GenerateDeckQrRequest}. Otherwise
     * the user can pick from all their decks.
     *
     * @param  Deck|null  $deck  Pre-selected deck, or null when accessed without an ID.
     */
    public function generateQr(GenerateDeckQrRequest $request, ?Deck $deck = null): Response
    {
        $decks = Deck::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Deck/DeckQrCode', [
            'deck' => $deck ? ['id' => $deck->id, 'name' => $deck->name] : null,
            'decks' => $decks,
        ]);
    }

    /**
     * Display the printable plain-text deck list.
     *
     * Same visibility rules as {@see show()} — public decks for anyone with
     * the link, private decks for the owner only. The payload is
     * deliberately lean: only what the text needs (names, quantities,
     * printings, and the fields the frontend groups by), so the page can
     * reproduce the deck view's grouping without any collection state.
     */
    public function print(ShowDeckRequest $request, Deck $deck): Response
    {
        $deck->load([
            'deckCards.oracleCard:id,name,cmc',
            'deckCards.oracleCard.faces:oracle_card_id,face_index,type_line',
            'deckCards.defaultCard:id,collector_number,set_id',
            'deckCards.defaultCard.set:id,code',
            'categories',
        ]);

        $printing = fn (DeckCard $dc): array => [
            'name' => $dc->oracleCard->name,
            'quantity' => $dc->quantity,
            'set_code' => $dc->defaultCard?->set?->code,
            'collector_number' => $dc->defaultCard?->collector_number,
        ];

        $commanders = $deck->deckCards
            ->where('zone', DeckZone::Command)
            ->sortBy(fn (DeckCard $dc): int => $dc->role?->commandZoneOrder() ?? 9)
            ->map($printing)
            ->values();

        $companionRow = $deck->deckCards->firstWhere('zone', DeckZone::Companion);

        $cards = $deck->deckCards
            ->whereNotIn('zone', [DeckZone::Command, DeckZone::Companion])
            ->map(fn (DeckCard $dc): array => [
                ...$printing($dc),
                'id' => $dc->id,
                'cmc' => $dc->oracleCard->cmc,
                'type_line' => $dc->oracleCard->faces->firstWhere('face_index', 0)?->type_line ?? '',
                'zone' => $dc->zone->value,
                'category_id' => $dc->category_id,
            ])
            ->values();

        return Inertia::render('Deck/DeckPrintPage', [
            'isOwner' => $request->user()?->id === $deck->user_id,
            'deck' => [
                'id' => $deck->id,
                'name' => $deck->name,
                'description' => $deck->description,
                'format' => $deck->format->value,
                'state' => $deck->state->value,
                'bracket' => $deck->bracket,
                'card_count' => $this->cardCountFor($deck),
                'max_sideboard_size' => $deck->format->rules()->maxSideboardSize(),
            ],
            'commanders' => $commanders,
            'companion' => $companionRow !== null ? $printing($companionRow) : null,
            'cards' => $cards,
            'categories' => $deck->categories->sortBy('name')->map(fn (DeckCategory $cat) => [
                'id' => $cat->id,
                'name' => $cat->name,
            ])->values(),
        ]);
    }

    /**
     * Three-part card count for the badge ("main + companion / side").
     * The mainboard total includes the command zone (commanders /
     * partners / signature spell), since that's part of the legal deck
     * size — a Commander deck reads "100" for 99 mainboard + 1
     * commander. Companion and sideboard get their own slots; the
     * maybeboard is intentionally excluded (not part of the deck).
     *
     * @return array{main: int, companion: int, side: int}
     */
    private function cardCountFor(Deck $deck): array
    {
        return [
            'main' => (int) $deck->deckCards
                ->whereIn('zone', [DeckZone::Main, DeckZone::Command])
                ->sum('quantity'),
            'companion' => (int) $deck->deckCards
                ->where('zone', DeckZone::Companion)
                ->sum('quantity'),
            'side' => (int) $deck->deckCards
                ->where('zone', DeckZone::Side)
                ->sum('quantity'),
        ];
    }

    /**
     * Generate a QR code SVG for a deck's detail page.
     *
     * Returns the SVG markup as JSON so the frontend can embed it inline.
     */
    public function qrSvg(DeckQrSvgRequest $request, Deck $deck): JsonResponse
    {
        $url = route('decks.show', $deck);
        $svg = QrCodeService::generateSvg($url);

        return response()->json(['svg' => $svg]);
    }
}
