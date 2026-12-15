<?php

namespace App\Services;

use App\Enums\CardFormat;
use App\Enums\CardLegality;
use App\Formats\FormatProfile;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * @phpstan-import-type ParsedSearch from CardSearchParser
 */
class CommandZoneService
{
    /**
     * Final result count returned to the caller. The frontend renders all
     * results in one batch, so 50 keeps the picker scannable.
     */
    private const RESULT_LIMIT = 50;

    /**
     * Candidate pool size before face-based PHP filters reduce it to
     * RESULT_LIMIT. Sized generously so even after dropping the non-commanders
     * (most matches), 50 valid commanders remain. Empirical worst case:
     * generic terms like "the" hit ~145 oracles via name+legality; we want
     * comfortable headroom above that.
     */
    private const CANDIDATE_LIMIT = 500;

    /** The front-face type line of every Doctor a Doctor's companion pairs with. */
    private const TIME_LORD_DOCTOR = 'Legendary Creature — Time Lord Doctor';

    /**
     * Search for cards that can be a commander (or companion).
     *
     * Two-phase: SQL applies only the cheap, indexed predicates (name,
     * legality, exclude, set), then PHP filters on the eager-loaded `faces`
     * for the commander/partner/companion checks. The previous shape ran a
     * stack of `whereHas('faces', LIKE …)` correlated subqueries against
     * `oracle_card_faces` for every candidate, which dominated the cost on
     * generic terms (~620ms for "the"). Doing those checks once in PHP on
     * the already-loaded faces collection is consistently fast.
     *
     * @param  ParsedSearch  $parsed
     * @param  array{rule0: bool, partner: bool, friends_forever: bool, doctors_companion: bool, time_lord_doctor?: bool, background: bool, partner_type: string|null, exclude: string|null}  $filters
     */
    public static function searchCommanders(CardFormat $format, array $parsed, array $filters): Collection
    {
        $query = OracleCard::query();

        if ($parsed['set_code']) {
            $query->whereHas('defaults', fn (Builder $q) => $q->whereHas(
                'set',
                fn (Builder $sq) => $sq->where('code', $parsed['set_code'])
            ));
        }

        if ($parsed['collector_number']) {
            $query->whereHas(
                'defaults',
                fn (Builder $q) => FoldedSearch::whereEqualsIgnoringCase($q, 'collector_number', $parsed['collector_number'])
            );
        }

        OracleNameSearch::applyMultiTableNameSegments($query, $parsed['normalized_name_segments']);
        CardSearchFilters::apply($query, $parsed['filters'], 'oracle_cards.id');

        if ($filters['exclude']) {
            $query->where('id', '!=', $filters['exclude']);
        }

        // Listing a whole pairing pool without a name (Friends forever,
        // Doctor's companion, Partner—X): narrow it in SQL, or the candidate
        // limit would cut the format's card pool before the face filters run.
        $poolNeedle = $parsed['normalized_name_segments'] === [] ? self::pairingPoolNeedle($filters) : null;
        if ($poolNeedle !== null) {
            $query->whereHas('faces', fn (Builder $q) => $q->where('oracle_text', 'like', '%'.addcslashes($poolNeedle, '%_\\').'%'));
        }
        if ($parsed['normalized_name_segments'] === [] && ($filters['time_lord_doctor'] ?? false)) {
            $query->whereHas('faces', fn (Builder $q) => $q->where('face_index', 0)->where('type_line', self::TIME_LORD_DOCTOR));
        }

        // Rule 0: skip commander-legality and format-legality filters when the user opts in.
        if (! $filters['rule0']) {
            self::constrainToCommandZonePool($query, $format);
        }

        OracleNameSearch::applyNameRanking($query, $parsed['normalized_name_segments']);

        $candidates = $query->select('id', 'name', 'color_identity', 'searchable_name')
            ->with(['faces' => fn ($q) => $q->select('oracle_card_id', 'face_index', 'mana_cost', 'type_line', 'oracle_text', 'power', 'toughness', 'loyalty')
                ->orderBy('face_index')])
            ->limit(self::CANDIDATE_LIMIT)
            ->get();

        $shown = $candidates
            ->filter(fn (OracleCard $card) => self::passesCommanderFilters($card, $filters, $format->rules()))
            ->take(self::RESULT_LIMIT)
            ->values();

        return self::mapShown($shown, $parsed['normalized_name_segments']);
    }

