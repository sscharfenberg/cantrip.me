<?php

namespace App\Formats;

use App\Enums\CardFormat;
use App\Enums\CardLegality;
use App\Enums\Scryfall\ScryfallRarity;
use App\Formats\Capabilities\AddCopyFailure;
use App\Formats\Capabilities\AddCopyResult;
use App\Formats\Capabilities\CompanionPlacement;
use App\Models\OracleCard;
use App\Services\CommandZoneService;

/**
 * A FormatProfile describes the construction rules of a Magic: The Gathering format.
 *
 * Legality of individual cards is DATA (the `legalities` pivot table populated from
 * Scryfall) and is NOT expressed here. This class only models rules that cannot be
 * answered by a simple pivot lookup: deck size, copy limits, singleton, commander,
 * color identity, companion placement, and pool overlays.
 *
 * Subclasses override only what differs from the Constructed defaults.
 */
abstract class FormatProfile
{
    /** Basic land names exempt from the singleton / max-copies rules. */
    public const BASIC_LANDS = [
        'Plains', 'Island', 'Swamp', 'Mountain', 'Forest', 'Wastes',
        'Snow-Covered Plains', 'Snow-Covered Island', 'Snow-Covered Swamp',
        'Snow-Covered Mountain', 'Snow-Covered Forest', 'Snow-Covered Wastes',
    ];

    public function __construct(public readonly CardFormat $format) {}

    /** Minimum cards in the main deck. */
    public function minDeckSize(): int
    {
        return 60;
    }

    /**
     * Maximum cards in the main deck (null = unlimited). A legality rule only —
     * adding past it is allowed, see {@see canAddCopy()}.
     */
    public function maxDeckSize(): ?int
    {
        return null;
    }

    /** Maximum number of cards in the sideboard. */
    public function maxSideboardSize(): int
    {
        return 15;
    }

    /** Maximum copies of a non-basic card allowed in the deck. */
    public function maxCopies(): int
    {
        return 4;
    }

    /** Whether the format requires a designated commander. */
    public function requiresCommander(): bool
    {
        return false;
    }

    /** Maximum number of commanders allowed (1 = solo, 2 = partner pairs). */
    public function maxCommanders(): int
    {
        return 0;
    }

    /** Whether cards in the deck must obey the commander's color identity. */
    public function enforcesColorIdentity(): bool
    {
        return false;
    }

    /**
     * Whether the format has a signature spell slot (Oathbreaker) — one per
     * Oathbreaker, so a partner pair has two.
     */
    public function hasSignatureSpell(): bool
    {
        return false;
    }

    /** Where a companion sits (sideboard vs. outside-the-deck). */
    public function companionPlacement(): CompanionPlacement
    {
        return CompanionPlacement::Sideboard;
    }

    /** Whether the Magic "Companion" keyword mechanic is usable in this format. */
    public function allowsCompanion(): bool
    {
        return true;
    }

    /**
     * Whether the format uses the Wizards "Game Changer" list (the bracket
     * system's restricted-power overlay). Drives the per-card GC badge in
     * the deck UI; ignored when false. Currently only the official
     * Commander format opts in.
     */
    public function usesGameChangerList(): bool
    {
        return false;
    }

    /**
     * Oracle names of companions that are format-banned from the companion slot.
     *
     * @return array<int, string>
     */
    public function bannedAsCompanion(): array
    {
        return [];
    }

    /**
     * Oracle names of cards that are format-banned from the command zone but
     * still allowed in the 99 — Scryfall doesn't ship this distinction
     * structurally (it's only mentioned in the rulings), so it's an overlay
     * here. Empty list = the format has no commander-only ban list.
     *
     * @return array<int, string>
     */
    public function bannedAsCommander(): array
    {
        return [];
    }

    /**
     * What Scryfall's `restricted` legality means in this format. Vintage's
     * meaning is the default: one copy at most. Duel Commander uses it for
     * cards banned as commander but legal in the 99.
     */
    public function restrictedMeansBannedAsCommander(): bool
    {
        return false;
    }

    /**
     * The limit a card sets for itself here, replacing {@see maxCopies()}:
     * its own "up to seven cards named Seven Dwarves", or one copy of a card
     * restricted in this format — unless restricted means banned as commander
     * here. Null when the format's limit applies. {@see canAddCopy()} enforces
     * the same limits; this is what the deck page's −/+ and Quick Add read.
     *
     * @param  CardLegality|null  $legality  the card's legality in this format
     */
    public function ownCopyLimit(OracleCard $card, ?CardLegality $legality): ?int
    {
        return $card->namedCopyLimit()
            ?? ($legality === CardLegality::Restricted && ! $this->restrictedMeansBannedAsCommander() ? 1 : null);
    }

