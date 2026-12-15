<?php

namespace App\Services;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Rules\CommandZonePick;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class DeckService
{
    /**
     * Build a CommandZoneService-compatible parsed array from a raw card name.
     *
     * CommandZoneService matches against `searchable_name` via the
     * `normalized_name_segments` list, so the oracle name must go through
     * the same normalizer that {@see CardSearchParser} uses for user queries.
     *
     * @return array{name_segments: string[], normalized_name_segments: string[], set_code: null, collector_number: null, filters: list<never>}
     */
    private static function parsedForCardName(string $name): array
    {
        $normalized = CardNameNormalizer::normalize($name);

        return [
            'name_segments' => [$name],
            'normalized_name_segments' => $normalized === '' ? [] : explode(' ', $normalized),
            'set_code' => null,
            'collector_number' => null,
            'filters' => [],
        ];
    }

    /**
     * Resolve the newest default card (printing) for an oracle card, among
     * `$printingIds` when given.
     *
     * Joins through the set's released_at to pick the most recent printing;
     * a printing of an undated set comes last ({@see Set::newestFirst()}), and
     * a tie goes to the greater id, as in Quick Add and the list import.
     *
     * @param  list<string>|null  $printingIds
     */
    public static function newestDefaultCard(string $oracleCardId, ?array $printingIds = null): ?DefaultCard
    {
        return DefaultCard::query()
            ->where('oracle_id', $oracleCardId)
            ->when($printingIds !== null, fn ($query) => $query->whereIn('default_cards.id', $printingIds))
            ->join('sets', 'sets.id', '=', 'default_cards.set_id')
            ->orderByRaw(Set::newestFirst())
            ->orderByDesc('default_cards.id')
            ->select('default_cards.*')
            ->first();
    }

    /**
     * Validate that an oracle card is a legal commander for the given format.
     *
     * Uses CommandZoneService's search with an exact name match — if the card
     * appears in results, it's valid.
     */
    public static function isLegalCommander(string $oracleCardId, CardFormat $format): bool
    {
        $oracle = OracleCard::find($oracleCardId);

        if (! $oracle) {
            return false;
        }

        $parsed = self::parsedForCardName($oracle->name);
        $filters = [
            'rule0' => false,
            'partner' => false,
            'friends_forever' => false,
            'doctors_companion' => false,
            'time_lord_doctor' => false,
            'background' => false,
            'partner_type' => null,
            'exclude' => null,
        ];

        $results = CommandZoneService::searchCommanders($format, $parsed, $filters);

        return $results->contains('id', $oracleCardId);
    }

    /**
     * Validate that an oracle card is a legal Oathbreaker planeswalker.
     */
    public static function isLegalOathbreaker(string $oracleCardId, CardFormat $format): bool
    {
        $oracle = OracleCard::find($oracleCardId);

        if (! $oracle) {
            return false;
        }

        $parsed = self::parsedForCardName($oracle->name);

        $results = CommandZoneService::searchOathbreaker($format, $parsed, 'planeswalker', null, false, null);

        return $results->contains('id', $oracleCardId);
    }

    /**
     * Validate that an oracle card is a legal signature spell for the given planeswalker.
     */
    public static function isLegalSignatureSpell(string $oracleCardId, string $planeswalkerOracleCardId, CardFormat $format): bool
    {
        $oracle = OracleCard::find($oracleCardId);
        $planeswalker = OracleCard::find($planeswalkerOracleCardId);

        if (! $oracle || ! $planeswalker) {
            return false;
        }

        $parsed = self::parsedForCardName($oracle->name);

        $results = CommandZoneService::searchOathbreaker(
            $format,
            $parsed,
            'spell',
            $planeswalker->color_identity,
            false,
            $planeswalkerOracleCardId,
        );

        return $results->contains('id', $oracleCardId);
    }

    /**
     * Validate that a companion is a legal pairing for the given commander.
     *
     * Resolves the commander's companion type and searches for the companion
     * using the appropriate filter.
     */
    public static function isLegalCompanion(string $companionOracleCardId, string $commanderOracleCardId, CardFormat $format): bool
    {
        $commander = OracleCard::with(['faces' => fn ($q) => $q->orderBy('face_index')])->find($commanderOracleCardId);

        if (! $commander) {
            return false;
        }

        $allOracleText = $commander->faces->pluck('oracle_text')->implode("\n");
        $frontTypeLine = $commander->faces->first()?->type_line ?? '';
        $companion = CommandZoneService::resolveCompanionType($allOracleText, $frontTypeLine);

        if (! $companion['type']) {
            return false;
        }

        $filters = [
            'rule0' => false,
            'partner' => $companion['type'] === 'partner',
            'friends_forever' => $companion['type'] === 'friends_forever',
            'doctors_companion' => $companion['type'] === 'doctors_companion',
            'time_lord_doctor' => $companion['type'] === 'doctor',
            'background' => $companion['type'] === 'background',
            'partner_type' => $companion['type'] === 'partner_type' ? $companion['partner_with_name'] : null,
            'exclude' => $commanderOracleCardId,
        ];

        // For "partner_with" the companion is predetermined — just check name.
        if ($companion['type'] === 'partner_with') {
            $partnerOracle = OracleCard::where('name', $companion['partner_with_name'])->first();

            return $partnerOracle && $partnerOracle->id === $companionOracleCardId;
        }

        $companionOracle = OracleCard::find($companionOracleCardId);

        if (! $companionOracle) {
            return false;
        }

        $parsed = self::parsedForCardName($companionOracle->name);
        $results = CommandZoneService::searchCommanders($format, $parsed, $filters);

        return $results->contains('id', $companionOracleCardId);
    }