    /**
     * The picker's rows for the cards shown, each with the translation and
     * the printing that explain a match its English name does not: the
     * newest printing whose flavor name holds the query, which a pick of the
     * card takes ({@see DeckService::setCommandZone}). Resolved only for the
     * rows shown, not the whole candidate pool.
     *
     * @param  Collection<int, OracleCard>  $shown
     * @param  string[]  $segments  Normalized name segments.
     */
    private static function mapShown(Collection $shown, array $segments): Collection
    {
        $matched = OracleNameSearch::resolveMatchedTranslations(
            $shown->mapWithKeys(fn (OracleCard $card) => [$card->id => (string) $card->searchable_name])->all(),
            $segments,
            Auth::user()?->locale->value,
        );
        $flavored = OracleNameSearch::flavorPrintings($shown->pluck('id')->all(), $segments);

        return $shown->map(fn (OracleCard $card) => self::mapCommanderCard(
            $card,
            $matched[$card->id] ?? null,
            isset($flavored[$card->id]) ? DeckService::newestDefaultCard($card->id, $flavored[$card->id]) : null,
        ));
    }

    /**
     * The oracle text every card of a listed pairing pool contains, or null
     * when no pool filter is active.
     *
     * @param  array{friends_forever: bool, doctors_companion: bool, partner_type: string|null}  $filters
     */
    private static function pairingPoolNeedle(array $filters): ?string
    {
        return match (true) {
            $filters['friends_forever'] => 'Friends forever',
            $filters['doctors_companion'] => "Doctor's companion",
            is_string($filters['partner_type']) && $filters['partner_type'] !== '' => "Partner\u{2014}{$filters['partner_type']}",
            default => null,
        };
    }

    /**
     * The command zone's pool in SQL — the twin of {@see inCommandZonePool()},
     * plus Duel Commander's restricted cards, which are banned as commander.
     */
    private static function constrainToCommandZonePool(Builder $query, CardFormat $format): void
    {
        $rules = $format->rules();
        $rarity = $rules->commanderRarity();
        if ($rarity !== null) {
            $query->whereDoesntHave('legalities', fn (Builder $q) => $q
                ->where('format', $format->value)
                ->where('legality', CardLegality::Banned->value))
                ->whereHas('defaults', fn (Builder $q) => $q->traditionalPrintingAt($rarity));
        } else {
            $query->legalIn($format);
        }

        if ($rules->restrictedMeansBannedAsCommander()) {
            $query->whereDoesntHave('legalities', fn (Builder $q) => $q
                ->where('format', $format->value)
                ->where('legality', CardLegality::Restricted->value));
        }
    }

    /**
     * Whether `$card` is in `$format`'s pool for the command zone: legal or
     * restricted there, as every other card — unless the format's commander
     * has a rarity rule of its own (Pauper Commander). Scryfall's legality
     * describes the rest of the deck there, so the command zone takes any
     * card the format does not ban that was printed at that rarity.
     *
     * Expects `legalities` loaded (at least the format's row); the rarity is
     * read through {@see OracleCard::wasPrintedAt()}.
     */
    public static function inCommandZonePool(OracleCard $card, CardFormat $format): bool
    {
        $rules = $format->rules();
        $legality = $card->legalities->firstWhere('format', $format->value)?->legality;
        $rarity = $rules->commanderRarity();
        if ($rarity !== null) {
            return $legality !== CardLegality::Banned && $card->wasPrintedAt($rarity);
        }

        return in_array($legality, [CardLegality::Legal, CardLegality::Restricted], true) && $rules->isInPool($card);
    }

    /**
     * Check every face-based commander/companion/background/partner filter
     * against the in-memory `faces` collection of one candidate. Same
     * semantics as the previous SQL `whereHas` chain.
     */
    private static function passesCommanderFilters(OracleCard $card, array $filters, FormatProfile $rules): bool
    {
        // Background search has its own type-line filter — skip the
        // commander qualification check there. Rule 0 skips it and the
        // commander bans.
        if (! $filters['rule0'] && ! $filters['background'] && ! self::qualifiesAsCommander($card, $rules)) {
            return false;
        }
        if (! $filters['rule0'] && ($filters['judge_bans'] ?? true) && in_array($card->name, $rules->bannedAsCommander(), true)) {
            return false;
        }

        return self::passesPairingFilters($card, $filters);
    }

