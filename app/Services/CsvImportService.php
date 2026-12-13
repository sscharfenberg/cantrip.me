<?php

namespace App\Services;

use App\Contracts\CsvRowMapper;
use App\Enums\CardCondition;
use App\Enums\CardLanguage;
use App\Enums\Finish;
use App\Enums\ImportSource;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\DefaultCard;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orchestrates CSV import processing.
 *
 * Parses an uploaded CSV file using a source-specific mapper, bulk-resolves
 * cards against the database, and upserts card stacks. Designed for files
 * up to 2 MB (~10k rows) processed synchronously.
 */
class CsvImportService
{
    /**
     * Process a CSV import from the tmp disk.
     *
     * Uses bulk queries to avoid per-row DB overhead:
     * 1. Parse all rows and normalize via mapper
     * 2. Bulk-resolve cards ({@see ImportPrintings}: Scryfall ids, else set and collector number with the name checked)
     * 3. Bulk-fetch existing stacks to detect merges
     * 4. Batch insert new stacks, batch update merged stacks
     *
     * A language, condition or finish the file has but the mapper cannot
     * read does not cost the row its cards: they are imported as English,
     * without a condition, or nonfoil, and the row is listed in
     * `adjusted_rows` with the value as the file has it.
     *
     * @return array{imported: int, merged: int, skipped: int, skipped_rows: array<array{row: int, name: string, reason: string}>, adjusted_rows: list<array{row: int, name: string, field: string, value: string}>}
     *
     * @throws ValidationException When the file is unparseable or missing required headers.
     */
    public static function import(User $user, string $filename, ImportSource $source, ?string $containerId): array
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

        // Phase 1: Parse all rows.
        $parsedRows = self::parseAllRows($handle, $mapper, $headerMap, $delimiter);
        fclose($handle);

        // Phase 2: Bulk-resolve cards.
        $cardIds = ImportPrintings::resolve(array_map(fn (array $row): array => $row['mapped'], $parsedRows['rows']));

        // Phase 3: Match cards to rows, separate valid from skipped.
        $validRows = [];
        $skipped = $parsedRows['skipped'];
        $skippedRows = $parsedRows['skipped_rows'];
        $adjustedRows = [];

        foreach ($parsedRows['rows'] as $index => $row) {
            $cardId = $cardIds[$index] ?? null;

            if (! $cardId) {
                $skipped++;
                $skippedRows[] = [
                    'row' => $row['line'],
                    'name' => $row['mapped']['name'] ?: '?',
                    'reason' => 'card_not_found',
                ];

                continue;
            }

            $row['card_id'] = $cardId;
            $validRows[] = $row;
            foreach ($row['adjusted'] as $field => $value) {
                $adjustedRows[] = ['row' => $row['line'], 'name' => $row['mapped']['name'] ?: '?', 'field' => $field, 'value' => $value];
            }
        }

        // Phase 3a: A finish the printing does not exist in becomes one it
        // does (`Finish::fitTo`), as on every other way into the collection.
        $finishMasks = $validRows === [] ? [] : DefaultCard::query()
            ->whereIn('id', array_values(array_unique(array_column($validRows, 'card_id'))))
            ->pluck('finishes', 'id')
            ->all();
        foreach ($validRows as &$row) {
            $row['finish'] = Finish::fitTo((int) ($finishMasks[$row['card_id']] ?? 0), Finish::fromLabel($row['mapped']['finish']));
        }
        unset($row);

        // Phase 3b: The container picked on the form takes every row. Without
        // one, a cantrip.me file's rows return to the containers it names —
        // restoring a backup — where those are the user's; the rest stay unsorted.
        $ownedContainerIds = $containerId === null ? self::resolveOwnedContainers($user, $validRows) : [];
        foreach ($validRows as &$row) {
            $csvContainerId = $row['mapped']['container_id'] ?? null;
            $row['container_id'] = $containerId
                ?? (($csvContainerId && isset($ownedContainerIds[$csvContainerId])) ? $csvContainerId : null);
        }
        unset($row);

        // Phase 4: Bulk upsert stacks.
        $result = self::bulkUpsertStacks($user, $validRows);

        Storage::disk('tmp')->delete($filename);

