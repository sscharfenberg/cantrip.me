<?php

namespace App\Http\Resources\PublicApi;

use App\Models\CardStack;
use App\Models\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A public container as the public API (`GET /api/v1/containers/{id}`) answers it, with one page
 * of its cards, field by field in docs/api.md — change both together.
 *
 * What the container's page shows a guest, and less: nothing about the owner (no name, no id),
 * no prices or worth, and nothing about decks — a card stack's claims would tell which of the
 * owner's decks, private ones too, hold it. Each card is a card stack: its printing by both of its
 * Scryfall ids, how many copies, and the copies' finish, language, condition and proxy flag.
 *
 * @property Container $resource
 */
class PublicContainerResource extends JsonResource
{
    /**
     * @param  Collection<int, CardStack>  $stacks  The page's card stacks, with their card's name,
     *                                              oracle id, collector number and set code.
     */
    public function __construct(Container $container, private readonly Collection $stacks)
    {
        parent::__construct($container);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $container = $this->resource;
        $stacksChanged = $container->card_stacks_max_updated_at === null ? null : Carbon::parse($container->card_stacks_max_updated_at);
        $lastChange = collect([$container->updated_at, $stacksChanged])->filter()->max();

        return [
            'id' => $container->id,
            'name' => $container->name,
            'type' => $container->type->value,
            'custom_type' => $container->custom_type === '' ? null : $container->custom_type,
            'description' => $container->description === '' ? null : $container->description,
            'url' => route('container.show', $container->id),
            'updated_at' => $lastChange?->toIso8601ZuluString(),
            'card_count' => (int) $container->card_stacks_sum_amount,
            'cards' => $this->stacks->map(fn (CardStack $stack): array => self::card($stack))->values()->all(),
        ];
    }

    /**
     * One card stack as the API names a card.
     *
     * @return array{name: string, quantity: int, scryfall_oracle_id: string|null, scryfall_card_id: string, set: string|null, collector_number: string|null, finish: string, language: string, condition: string|null, proxy: bool}
     */
    private static function card(CardStack $stack): array
    {
        return [
            'name' => (string) $stack->getAttribute('card_name'),
            'quantity' => (int) $stack->amount,
            'scryfall_oracle_id' => $stack->getAttribute('card_oracle_id'),
            'scryfall_card_id' => $stack->default_card_id,
            'set' => $stack->getAttribute('card_set_code'),
            'collector_number' => $stack->getAttribute('card_collector_number'),
            'finish' => $stack->finish->label(),
            'language' => $stack->language->value,
            'condition' => $stack->condition?->value,
            'proxy' => (bool) $stack->proxy,
        ];
    }
}
