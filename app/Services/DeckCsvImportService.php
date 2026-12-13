<?php

namespace App\Services;

use App\Contracts\DeckCsvRowMapper;
use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckImportSource;
use App\Formats\FormatProfile;
use App\Jobs\CleanupTempUploads;
use App\Models\Deck;
use App\Models\DefaultCard;
use App\Models\Set;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orchestrates deck CSV imports.
 *
 * The service is purely additive — it walks the CSV and writes
 * commanders / deck_cards / companion rows to the target deck without
 * ever wiping existing data. Callers are responsible for ensuring the
 * deck is in the right state before invoking import:
 *
 *  - **cantrip** path: the controller creates a brand-new deck so
 *    there is nothing to wipe.
 *  - **archidekt** path: the request rejects targets that already
 *    have deck_cards, so the deck is empty by the time we get here;
 *    commanders + companion (if previously set) are intentionally
 *    preserved because Archidekt's deck export doesn't carry them.
 *
 * A row whose role the deck's format has no slot for — a commander in a
 * Legacy deck, a signature spell outside Oathbreaker, a companion in
 * Oathbreaker — is imported as an ordinary main-deck card and listed in
 * `moved_rows`, so the file's roles never put a card where the format has
 * no place for it. A row whose slot the format has but another card already
 * holds — a third commander, a second companion — is skipped as
 * `slot_taken`.
 *
 * A cantrip file's `Card Stack ID`s are the claims of the deck it was
 * exported from. They are handed on as they stand; {@see DeckCardWriter}
 * re-claims only the stacks still free to claim — the deck owner's, claimed
 * by no deck, of the row's printing and within its count — so importing an
 * export beside its source deck leaves the source's claims where they are.
 *
 * The upload endpoint is shared with the collection import — both
 * flows POST to /collection/import/upload, which writes to the `tmp`
 * disk. The {@see CleanupTempUploads} job prunes that disk on
 * a 24h schedule regardless of which subsystem deposited the file, so
 * deck imports inherit the cleanup for free.
 */
class DeckCsvImportService
{
    /** The most copies one row may bring — the deck list import's limit too. */
    private const MAX_QUANTITY = 999;

    /**
     * @return array{
     *     imported: int,
     *     commanders: int,
     *     companion: int,
     *     skipped: int,
     *     skipped_rows: array<int, array{row: int, name: string, reason: string}>,
     *     moved_rows: array<int, array{row: int, name: string, reason: string}>,
     * }
     *
     * @throws ValidationException
     */
    public static function import(Deck $deck, string $filename, DeckImportSource $source): array
    {
        $mapper = $source->mapper();

        $handle = fopen(Storage::disk('tmp')->path($filename), 'r');

        $header = ImportFile::readHeader($handle);
        if ($header === null) {
            fclose($handle);
            throw ValidationException::withMessages([
                'filename' => [__('validation.custom.file.csv_not_parseable')],
            ]);
        }
        $headerRow = $header['headers'];
        $delimiter = $header['delimiter'];

        $headerMap = self::buildHeaderMap($headerRow);
        self::validateRequiredHeaders($mapper, $headerMap, $handle);

        $parsed = self::parseAllRows($handle, $mapper, $headerMap, $delimiter);
        fclose($handle);

        // Resolve every printing referenced in the file in one pass.
        $cardMap = self::bulkResolveCards($parsed['rows']);

        $validRows = [];
        $skipped = $parsed['skipped'];
        $skippedRows = $parsed['skipped_rows'];

        foreach ($parsed['rows'] as $row) {
            $cardId = self::resolvedCardId($cardMap, $row['mapped']);
            if (! $cardId) {
                $skipped++;
                $skippedRows[] = [
                    'row' => $row['line'],
                    'name' => $row['mapped']['name'] ?: '?',
                    'reason' => 'card_not_found',
                ];

                continue;
            }
            $row['default_card_id'] = $cardId;
            $validRows[] = $row;
        }

        // Resolve oracle_id for every printing — needed for deck_cards
        // and for commanders/companion. One bulk query keyed by the
        // already-resolved default_card.id.
        $oracleByDefault = $validRows === [] ? [] : DefaultCard::query()
            ->whereIn('id', array_values(array_unique(array_column($validRows, 'default_card_id'))))
            ->pluck('oracle_id', 'id')
            ->all();

        $profile = $deck->format->rules();
        $rows = [];
        $sourceRows = [];
        $movedRows = [];
        foreach ($validRows as $row) {
            $oracleId = $oracleByDefault[$row['default_card_id']] ?? null;
            if (! $oracleId) {
                continue;
            }
            $mapped = $row['mapped'];
            $source = ['row' => $row['line'], 'name' => $mapped['name'] ?: '?'];
            $sourceRows[] = $source;
            $missingSlot = self::slotTheFormatLacks($profile, $mapped['role']);
            if ($missingSlot !== null) {
                $movedRows[] = $source + ['reason' => $missingSlot];
                $mapped = ['role' => 'card', 'zone' => 'main', 'is_partner' => false] + $mapped;
            }
            $rows[] = [
                'oracle_card_id' => $oracleId,
                'default_card_id' => $row['default_card_id'],
                'role' => $mapped['role'],
                'is_partner' => (bool) $mapped['is_partner'],
                'zone' => $mapped['zone'],
                'quantity' => (int) $mapped['quantity'],
                'category' => $mapped['category'],
                'card_stack_ids' => $mapped['card_stack_ids'],
                'finish' => $mapped['finish'] ?? null,
                'language' => $mapped['language'] ?? null,
                'proxy' => $mapped['proxy'] ?? null,
            ];
        }

        $result = DeckCardWriter::write($deck, $rows);
        foreach ($result['left_out'] as $index) {
            $skipped++;
            $skippedRows[] = $sourceRows[$index] + ['reason' => 'slot_taken'];
        }

        DeckCardService::recalculateColors($deck);
        $deck->syncHeroImage();

        Storage::disk('tmp')->delete($filename);

        return [
            'imported' => $result['imported'],
            'commanders' => $result['commanders'],
            'companion' => $result['companion'],
            'skipped' => $skipped,
            'skipped_rows' => $skippedRows,
            'moved_rows' => $movedRows,
        ];
    }