    /**
     * Create a new deck with an optional command zone.
     *
     * No legality re-check at the controller boundary — the picker
     * already filtered candidates against the format profile, and any
     * deck saved with a non-legal commander surfaces the violation
     * post-save through {@see DeckValidator}.
     *
     * @param  array{format: string, deck_name: string, deck_description?: string|null, bracket?: int|string|null, commander_id?: string|null, companion_id?: string|null, signature_spell_id?: string|null, partner_signature_spell_id?: string|null, command_zone_printings?: array<string, string>|null}  $data
     */
    public static function createDeck(User $user, array $data): Deck
    {
        $format = CardFormat::from($data['format']);
        $bracket = $data['bracket'] ?? null;

        // Wrap the deck row + command-zone insert in one transaction so a
        // failure inside `setCommandZone` (e.g. a defensive runtime
        // exception against missing-printing data) doesn't leave an
        // orphaned empty deck row behind.
        return DB::transaction(function () use ($user, $data, $format, $bracket): Deck {
            $deck = Deck::create([
                'user_id' => $user->id,
                'name' => $data['deck_name'],
                'description' => $data['deck_description'] ?? null,
                'format' => $format,
                'colors' => null,
                'bracket' => $bracket === null || $bracket === '' ? null : (int) $bracket,
            ]);

            self::setCommandZone(
                $deck,
                $data['commander_id'] ?? null,
                $data['companion_id'] ?? null,
                $data['signature_spell_id'] ?? null,
                $data['partner_signature_spell_id'] ?? null,
                printings: $data['command_zone_printings'] ?? [],
            );

            return $deck;
        });
    }

