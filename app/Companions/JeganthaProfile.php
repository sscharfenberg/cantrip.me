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
 * A split card is judged by its combined mana cost: outside the stack its
 * mana cost is that of both halves together, and an effect that looks at
 * the symbols sees each half's symbols (CR 709.4b). So Fire // Ice
 * (`{1}{R}` and `{1}{U}`) has `{1}` twice and breaks the rule. A
 * double-faced card, an adventurer and a flip card are judged by their
 * front face, normal characteristics and unflipped half — the only ones
 * they have in a deck (CR 712.6a, 716.4, 710.2).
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
     * True when the card's mana cost in the deck holds any symbol more than
     * once — for a split card, the symbols of both halves together.
     */
    private function violates(OracleCard $card): bool
    {
        preg_match_all('/\{[^}]+}/', implode('', $this->manaCosts($card)), $matches);

        return count($matches[0]) !== count(array_unique($matches[0]));
    }
}