    /**
     * The pairing half of {@see passesCommanderFilters()}: the keyword,
     * type line or Background a pairing filter asks for.
     */
    private static function passesPairingFilters(OracleCard $card, array $filters): bool
    {
        if ($filters['partner'] && ! self::hasPartnerKeyword($card)) {
            return false;
        }
        if ($filters['doctors_companion'] && ! self::hasOracleTextContains($card, "Doctor's companion")) {
            return false;
        }
        if (($filters['time_lord_doctor'] ?? false) && ! self::isTimeLordDoctor($card)) {
            return false;
        }
        if ($filters['friends_forever'] && ! self::hasOracleTextContains($card, 'Friends forever')) {
            return false;
        }
        if ($filters['background'] && ! self::hasTypeLineContains($card, 'Background')) {
            return false;
        }
        if ($filters['partner_type'] && ! self::hasOracleTextContains($card, "Partner—{$filters['partner_type']}")) {
            return false;
        }

        return true;
    }

    /**
     * Whether `$card` may head the command zone in `$format`, judged on its
     * eager-loaded faces and legalities: the commander picker's own
     * qualification and commander-ban rules — Duel Commander's restricted
     * cards included — without its name search.
     *
     * The pool is the caller's to check ({@see inCommandZonePool()}) — the
     * deck list import already knows it for every card it resolved.
     */
    public static function isCommanderCandidate(OracleCard $card, CardFormat $format): bool
    {
        return self::qualifiesAsCommander($card, $format->rules()) && ! self::isBannedAsCommander($card, $format);
    }

    /**
     * Whether `$partner` may take the second command-zone slot beside
     * `$commander` — what the picker's partner step offers: a card that
     * pairs with the commander ({@see pairsWithCommander()}), from the
     * command zone's pool, not banned as commander. The partner step never
     * searches with Rule 0, so none of this is skipped. In Oathbreaker the
     * partner is the second Oathbreaker, a planeswalker.
     */
    public static function isPartnerCandidate(OracleCard $commander, OracleCard $partner, CardFormat $format): bool
    {
        return self::pairsWithCommander($commander, $partner, $format)
            && self::inCommandZonePool($partner, $format)
            && ! self::isBannedAsCommander($partner, $format);
    }

    /**
     * Banned from the command zone: on the format's banned-as-commander
     * list, or restricted where that means the same (Duel Commander).
     */
    private static function isBannedAsCommander(OracleCard $card, CardFormat $format): bool
    {
        $rules = $format->rules();

        return in_array($card->name, $rules->bannedAsCommander(), true)
            || ($rules->restrictedMeansBannedAsCommander() && $card->legalities->contains(
                fn (OracleCardLegality $row): bool => $row->format === $format->value && $row->legality === CardLegality::Restricted,
            ));
    }

    /**
     * Whether `$candidate` may share the command zone with `$commander` — the
     * pairing the picker offers after a commander with partner, friends
     * forever, "Partner with", a Background choice or Doctor's companion.
     *
     * Same filters {@see DeckService::isLegalCompanion} applies, evaluated on
     * eager-loaded faces instead of through a name search.
     *
     * In a format with a signature spell (Oathbreaker) both cards are
     * Oathbreakers: the candidate must be a planeswalker
     * ({@see isOathbreakerCandidate()}) and pair by the same keywords — a
     * planeswalker is no legendary creature, so the commander qualification
     * does not apply there.
     *
     * `$judgeBans: false` leaves the candidate's commander ban out — for the
     * legality panel, which reports the ban on its own (`commander_banned`).
     */
    public static function pairsWithCommander(OracleCard $commander, OracleCard $candidate, CardFormat $format, bool $judgeBans = true): bool
    {
        if ($candidate->id === $commander->id) {
            return false;
        }

        $companion = self::resolveCompanionType(
            $commander->faces->pluck('oracle_text')->implode("\n"),
            $commander->faces->first()?->type_line ?? '',
        );

        if ($companion['type'] === null) {
            return false;
        }
        $oathbreakers = $format->rules()->hasSignatureSpell();
        if ($oathbreakers && ! self::isOathbreakerCandidate($candidate)) {
            return false;
        }
        if ($companion['type'] === 'partner_with') {
            return $candidate->name === $companion['partner_with_name'];
        }

        $filters = [
            'rule0' => false,
            'partner' => $companion['type'] === 'partner',
            'friends_forever' => $companion['type'] === 'friends_forever',
            'doctors_companion' => $companion['type'] === 'doctors_companion',
            'time_lord_doctor' => $companion['type'] === 'doctor',
            'background' => $companion['type'] === 'background',
            'partner_type' => $companion['type'] === 'partner_type' ? $companion['partner_with_name'] : null,
            'exclude' => null,
            'judge_bans' => $judgeBans,
        ];

        return $oathbreakers
            ? self::passesPairingFilters($candidate, $filters)
            : self::passesCommanderFilters($candidate, $filters, $format->rules());
    }