    /**
     * Replace the deck's command zone with the given oracle cards.
     *
     * A card that stays keeps its row — its printing, plan and claimed
     * copies — even when it moves to the other slot. A card that leaves
     * frees its claims ({@see CardStackClaimService::releaseClaimedCopies}),
     * the freed copies going to `$moveTo` (a container id, null for
     * unsorted, false to stay where they lie — the caller asks first, see
     * {@see commandZoneLeaving}). A new card gets a row on the printing
     * `$printings` names for it (oracle id → printing id: the one a pasted
     * line named, or whose flavor name the picker found the card by), else
     * on its newest. Then the deck's `colors` are recomputed from the combined
     * color identity of the commander and partner (both Oathbreakers).
     * Wrapped in a transaction so a partial failure rolls back cleanly.
     *
     * No format-legality check happens here. The requests that reach it
     * hold the picks to what the picker can offer ({@see CommandZonePick}):
     * a partner that pairs, a planeswalker Oathbreaker (and partner
     * Oathbreaker), each signature spell in its own Oathbreaker's colours.
     * The commander's own legality is not checked, because the
     * picker's Rule 0 box offers any card; a deck led by a card that is not
     * legal (banned as commander, outside the pool) shows it in its legality
     * panel ({@see DeckValidator}).
     *
     * No-op for formats that don't use a command zone. The deck's
     * Magic-keyword companion (`role=companion`, `zone=companion`) is
     * intentionally left alone — that's a separate slot from the
     * partner-type companion in the command zone.
     *
     * @param  array<string, string>  $printings
     */
    public static function setCommandZone(
        Deck $deck,
        ?string $commanderOracleId,
        ?string $companionOracleId,
        ?string $signatureSpellOracleId,
        ?string $partnerSignatureSpellOracleId = null,
        string|false|null $moveTo = false,
        array $printings = [],
    ): void {
        $slots = self::commandZoneSlots($deck, $commanderOracleId, $companionOracleId, $signatureSpellOracleId, $partnerSignatureSpellOracleId);
        if ($slots === []) {
            return;
        }

        DB::transaction(function () use ($deck, $slots, $moveTo, $printings): void {
            $rows = DeckCard::query()
                ->where('deck_id', $deck->id)
                ->where('zone', DeckZone::Command->value)
                ->get();
            foreach ($rows as $row) {
                $role = array_search($row->oracle_card_id, $slots, true);
                if ($role === false) {
                    CardStackClaimService::releaseClaimedCopies($row, 0, $moveTo);
                    $row->delete();
                } elseif ($row->role?->value !== $role) {
                    // Off its old slot first: unique(deck_id, role) would
                    // refuse a commander and partner trading places.
                    $row->update(['role' => null]);
                }
            }

            foreach ($slots as $role => $oracleId) {
                $kept = $rows->first(fn (DeckCard $row): bool => $row->exists && $row->oracle_card_id === $oracleId);
                if ($kept !== null) {
                    $kept->update(['role' => $role]);

                    continue;
                }
                $default = isset($printings[$oracleId])
                    ? DefaultCard::query()->whereKey($printings[$oracleId])->where('oracle_id', $oracleId)->first()
                    : null;
                $default ??= self::newestDefaultCard($oracleId);
                if ($default === null) {
                    // Defensive: every oracle in the DB should have at least
                    // one printing. If not, the Scryfall data sync is broken
                    // — surface as a 500 rather than a user-facing form error.
                    throw new \RuntimeException("No printing found for {$role} oracle {$oracleId}.");
                }
                DeckCard::create([
                    'deck_id' => $deck->id,
                    'oracle_card_id' => $oracleId,
                    'default_card_id' => $default->id,
                    'zone' => DeckZone::Command->value,
                    'role' => $role,
                    'quantity' => 1,
                ]);
            }

            // Derive deck colors from the combined color identity of the
            // commander and partner — each signature spell has to fit inside
            // its own Oathbreaker's. Per-card legality (color_identity) is
            // recomputed downstream by DeckValidator on the next page load.
            $commandZoneIds = array_values(array_filter([
                $slots[DeckCardRole::Commander->value] ?? null,
                $slots[DeckCardRole::Partner->value] ?? null,
            ]));
            $identities = OracleCard::whereIn('id', $commandZoneIds)->pluck('color_identity');
            $merged = collect($identities)
                ->filter()
                ->flatMap(fn (string $ci) => str_split($ci))
                ->unique()
                ->sort(fn (string $a, string $b) => array_search($a, ['W', 'U', 'B', 'R', 'G']) - array_search($b, ['W', 'U', 'B', 'R', 'G']))
                ->implode('');
            $deck->update(['colors' => $merged ?: null]);
        });

        // A card that left may have taken the printing the hero image
        // points at; clear it if it's now orphaned.
        $deck->syncHeroImage();
    }

    /**
     * The command-zone rows a new command zone leaves out: the cards
     * {@see setCommandZone} takes out of the deck, so the caller can ask
     * where their claimed copies go first. Empty when the format has no
     * command zone or no commander is given — nothing changes then.
     *
     * @return Collection<int, DeckCard>
     */
    public static function commandZoneLeaving(
        Deck $deck,
        ?string $commanderOracleId,
        ?string $companionOracleId,
        ?string $signatureSpellOracleId,
        ?string $partnerSignatureSpellOracleId = null,
    ): Collection {
        $slots = self::commandZoneSlots($deck, $commanderOracleId, $companionOracleId, $signatureSpellOracleId, $partnerSignatureSpellOracleId);
        if ($slots === []) {
            return new Collection;
        }

        return DeckCard::query()
            ->where('deck_id', $deck->id)
            ->where('zone', DeckZone::Command->value)
            ->whereNotIn('oracle_card_id', array_values($slots))
            ->with('oracleCard:id,name')
            ->get();
    }

    /**
     * The command zone's slots — role value => oracle id — for the given
     * cards in the deck's format: the commander and a partner, and where
     * the format has signature spells (Oathbreaker) the Oathbreaker's spell
     * and, beside a partner Oathbreaker, the partner's. Empty for a format
     * without a command zone, or without a commander.
     *
     * @return array<string, string>
     */
    private static function commandZoneSlots(
        Deck $deck,
        ?string $commanderOracleId,
        ?string $companionOracleId,
        ?string $signatureSpellOracleId,
        ?string $partnerSignatureSpellOracleId,
    ): array {
        $profile = $deck->format->rules();
        if (! $profile->requiresCommander() || $commanderOracleId === null) {
            return [];
        }

        $slots = [DeckCardRole::Commander->value => $commanderOracleId];
        if ($companionOracleId) {
            $slots[DeckCardRole::Partner->value] = $companionOracleId;
        }
        if ($profile->hasSignatureSpell() && $signatureSpellOracleId) {
            $slots[DeckCardRole::SignatureSpell->value] = $signatureSpellOracleId;
        }
        if ($profile->hasSignatureSpell() && $companionOracleId && $partnerSignatureSpellOracleId) {
            $slots[DeckCardRole::PartnerSignatureSpell->value] = $partnerSignatureSpellOracleId;
        }

        return $slots;
    }
}
