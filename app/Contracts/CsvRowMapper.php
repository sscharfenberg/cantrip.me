<?php

namespace App\Contracts;

use App\Services\CsvMappers\ImportValues;

/**
 * Contract for source-specific CSV row mappers.
 *
 * Each implementation handles one import source (cantrip.me, Moxfield,
 * Archidekt and the card-scanner apps), declaring its required headers and
 * normalizing raw CSV values to the canonical format used by CsvImportService.
 */
interface CsvRowMapper
{
    /**
     * Column headers required by this mapper (lowercase).
     *
     * @return array<string>
     */
    public function requiredHeaders(): array;

    /**
     * Map a raw CSV row to a normalized import array, or null to skip.
     *
     * In the answer, `proxy` (optional, false when absent) marks the row's
     * cards as proxies; `container_id` (optional) is the cantrip export's
     * own container id; `set_name` (optional) names the set where the app
     * writes no code. A `language` the mapper cannot read is null, and
     * `unread` (optional) names each value the file has but the mapper
     * could not read, as the file has it ({@see ImportValues::unread()}):
     * the import takes the default and reports the row.
     *
     * @param  array<string, string>  $row  Keyed by lowercase header name.
     * @return array{scryfall_id: ?string, set_code: string, set_name?: string, collector_number: string, amount: int, name: string, language: ?string, condition: ?string, finish: string, proxy?: bool, container_id?: ?string, unread?: array<string, string>}|null
     */
    public function mapRow(array $row): ?array;
}