    /** Whether `$card` may be an Oathbreaker — the planeswalker picker's type rule. */
    public static function isOathbreakerCandidate(OracleCard $card): bool
    {
        return self::isFrontFacePlaneswalker($card);
    }

    /**
     * Whether `$card` may be the signature spell of a planeswalker with
     * `$oathbreakerIdentity` — the spell picker's type and colour rules.
     */
    public static function isSignatureSpellCandidate(OracleCard $card, ?string $oathbreakerIdentity): bool
    {
        if (! self::isFrontFaceInstantOrSorcery($card)) {
            return false;
        }

        // A colourless spell (null identity) splits to [] and always fits.
        return array_diff(str_split((string) $card->color_identity), str_split((string) $oathbreakerIdentity)) === [];
    }

    /**
     * Front face is a legendary creature (has power+toughness) — or, where
     * the format allows it (Brawl), a legendary planeswalker — OR any face
     * carries the explicit "can be your commander" override.
     *
     * A format with a commander rarity (Pauper Commander) takes any nonland
     * creature, Vehicle or Spacecraft on the front face, legendary or not,
     * and the "can be your commander" cards. The rarity itself is part of
     * the command zone's pool ({@see inCommandZonePool()}).
     */
    private static function qualifiesAsCommander(OracleCard $card, FormatProfile $rules): bool
    {
        $front = $card->faces->firstWhere('face_index', 0);
        $frontType = $front instanceof OracleCardFace ? (string) $front->type_line : '';
        $canBeYourCommander = $card->faces->contains(
            fn (OracleCardFace $face) => str_contains((string) $face->oracle_text, 'can be your commander')
        );

        if ($rules->commanderRarity() !== null) {
            $isNonlandCreature = str_contains($frontType, 'Creature') && ! str_contains($frontType, 'Land');

            return $isNonlandCreature
                || str_contains($frontType, 'Vehicle')
                || str_contains($frontType, 'Spacecraft')
                || $canBeYourCommander;
        }

        $isLegendaryCreature = str_contains($frontType, 'Legendary')
            && $front->power !== null
            && $front->toughness !== null;
        if ($isLegendaryCreature) {
            return true;
        }
        if ($rules->planeswalkersCanCommand() && str_contains($frontType, 'Legendary') && str_contains($frontType, 'Planeswalker')) {
            return true;
        }

        return $canBeYourCommander;
    }

    /**
     * Plain Partner: the keyword as a whole word, or "Legendary partner".
     * "Partner with X" and "Partner—X" name their own partners and have
     * their own filters, so the lookaheads keep them out of plain Partner.
     */
    private static function hasPartnerKeyword(OracleCard $card): bool
    {
        return $card->faces->contains(function (OracleCardFace $face): bool {
            $text = (string) $face->oracle_text;

            return preg_match('/\bPartner\b(?! with)(?!\x{2014})|Legendary partner/u', $text) === 1;
        });
    }

    /** Any face's `oracle_text` contains the given substring (case-sensitive, like the SQL LIKE). */
    private static function hasOracleTextContains(OracleCard $card, string $needle): bool
    {
        return $card->faces->contains(
            fn (OracleCardFace $face) => str_contains((string) $face->oracle_text, $needle)
        );
    }

    /** The front face is a Time Lord Doctor's — what a card with Doctor's companion pairs with. */
    private static function isTimeLordDoctor(OracleCard $card): bool
    {
        return $card->faces->firstWhere('face_index', 0)?->type_line === self::TIME_LORD_DOCTOR;
    }

    /** Any face's `type_line` contains the given substring. */
    private static function hasTypeLineContains(OracleCard $card, string $needle): bool
    {
        return $card->faces->contains(
            fn (OracleCardFace $face) => str_contains((string) $face->type_line, $needle)
        );
    }

