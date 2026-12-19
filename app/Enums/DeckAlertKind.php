<?php

namespace App\Enums;

/**
 * What the nightly Scryfall update changed about a card in a built deck (`deck_alerts.kind`).
 *
 * Two axes, each in both directions: a ban in the deck's format, and Wizards' Game Changer list
 * (only in formats that use it, `FormatProfile::usesGameChangerList()`). A newer change replaces an
 * older one on the same axis that is still showing (`DeckAlertService::record()`).
 */
enum DeckAlertKind: string
{
    case Banned = 'banned';
    case Unbanned = 'unbanned';
    case GameChanger = 'game_changer';
    case NoLongerGameChanger = 'no_longer_game_changer';

    /**
     * The kinds on the same axis as this one — the ones a newer alert of this kind replaces.
     *
     * @return list<self>
     */
    public function axis(): array
    {
        return match ($this) {
            self::Banned, self::Unbanned => [self::Banned, self::Unbanned],
            self::GameChanger, self::NoLongerGameChanger => [self::GameChanger, self::NoLongerGameChanger],
        };
    }
}
