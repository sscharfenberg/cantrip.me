<?php

namespace App\Enums;

/**
 * Where a deck card sits. The maybeboard is a scratch pile beside the deck,
 * not part of it: no rule, count, stat, worth or claim reads its cards
 * ({@see isPartOfTheDeck()}), only the owner's collection availability.
 */
enum DeckZone: string
{
    case Main = 'main';
    case Side = 'side';
    case Maybe = 'maybe';
    case Command = 'command';
    case Companion = 'companion';

    /** False for the maybeboard, whose cards are candidates, not cards of the deck. */
    public function isPartOfTheDeck(): bool
    {
        return $this !== self::Maybe;
    }
}
