<?php

namespace App\Services\Scryfall;

use App\Enums\Scryfall\ScryfallSetType;

/**
 * Works out each set's main set — its regular cards, the set a collector
 * completes — from the printings of the default_cards bulk. Scryfall names
 * no main set: its printed size is the number printed on the cards
 * ("123/281"), which cards have not carried since 2023, which never existed
 * before collector numbers, and which on a Commander product counts only
 * its new cards.
 *
 * - Where Scryfall's printed size describes the set, the main set is the
 *   collector numbers 1 to it, whatever their printings look like. It does
 *   not on a Commander set, nor where it covers fewer than half of the
 *   set's regular cards (Jumpstart 2022: 51 of 834).
 * - Everywhere else the main set is the set's regular printings: no promo,
 *   no oversized card, no booster-fun, foil-treatment or product-promo type
 *   ({@see VARIANT_PROMO_TYPES}, every `…foil`), no borderless printing and
 *   no showcase, extended-art, etched or shattered-glass frame — a basic
 *   land excepted from those two — and, in a set sold in boosters, only the
 *   printings found in them (Foundations' starter-collection cards are not).
 *
 * A digital printing is never part of a main set.
 */
final class MainSetResolver
{
    /** Promo types that make a printing a special version of a card; every `…foil` type does too. */
    public const VARIANT_PROMO_TYPES = [
        'boosterfun', 'bundle', 'buyabox', 'boxtopper', 'planeswalkerdeck', 'starterdeck', 'themepack',
        'intropack', 'brawldeck', 'thick', 'stamped', 'serialized', 'headliner', 'poster', 'concept',
        'portrait', 'scroll', 'japanshowcase', 'doubleexposure', 'dossier', 'magnified', 'ravnicacity',
        'draculaseries', 'textured', 'stepandcompleat', 'oilslick', 'neonink', 'invisibleink',
        'doublerainbow', 'sldbonus', 'gilded', 'embossed', 'glossy', 'vault', 'schinesealtart',
    ];

    /** Frame effects that make a printing a special version of a card. */
    public const VARIANT_FRAMES = ['showcase', 'extendedart', 'etched', 'shatteredglass'];

    /** The longest collector-number prefix read as one number. */
    public const SLOT_DIGITS = 6;

    /** Set types sold in boosters, whose printings outside them are no part of the main set. */
    private const BOOSTER_SET_TYPES = [
        ScryfallSetType::Expansion,
        ScryfallSetType::Core,
        ScryfallSetType::Masters,
        ScryfallSetType::DraftInnovation,
        ScryfallSetType::Funny,
    ];

    private const REGULAR = 1;

    private const IN_BOOSTERS = 2;

    private const DIGITAL = 4;

    /**
     * Set id → printing id → its flags (one digit, {@see REGULAR} …) and
     * slot, as one short string: a walk holds every printing of the bulk.
     *
     * @var array<string, array<string, string>>
     */
    private array $printingsBySet = [];

    /**
     * Record a printing of the bulk.
     *
     * @param  array<string, mixed>  $card  A card object of the default_cards bulk.
     */
    public function add(array $card): void
    {
        $flags = (self::isVariant($card) ? 0 : self::REGULAR)
            | (($card['booster'] ?? false) ? self::IN_BOOSTERS : 0)
            | (($card['digital'] ?? false) ? self::DIGITAL : 0);
        $this->printingsBySet[(string) $card['set_id']][(string) $card['id']] = $flags.self::slotOf((string) $card['collector_number']);
    }

    /**
     * The ids of every recorded printing that is part of its set's main set.
     *
     * @param  array<string, array{printed_size: int, set_type: string}>  $sets  set id → its printed size and type
     * @return list<string>
     */
    public function mainPrintingIds(array $sets): array
    {
        $ids = [];
        foreach ($this->printingsBySet as $setId => $printings) {
            if (! isset($sets[$setId])) {
                continue;
            }
            foreach ($this->mainOf($printings, $sets[$setId]['printed_size'], ScryfallSetType::tryFrom($sets[$setId]['set_type'])) as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether a printing is a special version of a card: a promo, an
     * oversized card, a booster-fun or foil treatment, a borderless or
     * showcase-like printing of a card other than a basic land.
     *
     * @param  array<string, mixed>  $card  A card object of the default_cards bulk.
     */
    public static function isVariant(array $card): bool
    {
        if (($card['promo'] ?? false) || ($card['oversized'] ?? false)) {
            return true;
        }
        foreach ($card['promo_types'] ?? [] as $type) {
            if (in_array($type, self::VARIANT_PROMO_TYPES, true) || str_ends_with((string) $type, 'foil')) {
                return true;
            }
        }
        if (preg_match('/\bBasic\b/', (string) ($card['type_line'] ?? '')) === 1) {
            return false;
        }

        return ($card['border_color'] ?? null) === 'borderless'
            || array_intersect($card['frame_effects'] ?? [], self::VARIANT_FRAMES) !== [];
    }

    /**
     * The number a collector number counts as in a main set: its leading
     * digits, so that letter variants (Unstable's 49a–49f) count once,
     * without leading zeros; a number that starts otherwise (★2, S1) or
     * names another set (The List's 2XM-1) as it is.
     */
    public static function slotOf(string $collectorNumber): string
    {
        return ! str_contains($collectorNumber, '-') && preg_match('/^[0-9]{1,'.self::SLOT_DIGITS.'}/', $collectorNumber, $match) === 1
            ? (string) (int) $match[0]
            : $collectorNumber;
    }

    /**
     * @param  array<string, string>  $printings  printing id → flags and slot
     * @return list<string>
     */
    private function mainOf(array $printings, int $printedSize, ?ScryfallSetType $type): array
    {
        $paper = [];
        foreach ($printings as $id => $printing) {
            $flags = (int) $printing[0];
            if (($flags & self::DIGITAL) === 0) {
                $paper[(string) $id] = ['flags' => $flags, 'slot' => substr($printing, 1)];
            }
        }
        $soldInBoosters = in_array($type, self::BOOSTER_SET_TYPES, true)
            && array_filter($paper, fn (array $printing): bool => ($printing['flags'] & self::IN_BOOSTERS) !== 0) !== [];
        $regular = array_filter(
            $paper,
            fn (array $printing): bool => ($printing['flags'] & self::REGULAR) !== 0
                && (! $soldInBoosters || ($printing['flags'] & self::IN_BOOSTERS) !== 0),
        );

        $printedSizeHolds = $printedSize > 0
            && $type !== ScryfallSetType::Commander
            && $printedSize * 2 >= count(array_unique(array_column($regular, 'slot')));
        if ($printedSizeHolds) {
            $regular = array_filter(
                $paper,
                fn (array $printing): bool => ctype_digit($printing['slot']) && (int) $printing['slot'] >= 1 && (int) $printing['slot'] <= $printedSize,
            );
        }

        return array_map('strval', array_keys($regular));
    }
}