        return [
            'imported' => $result['imported'],
            'merged' => $result['merged'],
            'skipped' => $skipped,
            'skipped_rows' => $skippedRows,
            'adjusted_rows' => $adjustedRows,
        ];
    }

    /**
     * Parse all CSV rows via the mapper, collecting valid and skipped rows.
     *
     * @param  resource  $handle
     * @param  array<string, int>  $headerMap
     * @return array{rows: list<array{line: int, mapped: array, adjusted: array<string, string>}>, skipped: int, skipped_rows: array<array{row: int, name: string, reason: string}>}
     */
    private static function parseAllRows($handle, CsvRowMapper $mapper, array $headerMap, string $delimiter = ','): array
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

            if ($mapped === null) {
                $skipped++;
                $skippedRows[] = ['row' => $lineNumber, 'name' => trim($row['name'] ?? '?'), 'reason' => 'unmappable'];

                continue;
            }

            $mapped = self::sanitize($mapped);
            if ($mapped['amount'] < 1 || $mapped['amount'] > CardStack::MAX_AMOUNT) {
                $skipped++;
                $skippedRows[] = ['row' => $lineNumber, 'name' => $mapped['name'] ?: '?', 'reason' => 'invalid_amount'];

                continue;
            }

            [$mapped, $adjusted] = self::withDefaults($mapped);
            $rows[] = ['line' => $lineNumber, 'mapped' => $mapped, 'adjusted' => $adjusted];
        }

        return ['rows' => $rows, 'skipped' => $skipped, 'skipped_rows' => $skippedRows];
    }

    /**
     * Whatever a mapper read, a query only sees ids that are uuids — Postgres
     * answers a malformed one with an error, not an empty result. A
     * malformed Scryfall id is dropped (the row may still resolve by set and
     * collector number), as is a malformed container id (the row lands in
     * the form's container), and `proxy` defaults to false.
     *
     * @param  array<string, mixed>  $mapped
     * @return array<string, mixed>
     */
    private static function sanitize(array $mapped): array
    {
        $scryfallId = is_string($mapped['scryfall_id'] ?? null) ? strtolower($mapped['scryfall_id']) : null;
        $mapped['scryfall_id'] = $scryfallId !== null && Str::isUuid($scryfallId) ? $scryfallId : null;
        $containerId = $mapped['container_id'] ?? null;
        $mapped['container_id'] = is_string($containerId) && Str::isUuid($containerId) ? $containerId : null;
        $mapped['proxy'] = (bool) ($mapped['proxy'] ?? false);
        $mapped['name'] = (string) ($mapped['name'] ?? '');
        $mapped['set_name'] = (string) ($mapped['set_name'] ?? '');

        return $mapped;
    }

    /**
     * The row with a default for each value it has that cannot be stored —
     * English, no condition, nonfoil — and the values replaced, as the file
     * has them (the mapper's `unread`, else the mapped value), shortened
     * for the report.
     *
     * @param  array<string, mixed>  $mapped
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private static function withDefaults(array $mapped): array
    {
        $unread = is_array($mapped['unread'] ?? null) ? $mapped['unread'] : [];
        $adjusted = [];
        $note = function (string $field) use (&$adjusted, $unread, $mapped): void {
            $value = (string) ($unread[$field] ?? $mapped[$field] ?? '');
            $adjusted[$field] = mb_strlen($value) > 40 ? mb_substr($value, 0, 39).'…' : $value;
        };

        if (! is_string($mapped['language'] ?? null) || CardLanguage::tryFrom($mapped['language']) === null) {
            $note('language');
            $mapped['language'] = CardLanguage::En->value;
        }

        $condition = $mapped['condition'] ?? null;
        if (($condition !== null && (! is_string($condition) || CardCondition::tryFrom($condition) === null)) || ($condition === null && isset($unread['condition']))) {
            $note('condition');
            $mapped['condition'] = null;
        }

        if (! is_string($mapped['finish'] ?? null) || Finish::fromLabel($mapped['finish']) === null || isset($unread['finish'])) {
            $note('finish');
            $mapped['finish'] = Finish::Nonfoil->label();
        }

        return [$mapped, $adjusted];
    }

    /**
     * Bulk upsert card stacks: insert new stacks and increment existing ones.
     *
     * Each row carries its own `container_id` so stacks can span multiple containers.
     *
     * Only unclaimed stacks are merge targets, as in
     * {@see CardStackService::addToCollection}: a stack a deck claims keeps
     * its amount (the deck's business — more would over-claim the deck card)
     * and is left out of the one query that fetches the candidates, so a row
     * matching only such a stack starts a stack of its own. The proxy flag is
     * part of the match: a proxy stack never absorbs real cards, nor a real
     * one proxies. No stack grows past {@see CardStack::MAX_AMOUNT}.
     *
     * @param  array<array{card_id: string, container_id: ?string, finish: Finish, mapped: array}>  $validRows
     * @return array{imported: int, merged: int}
     */
    private static function bulkUpsertStacks(User $user, array $validRows): array
    {
        if (empty($validRows)) {
            return ['imported' => 0, 'merged' => 0];
        }

        // Collect all distinct container IDs (including null) to fetch existing stacks.
        $containerIds = array_unique(array_column($validRows, 'container_id'));

        // Fetch all mergeable stacks for this user across all relevant containers.
        $existingQuery = CardStack::where('user_id', $user->id)
            ->whereDoesntHave('deckCards');
        $hasNull = in_array(null, $containerIds, true);
        $nonNullIds = array_filter($containerIds, fn ($id) => $id !== null);

        if ($hasNull && $nonNullIds) {
            $existingQuery->where(fn ($q) => $q->whereNull('container_id')->orWhereIn('container_id', $nonNullIds));
        } elseif ($hasNull) {
            $existingQuery->whereNull('container_id');
        } else {
            $existingQuery->whereIn('container_id', $nonNullIds);
        }

        $existingStacks = $existingQuery->get()
            ->keyBy(fn (CardStack $s) => self::stackKey(
                $s->container_id ?? '',
                $s->default_card_id,
                $s->language->value,
                $s->condition?->value,
                $s->finish->value,
                (bool) $s->proxy,
            ));

        $inserts = [];
        $merges = []; // stack_id => its new amount
        $imported = 0;
        $merged = 0;
        $now = now();

        foreach ($validRows as $row) {
            $mapped = $row['mapped'];
            $cardId = $row['card_id'];
            $rowContainerId = $row['container_id'];
            $finish = $row['finish'];
            $proxy = (bool) $mapped['proxy'];

            $key = self::stackKey($rowContainerId ?? '', $cardId, $mapped['language'], $mapped['condition'], $finish->value, $proxy);
            $existing = $existingStacks->get($key);

            if ($existing) {
                $merges[$existing->id] = min(
                    ($merges[$existing->id] ?? $existing->amount) + $mapped['amount'],
                    CardStack::MAX_AMOUNT,
                );
                $merged++;
            } else {
                // Check if a previous row in this batch already created this stack.
                if (isset($inserts[$key])) {
                    $inserts[$key]['amount'] = min($inserts[$key]['amount'] + $mapped['amount'], CardStack::MAX_AMOUNT);
                    $merged++;
                } else {
                    $inserts[$key] = [
                        'id' => Str::uuid()->toString(),
                        'user_id' => $user->id,
                        'default_card_id' => $cardId,
                        'container_id' => $rowContainerId,
                        'amount' => $mapped['amount'],
                        'language' => $mapped['language'],
                        'condition' => $mapped['condition'],
                        'finish' => $finish->value,
                        'proxy' => $proxy,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $imported++;
                }
            }
        }

        DB::transaction(function () use ($inserts, $merges) {
            // Batch insert new stacks.
            if ($inserts) {
                foreach (array_chunk(array_values($inserts), 500) as $chunk) {
                    CardStack::insert($chunk);
                }
            }

            // Batch update merged stacks.
            foreach ($merges as $stackId => $amount) {
                CardStack::where('id', $stackId)->update(['amount' => $amount]);
            }
        });

        return ['imported' => $imported, 'merged' => $merged];
    }

    /**
     * Bulk-verify which container IDs from mapped rows belong to the user.
     *
     * @param  array<array{mapped: array, ...}>  $validRows
     * @return array<string, true> Set of owned container UUIDs.
     */
    private static function resolveOwnedContainers(User $user, array $validRows): array
    {
        $containerIds = [];
        foreach ($validRows as $row) {
            $id = $row['mapped']['container_id'] ?? null;
            if ($id) {
                $containerIds[$id] = true;
            }
        }

        if (empty($containerIds)) {
            return [];
        }

        return Container::where('user_id', $user->id)
            ->whereIn('id', array_keys($containerIds))
            ->pluck('id')
            ->flip()
            ->map(fn () => true)
            ->all();
    }

    /**
     * Build a composite key for stack deduplication (includes container).
     */
    private static function stackKey(string $containerId, string $cardId, string $language, ?string $condition, int $finish, bool $proxy): string
    {
        return "{$containerId}|{$cardId}|{$language}|{$condition}|{$finish}|".($proxy ? 'proxy' : 'real');
    }

    /**
     * Build a lowercase header name → column index map.
     *
     * @param  array<string>  $headerRow
     * @return array<string, int>
     */
    private static function buildHeaderMap(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $index => $header) {
            $map[strtolower(trim($header))] = $index;
        }

        return $map;
    }

    /**
     * Validate that all required headers are present.
     *
     * @param  array<string, int>  $headerMap
     * @param  resource  $handle  Closed on failure before throwing.
     *
     * @throws ValidationException When required headers are missing.
     */
    private static function validateRequiredHeaders(CsvRowMapper $mapper, array $headerMap, $handle): void
    {
        $missing = array_diff($mapper->requiredHeaders(), array_keys($headerMap));

        if ($missing) {
            fclose($handle);
            throw ValidationException::withMessages([
                'filename' => [__('validation.custom.file.missing_headers', [
                    'headers' => implode(', ', $missing),
                ])],
            ]);
        }
    }

    /**
     * Build an associative row keyed by lowercase header names.
     *
     * @param  array<string>  $rawRow
     * @param  array<string, int>  $headerMap
     * @return array<string, string>
     */
    private static function buildAssociativeRow(array $rawRow, array $headerMap): array
    {
        $row = [];
        foreach ($headerMap as $name => $index) {
            $row[$name] = $rawRow[$index] ?? '';
        }

        return $row;
    }
}
