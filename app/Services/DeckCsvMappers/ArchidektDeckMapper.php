<?php

namespace App\Services\DeckCsvMappers;

use App\Contracts\DeckCsvRowMapper;
use App\Services\CsvMappers\ArchidektMapper;
use App\Services\DeckCardWriter;

/**
 * Deck-CSV row mapper for Archidekt deck exports.
 *
 * Required columns the user must enable in Archidekt's export UI:
 * Quantity, Name, Edition Code, Collector Number, Category, Scryfall ID
 * (plus "Include header line as first line").
 *
 * Archidekt only carries one structured signal beyond the card list:
 * the Category column. We special-case these values (case-insensitive):
 *
 *  - `Commander` — the row is treated as a command-zone entry. The first
 *    becomes the commander, a second the partner
 *    ({@see DeckCardWriter}).
 *  - `Sideboard` and `Maybeboard` — Archidekt's own boards: the row goes
 *    to that zone, without a custom category.
 *  - The eight primary card types (Creature, Artifact, Enchantment,
 *    Instant, Sorcery, Land, Planeswalker, Battle) — these mirror the
 *    deck UI's built-in groups, so we drop them on import to avoid
 *    creating redundant custom categories.
 *
 * Anything else lands as a custom category verbatim.
 *
 * The optional Finish (`Normal` / `Foil` / `Etched`) and Language (`EN`,
 * `DE`, `JP`, … — the collection export's codes,
 * {@see ArchidektMapper::LANGUAGE_MAP}) columns, when enabled, become the
 * deck card's plan for its copies; values cantrip.me doesn't know are
 * ignored.
 */
class ArchidektDeckMapper implements DeckCsvRowMapper
{
    /**
     * Categories that map to the built-in deck-page groups. Stored
     * lowercase so the comparison is case-insensitive.
     *
     * @var array<int, string>
     */
    private const DEFAULT_TYPE_CATEGORIES = [
        'creature',
        'planeswalker',
        'battle',
        'artifact',
        'enchantment',
        'instant',
        'sorcery',
        'land',
    ];

    public function requiredHeaders(): array
    {
        return ['quantity', 'name', 'edition code', 'collector number', 'scryfall id'];
    }

    public function readColumns(): array
    {
        return [
            'quantity' => 'quantity',
            'name' => 'name',
            'edition code' => 'set_code',
            'collector number' => 'number',
            'scryfall id' => 'scryfall_id',
            'category' => 'category_zone',
            'finish' => 'finish',
            'language' => 'language',
        ];
    }

    public function mapRow(array $row): ?array
    {
        $quantity = (int) ($row['quantity'] ?? 0);
        if ($quantity < 1) {
            return null;
        }

        $category = trim($row['category'] ?? '');
        $categoryLower = strtolower($category);

        $role = $categoryLower === 'commander' ? 'commander' : 'card';
        $zone = match ($categoryLower) {
            'sideboard' => 'side',
            'maybeboard' => 'maybe',
            default => 'main',
        };

        $persistedCategory = null;
        if ($role === 'card' && $zone === 'main' && $category !== '' && ! in_array($categoryLower, self::DEFAULT_TYPE_CATEGORIES, true)) {
            $persistedCategory = $category;
        }
        $language = strtoupper(trim($row['language'] ?? ''));

        return [
            'role' => $role,
            'scryfall_id' => trim($row['scryfall id'] ?? '') ?: null,
            'set_code' => strtolower(trim($row['edition code'] ?? '')),
            'collector_number' => trim($row['collector number'] ?? ''),
            'name' => trim($row['name'] ?? ''),
            'quantity' => $quantity,
            'zone' => $zone,
            'category' => $persistedCategory,
            'is_partner' => false,
            'card_stack_ids' => [],
            'finish' => match (strtolower(trim($row['finish'] ?? ''))) {
                'foil' => 'foil',
                'etched' => 'etched',
                'normal', 'nonfoil' => 'nonfoil',
                default => null,
            },
            'language' => ArchidektMapper::LANGUAGE_MAP[$language] ?? (strtolower($language) ?: null),
        ];
    }
}