    /**
     * Why the format has no place for a row's role — `no_command_zone`,
     * `no_signature_spell` or `no_companion` — or null when it has one (and
     * for an ordinary card).
     */
    private static function slotTheFormatLacks(FormatProfile $profile, string $role): ?string
    {
        return match (DeckCardRole::tryFrom($role)) {
            DeckCardRole::Commander, DeckCardRole::Partner => $profile->requiresCommander() ? null : 'no_command_zone',
            DeckCardRole::SignatureSpell, DeckCardRole::PartnerSignatureSpell => $profile->hasSignatureSpell() ? null : 'no_signature_spell',
            DeckCardRole::Companion => $profile->allowsCompanion() ? null : 'no_companion',
            null => null,
        };
    }

    /**
     * The format a deck file suggests by the roles it marks: an Oathbreaker
     * deck when it has a signature spell, a Commander deck when it has a
     * commander, nothing otherwise. Only a suggestion for the form — the
     * user picks the format, and a Brawl or Pauper Commander deck marks its
     * commander the same way.
     */
    public static function suggestFormat(string $content, DeckImportSource $source): ?CardFormat
    {
        $mapper = $source->mapper();
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $header = ImportFile::readHeader($handle);
        $roles = [];
        if ($header !== null) {
            $headerMap = self::buildHeaderMap($header['headers']);
            while (($rawRow = fgetcsv($handle, separator: $header['delimiter'], escape: '\\')) !== false) {
                if ($rawRow === [null]) {
                    continue;
                }
                $mapped = $mapper->mapRow(self::buildAssociativeRow($rawRow, $headerMap));
                if ($mapped !== null) {
                    $roles[$mapped['role']] = true;
                }
            }
        }
        fclose($handle);

        return match (true) {
            isset($roles[DeckCardRole::SignatureSpell->value]), isset($roles[DeckCardRole::PartnerSignatureSpell->value]) => CardFormat::Oathbreaker,
            isset($roles[DeckCardRole::Commander->value]), isset($roles[DeckCardRole::Partner->value]) => CardFormat::Commander,
            default => null,
        };
    }

    /**
     * @param  resource  $handle
     * @param  array<string, int>  $headerMap
     * @return array{rows: array<int, array{line: int, mapped: array}>, skipped: int, skipped_rows: array<int, array{row: int, name: string, reason: string}>}
     */
    private static function parseAllRows($handle, DeckCsvRowMapper $mapper, array $headerMap, string $delimiter): array
    {
        $rows = [];
        $skipped = 0;
        $skippedRows = [];
        $lineNumber = 1;

        while (($rawRow = fgetcsv($handle, separator: $delimiter)) !== false) {
            $lineNumber++;

            if ($rawRow === [null]) {
                continue;
            }

            $row = self::buildAssociativeRow($rawRow, $headerMap);
            $mapped = $mapper->mapRow($row);
            if ($mapped !== null) {
                $mapped = self::sanitize($mapped);
            }

            if ($mapped === null) {
                $skipped++;
                $skippedRows[] = ['row' => $lineNumber, 'name' => trim($row['name'] ?? '?'), 'reason' => 'unmappable'];

                continue;
            }

            // Without a Scryfall ID we need at least set + collector
            // number; with neither, the resolver can't find anything.
            if (! $mapped['scryfall_id'] && ($mapped['set_code'] === '' || $mapped['collector_number'] === '')) {
                $skipped++;
                $skippedRows[] = ['row' => $lineNumber, 'name' => $mapped['name'] ?: '?', 'reason' => 'missing_identifiers'];

                continue;
            }

            $rows[] = ['line' => $lineNumber, 'mapped' => $mapped];
        }

        return ['rows' => $rows, 'skipped' => $skipped, 'skipped_rows' => $skippedRows];
    }

