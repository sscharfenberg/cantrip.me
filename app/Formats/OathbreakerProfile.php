<?php

namespace App\Formats;

/**
 * Oathbreaker: 60-card singleton with a planeswalker commander ("oathbreaker")
 * and an instant/sorcery signature spell bound to it.
 *
 * An Oathbreaker with a partner ability (Will Kenrith's "Partner with Rowan
 * Kenrith", plain Partner) may share the command zone with a second
 * planeswalker it pairs with. Each Oathbreaker brings its own signature
 * spell, inside its own colour identity — four command-zone cards, all of
 * them among the 60. The deck's colour identity is both Oathbreakers'.
 */
class OathbreakerProfile extends CommanderProfile
{
    public function minDeckSize(): int
    {
        return 60;
    }

    public function maxDeckSize(): ?int
    {
        return 60;
    }

    /** An Oathbreaker and the partner Oathbreaker it pairs with. */
    public function maxCommanders(): int
    {
        return 2;
    }

    public function hasSignatureSpell(): bool
    {
        return true;
    }

    public function allowsCompanion(): bool
    {
        return false;
    }

    public function bannedAsCompanion(): array
    {
        return [];
    }
}
