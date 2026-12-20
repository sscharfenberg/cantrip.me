<?php

namespace App\Services\CommanderSpellbook;

use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\User;
use App\Services\DeckCardSearchService;
use App\Services\DeckCollectionStatusService;
use App\Services\OracleCardLookupService;

/**
 * The deck page's combo section: the combos Commander Spellbook finds in a
 * deck, and those it is one card short of, as the page shows them.
 *
 * The deck list sent is what plays: the commander and partner as the command
 * zone, the main deck, a signature spell and the companion as the rest — not
 * the sideboard, not the maybeboard. Each card of a combo is told apart as in
 * the deck or missing and pictured by a printing: the deck's own for a card in
 * it, for a missing card the one an add would put in the deck — Quick Add's
 * rule, the printing with the most free copies in the owner's collection, else
 * the newest; the collection is consulted for the owner alone, so a visitor's
 * picture says nothing about it.
 *
 * A combo one card short is kept only when every card it misses is a card the
 * app knows and legal in the deck's format (`OracleCard::legalIn`), so each
 * suggestion can be added. Commander Spellbook already keeps them inside the
 * deck's colours.
 *
 * @phpstan-import-type SpellbookCombo from CommanderSpellbookClient
 *
 * @phpstan-type ReadCombo array{id: string, url: string, cards: list<array{oracle_id: string|null, name: string, in_deck: bool}>, requirements: list<string>, produces: list<string>, popularity: int}
 * @phpstan-type ComboCard array{oracle_id: string|null, name: string, in_deck: bool, default_card_id: string|null, card_image_0: string|null, card_image_1: string|null}
 * @phpstan-type DeckCombo array{id: string, url: string, cards: list<ComboCard>, requirements: list<string>, produces: list<string>}
 */
class DeckCombosService
{
    /** Zones whose cards play: the sideboard and the maybeboard do not. */
    private const PLAYING_ZONES = [DeckZone::Main, DeckZone::Command, DeckZone::Companion];

    /** Roles Commander Spellbook reads as the command zone. */
    private const COMMANDER_ROLES = [DeckCardRole::Commander, DeckCardRole::Partner];

    public function __construct(private readonly CommanderSpellbookClient $client) {}

    /**
     * The deck's combos, those it holds first, each list most popular first.
     *
     * @return array{combos: list<DeckCombo>, more: bool}
     *
     * @throws CommanderSpellbookUnavailable
     */
    public function combosFor(Deck $deck, ?User $viewer): array
    {
        $rows = $deck->deckCards()
            ->whereIn('zone', array_map(fn (DeckZone $zone): string => $zone->value, self::PLAYING_ZONES))
            ->with('oracleCard:id,name')
            ->orderBy('id')
            ->get(['id', 'oracle_card_id', 'default_card_id', 'quantity', 'zone', 'role']);

        $commanders = [];
        $main = [];
        /** @var array<string, string> $deckPrintings oracle id → the deck's printing of it */
        $deckPrintings = [];
        foreach ($rows as $row) {
            /** @var DeckCard $row */
            $name = $row->oracleCard?->name;
            if ($name === null) {
                continue;
            }
            if (in_array($row->role, self::COMMANDER_ROLES, true)) {
                $commanders[$name] = ($commanders[$name] ?? 0) + $row->quantity;
            } else {
                $main[$name] = ($main[$name] ?? 0) + $row->quantity;
            }
            $deckPrintings[$row->oracle_card_id] ??= $row->default_card_id;
        }

        if ($commanders === [] && $main === []) {
            return ['combos' => [], 'more' => false];
        }

        $found = $this->client->findMyCombos($commanders, $main);
        $known = self::knownOracles([...$found['included'], ...$found['almost_included']]);

        $included = [];
        foreach ($found['included'] as $combo) {
            $included[] = self::withCards($combo, $known, fn (?string $oracleId): bool => true);
        }

        $inDeck = fn (?string $oracleId): bool => $oracleId !== null && isset($deckPrintings[$oracleId]);
        $almostIncluded = [];
        foreach ($found['almost_included'] as $combo) {
            $almostIncluded[] = self::withCards($combo, $known, $inDeck);
        }
        $almostIncluded = self::addable($almostIncluded, $deck);

        $missing = [];
        foreach ($almostIncluded as $combo) {
            foreach ($combo['cards'] as $card) {
                if (! $card['in_deck']) {
                    $missing[(string) $card['oracle_id']] = true;
                }
            }
        }
        $printings = $deckPrintings + self::printingsToAdd(array_keys($missing), $deck, $viewer);

        $combos = [];
        foreach ([$included, $almostIncluded] as $list) {
            usort($list, fn (array $a, array $b): int => [$b['popularity'], $a['id']] <=> [$a['popularity'], $b['id']]);
            foreach ($list as $combo) {
                $combos[] = $combo;
            }
        }

        return ['combos' => self::pictured($combos, $printings), 'more' => $found['more']];
    }