    /**
     * Whatever a mapper read, a query only sees ids that are uuids (Postgres
     * answers a malformed one with an error, not an empty result) and a
     * deck card holds at most {@see MAX_QUANTITY} copies, the deck list
     * import's limit: a malformed Scryfall id is dropped — the row may still
     * resolve by set and collector number — as are malformed card stack
     * ids, and a row of more copies is left out.
     *
     * @param  array<string, mixed>  $mapped
     * @return array<string, mixed>|null
     */
    private static function sanitize(array $mapped): ?array
    {
        if ((int) $mapped['quantity'] > self::MAX_QUANTITY) {
            return null;
        }
        $scryfallId = is_string($mapped['scryfall_id']) ? strtolower($mapped['scryfall_id']) : null;
        $mapped['scryfall_id'] = $scryfallId !== null && Str::isUuid($scryfallId) ? $scryfallId : null;
        $mapped['card_stack_ids'] = array_values(array_filter(
            $mapped['card_stack_ids'] ?? [],
            fn (mixed $id): bool => is_string($id) && Str::isUuid($id),
        ));

        return $mapped;
    }

    /**
     * Resolve every printing the rows name: by Scryfall id, and by set and
     * collector number for every row that has them — the fallback for a row
     * without an id and for one whose id Scryfall no longer knows.
     *
     * @param  array<int, array{mapped: array}>  $rows
     * @return array<string, string> Lookup key → default_card_id.
     */
    private static function bulkResolveCards(array $rows): array
    {
        $cardMap = [];
        $scryfallIds = [];
        $fallbackRows = [];

        foreach ($rows as $row) {
            $mapped = $row['mapped'];
            if ($mapped['scryfall_id']) {
                $scryfallIds[] = $mapped['scryfall_id'];
            }
            if ($mapped['set_code'] !== '' && $mapped['collector_number'] !== '') {
                $fallbackRows[] = $mapped;
            }
        }

        if ($scryfallIds) {
            $found = DefaultCard::whereIn('id', array_unique($scryfallIds))->pluck('id')->all();
            foreach ($found as $id) {
                $cardMap["scryfall:{$id}"] = $id;
            }
        }

        if ($fallbackRows) {
            $setCodes = array_unique(array_column($fallbackRows, 'set_code'));
            $setMap = Set::whereIn('code', $setCodes)->pluck('id', 'code')->all();

            $bySet = [];
            foreach ($fallbackRows as $mapped) {
                $setId = $setMap[$mapped['set_code']] ?? null;
                if ($setId) {
                    $bySet[$setId][] = $mapped['collector_number'];
                }
            }

            foreach ($bySet as $setId => $collectorNumbers) {
                $cards = DefaultCard::where('set_id', $setId)
                    ->whereIn('collector_number', array_unique($collectorNumbers))
                    ->get(['id', 'collector_number']);
                foreach ($cards as $card) {
                    $cardMap["set:{$setId}:{$card->collector_number}"] = $card->id;
                }
            }

            foreach ($fallbackRows as $mapped) {
                $setId = $setMap[$mapped['set_code']] ?? null;
                if ($setId) {
                    $key = "set:{$setId}:{$mapped['collector_number']}";
                    if (isset($cardMap[$key])) {
                        $cardMap["fallback:{$mapped['set_code']}:{$mapped['collector_number']}"] = $cardMap[$key];
                    }
                }
            }
        }

        return $cardMap;
    }

    /**
     * The printing a row names: its Scryfall id's, else the one at its set
     * and collector number.
     *
     * @param  array<string, string>  $cardMap
     * @param  array{scryfall_id: ?string, set_code: string, collector_number: string}  $mapped
     */
    private static function resolvedCardId(array $cardMap, array $mapped): ?string
    {
        return ($mapped['scryfall_id'] ? $cardMap["scryfall:{$mapped['scryfall_id']}"] ?? null : null)
            ?? $cardMap["fallback:{$mapped['set_code']}:{$mapped['collector_number']}"]
            ?? null;
    }

    /**
     * @param  array<int, string>  $headerRow
     * @return array<string, int> Lowercase header → column index.
     */
    private static function buildHeaderMap(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $idx => $value) {
            $map[strtolower(trim((string) $value))] = $idx;
        }

        return $map;
    }

    /**
     * @param  array<string, int>  $headerMap
     * @param  resource  $handle
     */
    private static function validateRequiredHeaders(DeckCsvRowMapper $mapper, array $headerMap, $handle): void
    {
        foreach ($mapper->requiredHeaders() as $required) {
            if (! array_key_exists($required, $headerMap)) {
                fclose($handle);
                throw ValidationException::withMessages([
                    'filename' => [__('validation.custom.file.wrong_source_format')],
                ]);
            }
        }
    }

    /**
     * @param  array<int, string>  $rawRow
     * @param  array<string, int>  $headerMap
     * @return array<string, string>
     */
    private static function buildAssociativeRow(array $rawRow, array $headerMap): array
    {
        $assoc = [];
        foreach ($headerMap as $name => $idx) {
            $assoc[$name] = $rawRow[$idx] ?? '';
        }

        return $assoc;
    }
}
