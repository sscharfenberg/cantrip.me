<?php

namespace App\Companions;

use App\Models\Deck;
use App\Models\OracleCard;

/**
 * Jegantha, the Wellspring — "No card in your starting deck has more than one
 * of the same mana symbol in its mana cost."
 *
 * Per the card's ruling, the rule "compares the exact symbols": any symbol
 * twice breaks it, `{X}{X}{R}` and `{R/G}{R/G}` as much as `{R}{R}` —
 * generic, colorless, snow and variable symbols included. Different
 * symbols never collide, so `{R}{R/G}` and `{W}{W/P}` pass.
 *
 * The halves of a split card are checked independently: `{R}` on one half
 * and `{R}` on the other is still legal. A double-faced card is judged by
 * its front face, the only one it has in a deck.
 */
final class JeganthaProfile extends CompanionProfile
{
    /**
     * {@inheritDoc}
     */
    public function messageKey(): string
    {
        return 'jegantha';
    }

    /**
     * Flag each starting-deck card whose mana cost repeats a symbol.
     */
    public function validate(Deck $deck): ?array
    {
        $ids = [];
        foreach ($this->startingDeckCards($deck) as $deckCard) {
            if ($this->violates($deckCard->oracleCard)) {
                $ids[] = $deckCard->id;
            }
        }

        return $ids === [] ? null : ['card_ids' => $ids];
    }

    public function failsAddingCard(Deck $deck, OracleCard $card): bool
    {
        return $this->violates($card);
    }

    /**
     * True when any single deck face of the card breaks the rule. The halves
     * of a split card are checked independently, so `{R}` on one half and
     * `{R}` on the other still passes.
     */
    private function violates(OracleCard $card): bool
    {
        foreach ($this->manaCosts($card) as $cost) {
            if ($this->faceViolates($cost)) {
                return true;
            }
        }

        return false;
    }

    /** Whether one face's mana cost holds any symbol more than once. */
    private function faceViolates(string $manaCost): bool
    {
        preg_match_all('/\{[^}]+}/', $manaCost, $matches);

        return count($matches[0]) !== count(array_unique($matches[0]));
    }
}
