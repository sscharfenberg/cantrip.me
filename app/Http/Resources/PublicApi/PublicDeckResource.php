<?php

namespace App\Http\Resources\PublicApi;

use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * A public deck as the public API (`GET /api/v1/decks/{id}`) answers it,
 * field by field in docs/api.md — change both together.
 *
 * Only what the deck page shows a guest, and less: nothing about the owner
 * (no name, no id) or their collection (no claims, coverage, availability,
 * deckbox or containers), and no worth. A card's finish and proxy flag are
 * the deck's plan for it, never those of a copy the owner holds. Cards are
 * identified by both their Scryfall ids — the card's oracle id and the
 * printing's card id — so another site matches them without guessing from
 * a name; images are left to the caller (Scryfall serves them).
 *
 * @property Deck $resource
 */
class PublicDeckResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $deck = $this->resource;
        /** @var Collection<int, DeckCard> $rows */
        $rows = $deck->deckCards;
        /** @var array<string, string> $categories */
        $categories = $deck->categories->pluck('name', 'id')->all();
        $card = fn (DeckCard $row): array => self::card($row, $categories);
        $role = fn (DeckCardRole $role): ?array => ($row = $rows->first(fn (DeckCard $row): bool => $row->role === $role)) === null
            ? null
            : $card($row);
        $zone = fn (DeckZone $zone): array => $rows
            ->filter(fn (DeckCard $row): bool => $row->zone === $zone)
            ->map($card)
            ->sortBy([['name', 'asc'], ['scryfall_card_id', 'asc']])
            ->values()
            ->all();
        $lastChange = collect([$deck->updated_at, $rows->max('updated_at')])->filter()->max();

        return [
            'id' => $deck->id,
            'name' => $deck->name,
            'format' => $deck->format->value,
            'description' => $deck->description === '' ? null : $deck->description,
            'colors' => $deck->colors === null || $deck->colors === '' ? [] : str_split($deck->colors),
            'bracket' => $deck->bracket,
            'url' => route('decks.show', $deck->id),
            'updated_at' => $lastChange?->toIso8601ZuluString(),
            'command_zone' => [
                'commander' => $role(DeckCardRole::Commander),
                'partner' => $role(DeckCardRole::Partner),
                'signature_spell' => $role(DeckCardRole::SignatureSpell),
                'partner_signature_spell' => $role(DeckCardRole::PartnerSignatureSpell),
                'companion' => $role(DeckCardRole::Companion),
            ],
            'main' => $zone(DeckZone::Main),
            'sideboard' => $zone(DeckZone::Side),
            'maybeboard' => $zone(DeckZone::Maybe),
        ];
    }

    /**
     * One deck row as the API names a card.
     *
     * @param  array<string, string>  $categories  Category id → name.
     * @return array{name: string|null, quantity: int, scryfall_oracle_id: string, scryfall_card_id: string, set: string|null, collector_number: string|null, finish: string, proxy: bool, category: string|null}
     */
    private static function card(DeckCard $row, array $categories): array
    {
        return [
            'name' => $row->oracleCard?->name,
            'quantity' => $row->quantity,
            'scryfall_oracle_id' => $row->oracle_card_id,
            'scryfall_card_id' => $row->default_card_id,
            'set' => $row->defaultCard?->set?->code,
            'collector_number' => $row->defaultCard?->collector_number,
            'finish' => $row->finish->label(),
            'proxy' => (bool) $row->proxy,
            'category' => $row->category_id === null ? null : ($categories[$row->category_id] ?? null),
        ];
    }
}