    /**
     * The rarity the command zone's cards must have been printed at, or null
     * when the format sets none. Pauper Commander's is uncommon: its
     * commander is an uncommon creature, Vehicle or Spacecraft, legendary or
     * not, and a Background beside it must be uncommon too. Scryfall's
     * legality for such a format describes the rest of the deck only — the
     * uncommon creatures that lead a Pauper Commander deck are `not_legal`
     * there — so the command zone is judged by this rarity and the format's
     * bans instead. See {@see CommandZoneService}.
     */
    public function commanderRarity(): ?ScryfallRarity
    {
        return null;
    }

    /**
     * Whether a legendary planeswalker may be the commander, besides the
     * legendary creatures and "can be your commander" cards every commander
     * format accepts.
     */
    public function planeswalkersCanCommand(): bool
    {
        return false;
    }

    /**
     * Pool overlay hook. Return false for cards that are legal per the pivot but
     * should still be excluded (house bans, Canadian Highlander points, etc.).
     *
     * Default implementation trusts the `legalities` pivot and returns true.
     */
    public function isInPool(OracleCard $card): bool
    {
        return true;
    }

    /**
     * Stateless check whether one more copy of `$card` may be added.
     *
     * Caller supplies the current copy count of this card so the profile does
     * not need to touch the database.
     *
     * The deck size is deliberately NOT checked. Plenty of players build by
     * piling far more cards than the format allows into the deck and cutting
     * down from there, so {@see maxDeckSize()} never refuses an add — an
     * oversized deck is reported by DeckValidator's `deck_size_max` violation
     * instead, which the legality panel turns into a "cut N cards" hint.
     *
     * `$legality` is the card's legality in this format, when the caller has
     * it: a restricted card (Vintage) is limited to one copy. A card naming
     * its own limit ("up to seven cards named …") is held to that instead of
     * the format's, singleton included.
     */
    public function canAddCopy(OracleCard $card, int $currentCopies, ?CardLegality $legality = null): AddCopyResult
    {
        if (! $this->isInPool($card)) {
            return AddCopyResult::denied(AddCopyFailure::NotInPool);
        }

        if ($this->isBasicLand($card)) {
            return AddCopyResult::allowed();
        }

        if ($card->hasUnlimitedCopiesRule()) {
            return AddCopyResult::allowed();
        }

        $namedLimit = $card->namedCopyLimit();
        if ($namedLimit !== null) {
            return $currentCopies >= $namedLimit
                ? AddCopyResult::denied(AddCopyFailure::ExceedsMaxCopies)
                : AddCopyResult::allowed();
        }

        if ($this->maxCopies() === 1 && $currentCopies >= 1) {
            return AddCopyResult::denied(AddCopyFailure::ViolatesSingleton);
        }

        if ($legality === CardLegality::Restricted && ! $this->restrictedMeansBannedAsCommander() && $currentCopies >= 1) {
            return AddCopyResult::denied(AddCopyFailure::ExceedsMaxCopies);
        }

        if ($currentCopies >= $this->maxCopies()) {
            return AddCopyResult::denied(AddCopyFailure::ExceedsMaxCopies);
        }

        return AddCopyResult::allowed();
    }

    protected function isBasicLand(OracleCard $card): bool
    {
        return in_array($card->name, self::BASIC_LANDS, true);
    }

    /**
     * Capability flags serialized for the frontend. Vue templates switch on these
     * flags rather than format names — keeps UI logic out of the client.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format' => $this->format->value,
            'minDeckSize' => $this->minDeckSize(),
            'maxDeckSize' => $this->maxDeckSize(),
            'maxSideboardSize' => $this->maxSideboardSize(),
            'maxCopies' => $this->maxCopies(),
            'isSingleton' => $this->maxCopies() === 1,
            'requiresCommander' => $this->requiresCommander(),
            'maxCommanders' => $this->maxCommanders(),
            'enforcesColorIdentity' => $this->enforcesColorIdentity(),
            'hasSignatureSpell' => $this->hasSignatureSpell(),
            'companionPlacement' => $this->companionPlacement()->value,
            'allowsCompanion' => $this->allowsCompanion(),
            'bannedAsCompanion' => $this->bannedAsCompanion(),
            'bannedAsCommander' => $this->bannedAsCommander(),
            'usesGameChangerList' => $this->usesGameChangerList(),
        ];
    }
}