    /**
     * The app's own card for each card the combos name: by Commander
     * Spellbook's oracle id where the app has it, else by the exact name — a
     * card's, never a token's, emblem's or art card's of the same name.
     *
     * @param  list<SpellbookCombo>  $combos
     * @return array{ids: array<string, string>, names: array<string, array{id: string, name: string}>}
     */
    private static function knownOracles(array $combos): array
    {
        $ids = [];
        $names = [];
        foreach ($combos as $combo) {
            foreach ($combo['cards'] as $card) {
                if ($card['oracle_id'] !== null) {
                    $ids[$card['oracle_id']] = true;
                }
                $names[$card['name']] = true;
            }
        }
        if ($ids === [] && $names === []) {
            return ['ids' => [], 'names' => []];
        }

        $rows = OracleCard::query()
            ->where(fn ($query) => $query->whereIn('id', array_keys($ids))
                ->orWhere(fn ($byName) => $byName->whereIn('name', array_keys($names))
                    ->whereNotIn('layout', OracleCardLookupService::NON_CARD_LAYOUTS)))
            ->orderBy('id')
            ->get(['id', 'name', 'layout']);

        $byId = [];
        $byName = [];
        foreach ($rows as $row) {
            $byId[$row->id] = $row->name;
            if (! in_array($row->getRawOriginal('layout'), OracleCardLookupService::NON_CARD_LAYOUTS, true)) {
                $byName[$row->name] ??= ['id' => $row->id, 'name' => $row->name];
            }
        }

        return ['ids' => $byId, 'names' => $byName];
    }

    /**
     * A combo's cards as the app knows them, each marked in the deck or not.
     *
     * @param  SpellbookCombo  $combo
     * @param  array{ids: array<string, string>, names: array<string, array{id: string, name: string}>}  $known
     * @param  callable(string|null): bool  $inDeck
     * @return ReadCombo
     */
    private static function withCards(array $combo, array $known, callable $inDeck): array
    {
        $cards = [];
        foreach ($combo['cards'] as $card) {
            $oracleId = $card['oracle_id'] !== null && isset($known['ids'][$card['oracle_id']])
                ? $card['oracle_id']
                : ($known['names'][$card['name']]['id'] ?? null);
            $cards[] = [
                'oracle_id' => $oracleId,
                'name' => $oracleId !== null ? ($known['ids'][$oracleId] ?? $known['names'][$card['name']]['name'] ?? $card['name']) : $card['name'],
                'in_deck' => $inDeck($oracleId),
            ];
        }

        return [
            'id' => $combo['id'],
            'url' => rtrim((string) config('cantrip.commander_spellbook.site_url'), '/').'/combo/'.rawurlencode($combo['id']).'/',
            'cards' => $cards,
            'requirements' => $combo['requirements'],
            'produces' => $combo['produces'],
            'popularity' => $combo['popularity'],
        ];
    }

    /**
     * The combos one card short whose missing cards could all be added: known
     * to the app and legal in the deck's format. One that misses nothing by
     * the app's reckoning — Commander Spellbook read a card as another — is
     * dropped too, rather than shown as held.
     *
     * @param  list<ReadCombo>  $combos
     * @return list<ReadCombo>
     */
    private static function addable(array $combos, Deck $deck): array
    {
        $missing = [];
        foreach ($combos as $combo) {
            foreach ($combo['cards'] as $card) {
                if (! $card['in_deck'] && $card['oracle_id'] !== null) {
                    $missing[$card['oracle_id']] = true;
                }
            }
        }
        $legal = $missing === []
            ? []
            : array_flip(OracleCard::query()->whereIn('id', array_keys($missing))->legalIn($deck->format)->pluck('id')->all());

        return array_values(array_filter($combos, function (array $combo) use ($legal): bool {
            $missing = array_filter($combo['cards'], fn (array $card): bool => ! $card['in_deck']);

            return $missing !== [] && array_all($missing, fn (array $card): bool => $card['oracle_id'] !== null && isset($legal[$card['oracle_id']]));
        }));
    }

    /**
     * The printing an add would put in the deck, per missing card: Quick
     * Add's rule for the owner, the newest printing for anyone else.
     *
     * @param  list<string>  $oracleIds
     * @return array<string, string> oracle id → printing id
     */
    private static function printingsToAdd(array $oracleIds, Deck $deck, ?User $viewer): array
    {
        if ($oracleIds === []) {
            return [];
        }

        $newest = DeckCardSearchService::fetchNewestPrintings($oracleIds);
        $free = $viewer !== null && $viewer->id === $deck->user_id
            ? DeckCollectionStatusService::freeCopiesForOracles($deck, $oracleIds)
            : [];

        $printings = [];
        foreach ($oracleIds as $oracleId) {
            $printingId = DeckCardSearchService::preferredPrintingId($free[$oracleId] ?? [], $newest[$oracleId]['id'] ?? null);
            if ($printingId !== null) {
                $printings[$oracleId] = $printingId;
            }
        }

        return $printings;
    }

    /**
     * Each card with the printing that pictures it, the popularity dropped.
     *
     * @param  list<ReadCombo>  $combos
     * @param  array<string, string>  $printings  oracle id → printing id
     * @return list<DeckCombo>
     */
    private static function pictured(array $combos, array $printings): array
    {
        $images = $printings === []
            ? collect()
            : DefaultCard::query()->whereIn('id', array_values(array_unique($printings)))->get(['id', 'card_image_0', 'card_image_1'])->keyBy('id');

        return array_map(function (array $combo) use ($printings, $images): array {
            unset($combo['popularity']);
            $combo['cards'] = array_map(function (array $card) use ($printings, $images): array {
                $printingId = $card['oracle_id'] !== null ? ($printings[$card['oracle_id']] ?? null) : null;
                $image = $printingId !== null ? $images->get($printingId) : null;

                return [
                    ...$card,
                    'default_card_id' => $image !== null ? $printingId : null,
                    'card_image_0' => $image?->card_image_0,
                    'card_image_1' => $image?->card_image_1,
                ];
            }, $combo['cards']);

            return $combo;
        }, $combos);
    }
}