    /**
     * Transform an eager-loaded OracleCard into the commander response shape.
     *
     * Expects the `faces` relation to be loaded with at least
     * `oracle_card_id`, `face_index`, `mana_cost`, `type_line`, and `oracle_text`.
     *
     * `$printing` is the printing a pick of the card takes in place of its
     * newest: the one whose flavor name the search found it by, null otherwise.
     *
     * @return array{id: string, name: string, color_identity: string|null, companion_type: string|null, partner_with_name: string|null, faces: array, matched_translation: array|null, printing_id: string|null, flavor_name: string|null}
     */
    public static function mapCommanderCard(OracleCard $card, ?array $matchedTranslation = null, ?DefaultCard $printing = null): array
    {
        $allOracleText = $card->faces->pluck('oracle_text')->implode("\n");
        $frontTypeLine = $card->faces->first()?->type_line ?? '';
        $companion = self::resolveCompanionType($allOracleText, $frontTypeLine);

        return [
            'id' => $card->id,
            'name' => $card->name,
            'color_identity' => $card->color_identity,
            'companion_type' => $companion['type'],
            'partner_with_name' => $companion['partner_with_name'],
            'faces' => $card->faces->map(fn ($face) => [
                'type_line' => $face->type_line,
                'mana_cost' => $face->mana_cost,
            ])->values(),
            // Why this card is in the results when its English name plainly
            // does not match. Null when the English name explains it, which is
            // the overwhelming majority — see resolveMatchedTranslations().
            'matched_translation' => $matchedTranslation,
            'printing_id' => $printing?->id,
            'flavor_name' => $printing?->flavor_name,
        ];
    }

    /**
     * Search for Oathbreaker command-zone cards (planeswalker or signature spell).
     *
     * Same two-phase strategy as {@see searchCommanders}: SQL handles
     * name + legality + cheap predicates; PHP handles the type-line check.
     *
     * `$partnerOf` (an Oathbreaker's oracle id) turns a planeswalker search
     * into the picker's partner step: only planeswalkers that may share the
     * command zone with that Oathbreaker ({@see isPartnerCandidate()}),
     * never with Rule 0, and without a name the whole pool — partner
     * planeswalkers are few enough to list.
     *
     * @param  ParsedSearch|null  $parsed
     */
    public static function searchOathbreaker(
        CardFormat $format,
        ?array $parsed,
        string $type,
        ?string $colorIdentity,
        bool $rule0,
        ?string $exclude,
        ?string $partnerOf = null,
    ): Collection {
        $oathbreaker = null;
        if ($partnerOf !== null) {
            $oathbreaker = $type === 'planeswalker'
                ? OracleCard::query()->with(['faces' => fn ($q) => $q->orderBy('face_index')])->find($partnerOf)
                : null;
            if ($oathbreaker === null) {
                return collect();
            }
            $rule0 = false;
            $parsed ??= ['name_segments' => [], 'normalized_name_segments' => [], 'set_code' => null, 'collector_number' => null, 'filters' => []];
        }
        if (! $parsed) {
            return collect();
        }

        $query = OracleCard::query();

        if ($parsed['set_code']) {
            $query->whereHas('defaults', fn (Builder $q) => $q->whereHas(
                'set',
                fn (Builder $sq) => $sq->where('code', $parsed['set_code'])
            ));
        }

        if ($parsed['collector_number']) {
            $query->whereHas(
                'defaults',
                fn (Builder $q) => FoldedSearch::whereEqualsIgnoringCase($q, 'collector_number', $parsed['collector_number'])
            );
        }

        OracleNameSearch::applyMultiTableNameSegments($query, $parsed['normalized_name_segments']);
        CardSearchFilters::apply($query, $parsed['filters'], 'oracle_cards.id');

        if ($exclude) {
            $query->where('id', '!=', $exclude);
        }

        // The partner step lists its pool without a name: narrow it in SQL
        // to planeswalkers with a pairing ability, or the candidate limit
        // could cut the format's planeswalkers before the pairing check.
        if ($oathbreaker !== null && $parsed['normalized_name_segments'] === []) {
            $query->whereHas('faces', fn (Builder $q) => $q->where('face_index', 0)->where('type_line', 'like', '%Planeswalker%'))
                ->whereHas('faces', fn (Builder $q) => $q->where(function (Builder $text): void {
                    foreach (['Partner', 'partner', 'Friends forever', "Doctor's companion"] as $needle) {
                        $text->orWhere('oracle_text', 'like', "%{$needle}%");
                    }
                }));
        }

        if (! $rule0) {
            $query->legalIn($format);
        }

        // Color identity check on signature spells: must be a subset of the
        // planeswalker's identity. Cheap on the indexed column, so it stays
        // in SQL.
        if ($type === 'spell' && $colorIdentity !== null) {
            foreach (['W', 'U', 'B', 'R', 'G'] as $color) {
                if (! str_contains($colorIdentity, $color)) {
                    $query->where(function (Builder $q) use ($color): void {
                        $q->whereNull('color_identity')
                            ->orWhere('color_identity', 'not like', "%$color%");
                    });
                }
            }
        }

        OracleNameSearch::applyNameRanking($query, $parsed['normalized_name_segments']);

        $candidates = $query->select('id', 'name', 'color_identity', 'searchable_name')
            ->with([
                'faces' => fn ($q) => $q->select('oracle_card_id', 'face_index', 'mana_cost', 'type_line', 'oracle_text', 'power', 'toughness', 'loyalty')
                    ->orderBy('face_index'),
                'legalities' => fn ($q) => $q->where('format', $format->value),
            ])
            ->limit(self::CANDIDATE_LIMIT)
            ->get();

        $matches = $candidates->filter(fn (OracleCard $card) => match (true) {
            $oathbreaker !== null => self::isPartnerCandidate($oathbreaker, $card, $format),
            $type === 'planeswalker' => self::isFrontFacePlaneswalker($card),
            default => self::isFrontFaceInstantOrSorcery($card),
        });

        $shown = $matches
            ->take(self::RESULT_LIMIT)
            ->values();

        return self::mapShown($shown, $parsed['normalized_name_segments']);
    }

