<?php

namespace App\Services\DeckHistory;

use App\Models\Deck;

/**
 * The decks made while the current request runs, as {@see Deck}'s `created` event
 * names them — so a request that makes a deck gives that deck, and only that one, its first
 * history entry, whatever another request of the same user makes meanwhile.
 */
final class NewDecks
{
    /** @var list<string> */
    private array $ids = [];

    public function add(string $deckId): void
    {
        $this->ids[] = $deckId;
    }

    /**
     * The ids collected since the last {@see self::forget()}.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->ids;
    }

    public function forget(): void
    {
        $this->ids = [];
    }
}
