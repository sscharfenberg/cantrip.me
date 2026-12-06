<?php

namespace App\Enums;

/**
 * Optional secondary classification of a deck_card row, orthogonal to
 * {@see DeckZone}. Most rows have role=null (mainboard / sideboard /
 * maybeboard cards). Special slots get a role:
 *
 *  - Commander              — the deck's primary commander (Oathbreaker:
 *                             the Oathbreaker).
 *  - Partner                — the second command-zone slot (Partner
 *                             mechanic, Choose-a-Background, Friends
 *                             Forever — the mechanic-specific label is
 *                             rendered from the card's type line, not
 *                             stored here; Oathbreaker: the partner
 *                             Oathbreaker).
 *  - SignatureSpell         — Oathbreaker's spell slot: the signature
 *                             spell of the Oathbreaker.
 *  - PartnerSignatureSpell  — the signature spell of the partner
 *                             Oathbreaker, inside that one's colours.
 *  - Companion              — the Magic "Companion" sideboard card.
 *
 * Enforced as `UNIQUE(deck_id, role)` at the schema level so a deck
 * never has two commanders, two partners, two signature spells of one
 * Oathbreaker, or two companions. Multiple NULL rows are allowed
 * (mainboard / sideboard).
 */
enum DeckCardRole: string
{
    case Commander = 'commander';
    case Partner = 'partner';
    case SignatureSpell = 'signature_spell';
    case PartnerSignatureSpell = 'partner_signature_spell';
    case Companion = 'companion';

    /**
     * All command-zone roles. Used by query scopes / validators that
     * need to address "any card in the command zone" without enumerating
     * each role.
     *
     * @return array<DeckCardRole>
     */
    public static function commandZone(): array
    {
        return [self::Commander, self::Partner, self::SignatureSpell, self::PartnerSignatureSpell];
    }

    /** One of Oathbreaker's signature spells — the Oathbreaker's or its partner's. */
    public function isSignatureSpell(): bool
    {
        return $this === self::SignatureSpell || $this === self::PartnerSignatureSpell;
    }

    /**
     * The role of the card a signature spell belongs to: the Oathbreaker
     * for its spell, the partner Oathbreaker for the partner's spell. Null
     * for every other role.
     */
    public function oathbreakerRole(): ?self
    {
        return match ($this) {
            self::SignatureSpell => self::Commander,
            self::PartnerSignatureSpell => self::Partner,
            default => null,
        };
    }

    /**
     * Where the role's card sits in the command zone as the deck shows it:
     * the commander, its signature spell, the partner, the partner's
     * signature spell — each Oathbreaker beside its own spell — and the
     * companion last.
     */
    public function commandZoneOrder(): int
    {
        return match ($this) {
            self::Commander => 0,
            self::SignatureSpell => 1,
            self::Partner => 2,
            self::PartnerSignatureSpell => 3,
            self::Companion => 4,
        };
    }

    /**
     * {@see commandZoneOrder()} as an SQL `CASE` over a `role` column, for
     * queries that sort command-zone rows.
     */
    public static function commandZoneOrderSql(string $column = 'role'): string
    {
        $arms = implode(' ', array_map(
            fn (self $role): string => "WHEN '{$role->value}' THEN {$role->commandZoneOrder()}",
            self::cases(),
        ));

        return "CASE {$column} {$arms} ELSE 9 END";
    }
}
