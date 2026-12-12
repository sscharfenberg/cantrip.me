<?php

namespace App\Services;

use App\Enums\ContainerVisibility;
use App\Enums\DeckState;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Copies a deck into a new deck owned by the user who asked: the owner trying
 * a variant, or anyone starting their own deck from a public one.
 *
 * The copy takes what the deck page shows: name (with a "(copy)" suffix),
 * description, format, bracket, colours, rulebreaker colour, hero printing,
 * the custom groups, and every card row with its zone, role, group, printing,
 * quantity and plan (finish, language, proxy). The command zone is copied as
 * it is, unchecked, as the edit form keeps an older pick: whatever the copy
 * breaks, its legality panel reports ({@see DeckValidator}).
 *
 * It leaves out what belongs to the original's physical cards: claims
 * (a variant claiming the original's copies would make both decks report the
 * same cards) and the deckbox (two decks in one deckbox would both hold its
 * cards). The copy starts planned and private. It keeps the collection mode
 * when the owner copies their own deck; a copy of someone else's deck gets
 * the default.
 */
final class DeckDuplicateService
{
    public static function duplicate(Deck $source, User $user): Deck
    {
        return DB::transaction(function () use ($source, $user): Deck {
            $isOwnDeck = $source->user_id === $user->id;

            $copy = Deck::create([
                'user_id' => $user->id,
                'name' => self::copyName($source->name),
                'description' => $source->description,
                'format' => $source->format,
                'visibility' => ContainerVisibility::Private,
                'state' => DeckState::Planned,
                'colors' => $source->colors,
                'rulebreaker_color' => $source->rulebreaker_color,
                'bracket' => $source->bracket,
                'default_card_id' => $source->default_card_id,
                'collection_mode' => $isOwnDeck ? $source->collection_mode : (new Deck)->collection_mode,
            ]);

            $categoryIds = [];
            foreach ($source->categories()->orderBy('name')->get() as $category) {
                $categoryIds[$category->id] = DeckCategory::create([
                    'deck_id' => $copy->id,
                    'name' => $category->name,
                ])->id;
            }

            $rows = $source->deckCards()->orderBy('created_at')->orderBy('id')->get();
            foreach ($rows as $row) {
                DeckCard::create([
                    'deck_id' => $copy->id,
                    'oracle_card_id' => $row->oracle_card_id,
                    'default_card_id' => $row->default_card_id,
                    'category_id' => $row->category_id !== null ? $categoryIds[$row->category_id] ?? null : null,
                    'zone' => $row->zone,
                    'role' => $row->role,
                    'quantity' => $row->quantity,
                    ...$row->planAttributes(),
                ]);
            }

            return $copy;
        });
    }

    /**
     * "<name> (copy)" in the user's language, the original name shortened
     * until the whole fits the column.
     */
    public static function copyName(string $name): string
    {
        $copyName = __('decks.copy_name', ['name' => $name]);
        while (mb_strlen($copyName) > Deck::NAME_MAX && $name !== '') {
            $name = mb_rtrim(mb_substr($name, 0, -1));
            $copyName = __('decks.copy_name', ['name' => $name]);
        }

        return $copyName;
    }
}