    /** Front face is a Planeswalker with loyalty (i.e. an actual walker, not a "is also" card). */
    private static function isFrontFacePlaneswalker(OracleCard $card): bool
    {
        $front = $card->faces->firstWhere('face_index', 0);

        return $front instanceof OracleCardFace
            && str_contains((string) $front->type_line, 'Planeswalker')
            && $front->loyalty !== null;
    }

    /** Front face is an Instant or Sorcery — the signature-spell type rule. */
    private static function isFrontFaceInstantOrSorcery(OracleCard $card): bool
    {
        $front = $card->faces->firstWhere('face_index', 0);
        if (! $front instanceof OracleCardFace) {
            return false;
        }
        $type = (string) $front->type_line;

        return str_contains($type, 'Instant') || str_contains($type, 'Sorcery');
    }

    /**
     * Determine the companion type from the combined oracle text and front-face type line.
     *
     * `doctors_companion` is a Time Lord Doctor, which pairs with a card that
     * has Doctor's companion; `doctor` is such a card, which pairs with a Time
     * Lord Doctor — so the pair can be picked in either order.
     *
     * @return array{type: 'partner'|'partner_with'|'partner_type'|'friends_forever'|'doctors_companion'|'doctor'|'background'|null, partner_with_name: string|null}
     */
    public static function resolveCompanionType(string $oracleText, string $frontTypeLine): array
    {
        if (preg_match('/Choose a Background/i', $oracleText)) {
            return ['type' => 'background', 'partner_with_name' => null];
        }

        if (preg_match('/Partner with ([^\n(]+)/i', $oracleText, $matches)) {
            return ['type' => 'partner_with', 'partner_with_name' => trim($matches[1])];
        }

        if (preg_match('/Friends forever/i', $oracleText)) {
            return ['type' => 'friends_forever', 'partner_with_name' => null];
        }

        // Time Lord Doctors can have a Doctor's companion in the command zone.
        if ($frontTypeLine === self::TIME_LORD_DOCTOR) {
            return ['type' => 'doctors_companion', 'partner_with_name' => null];
        }

        if (str_contains($oracleText, "Doctor's companion")) {
            return ['type' => 'doctor', 'partner_with_name' => null];
        }

        // "Partner—Survivors", "Partner—Character Select", etc.
        // These can only pair with other cards sharing the same typed partner tag.
        if (preg_match('/Partner\x{2014}([^\n(]+)/iu', $oracleText, $matches)) {
            return ['type' => 'partner_type', 'partner_with_name' => trim($matches[1])];
        }

        if (preg_match('/\bPartner\b|Legendary partner/i', $oracleText)) {
            return ['type' => 'partner', 'partner_with_name' => null];
        }

        return ['type' => null, 'partner_with_name' => null];
    }
}
