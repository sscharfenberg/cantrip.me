<?php

namespace App\Services\DeckCsvMappers;

use App\Contracts\DeckCsvRowMapper;
use App\Enums\DeckCardRole;
use App\Services\CsvCell;
use App\Services\DeckCsvExportService;

/**
 * Deck-CSV row mapper for cantrip.me's own export format. Round-trips
 * the columns produced by {@see DeckCsvExportService}:
 * Role, Deck Card ID, Scryfall ID, Name, Edition, Collector Number,
 * Count, Zone, Category, Is Partner, Card Stack ID, Finish, Language,
 * Proxy. The last three are optional — files exported before they
 * existed import with the deck's defaults.
 *
 * `Deck Card ID` is intentionally ignored on import — replace mode
 * wipes existing deck_cards and mints fresh UUIDs, so the source-side
 * id has no destination-side meaning. The column survives in the file
 * for future "patch existing rows" semantics.
 */
class CantripDeckMapper implements DeckCsvRowMapper
{
    /** The zones a row names; any other value is the main deck. */
    public const ZONES = ['main', 'side', 'maybe'];

    public function requiredHeaders(): array
    {
        return ['role', 'scryfall id', 'name', 'count'];
    }

    public function readColumns(): array
    {
        return [
            'role' => 'role',
            'scryfall id' => 'scryfall_id',
            'name' => 'name',
            'count' => 'quantity',
            'edition' => 'set_code',
            'collector number' => 'number',
            'zone' => 'zone',
            'category' => 'category',
            'is partner' => 'partner',
            'finish' => 'finish',
            'language' => 'language',
            'proxy' => 'proxy',
            'card stack id' => 'claims',
        ];
    }

    public function mapRow(array $row): ?array
    {
        $role = strtolower(trim($row['role'] ?? ''));
        // Accept the explicit role names emitted by the post-consolidation
        // export (`partner`, `signature_spell`, `partner_signature_spell`)
        // alongside the legacy `commander` / `companion` / `card` strings.
        // Every command-zone role routes through the same downstream logic
        // in DeckCsvImportService.
        if ($role !== 'card' && DeckCardRole::tryFrom($role) === null) {
            return null;
        }

        $quantity = (int) ($row['count'] ?? 0);
        if ($quantity < 1) {
            return null;
        }

        $zone = strtolower(trim($row['zone'] ?? ''));
        if (! in_array($zone, self::ZONES, true)) {
            $zone = 'main';
        }

        $category = CsvCell::untext(trim($row['category'] ?? ''));

        $stackIdsRaw = trim($row['card stack id'] ?? '');
        $stackIds = $stackIdsRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $stackIdsRaw))));

        return [
            'role' => $role,
            'scryfall_id' => trim($row['scryfall id'] ?? '') ?: null,
            'set_code' => strtolower(trim($row['edition'] ?? '')),
            'collector_number' => trim($row['collector number'] ?? ''),
            'name' => CsvCell::untext(trim($row['name'] ?? '')),
            'quantity' => $quantity,
            'zone' => $zone,
            'category' => $category !== '' ? $category : null,
            'is_partner' => strtolower(trim($row['is partner'] ?? '')) === 'true',
            'card_stack_ids' => $stackIds,
            'finish' => strtolower(trim($row['finish'] ?? '')) ?: null,
            'language' => strtolower(trim($row['language'] ?? '')) ?: null,
            'proxy' => isset($row['proxy']) && trim($row['proxy']) !== ''
                ? strtolower(trim($row['proxy'])) === 'true'
                : null,
        ];
    }
}
