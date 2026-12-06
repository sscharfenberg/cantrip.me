<?php

namespace App\Services\Scryfall;

use App\Models\BulkData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class BulkdataService extends ScryfallService
{
    private bool $shadow = false;

    private string $bulkDataTable = 'bulk_data';

    /**
     * Resolve the `download_uri` for a bulk-data type from the
     * `bulk_data(__shadow)` table.
     *
     * Single source of truth for the four streaming bulk imports
     * ({@see OracleCardsService}, {@see DefaultCardsService},
     * {@see RulingsService}, {@see TranslationsService}).
     *
     * Throws when the type has no row, before the caller touches any
     * table. Logging and returning instead let the step exit 0: in a
     * shadow build its tables stayed empty and the swap then replaced
     * the live rulings or translations with nothing — which is what a
     * Scryfall rename of one bulk type would have done.
     *
     * @throws RuntimeException When `bulk_data(__shadow)` has no usable row for the type.
     */
    public function downloadUri(string $type, bool $shadow = false): string
    {
        $table = $this->tableName('bulk_data', $shadow);
        $row = DB::table($table)->where('type', '=', $type)->first();
        if ($row === null || ! isset($row->download_uri) || $row->download_uri === '') {
            throw new RuntimeException("no '$type' row found in $table — Scryfall's bulk-data catalog no longer lists it, or `scryfall:bulk` has not run.");
        }
        if (! self::isScryfallDownload((string) $row->download_uri)) {
            throw new RuntimeException("the '$type' download URI in $table is not a scryfall.io URL: {$row->download_uri}");
        }

        return (string) $row->download_uri;
    }

    /**
     * Truncate the live bulk_data table before a fresh import.
     *
     * Skipped in shadow mode — the orchestrator created an empty
     * `bulk_data__shadow` before invoking this service.
     */
    private function preRunCleanup(): void
    {
        if ($this->shadow) {
            return;
        }
        BulkData::truncate();
        Log::channel('scryfall')->debug("table 'bulk_data' truncated.");
    }

    /**
     * Fields every /bulk-data entry must carry for the import to work.
     *
     * Checked up-front so a future Scryfall schema change surfaces as a
     * named failure through the `scryfall:update` alert path instead of an
     * `Undefined array key` fatal from inside the insert — which is exactly
     * how the `size` → `compressed_size` rename first showed up.
     */
    private const REQUIRED_FIELDS = [
        'id',
        'type',
        'updated_at',
        'uri',
        'name',
        'description',
        'compressed_size',
        'jsonl_download_uri',
    ];

    /**
     * Persist a single bulk-data catalog entry to the database.
     *
     * Maps the Scryfall API response fields to the BulkData model. Note the
     * two column/field mismatches, both from Scryfall's move to gzipped
     * JSON Lines: `size` holds `compressed_size` (the uncompressed size is
     * no longer published at all) and `download_uri` holds
     * `jsonl_download_uri` (the plain `.json` bulks now 404).
     *
     * @param  array  $bulk  A single item from the Scryfall /bulk-data response.
     */
    private function insertBulkData(array $bulk): void
    {
        $arr = [
            'id' => $bulk['id'],
            'type' => $bulk['type'],
            // Scryfall sends ISO 8601 with timezone offset (e.g.
            // "2026-05-10T12:34:56.789+00:00"). DB::table()->insert() bypasses
            // the BulkData model's `'updated_at' => 'datetime'` cast, so we
            // must hand the database a timestamp string ourselves.
            'updated_at' => Carbon::parse($bulk['updated_at'])->toDateTimeString(),
            'uri' => $bulk['uri'],
            'name' => $bulk['name'],
            'description' => $bulk['description'],
            'size' => $bulk['compressed_size'],
            'download_uri' => $bulk['jsonl_download_uri'],
        ];
        DB::table($this->bulkDataTable)->insert($arr);
        Log::channel('scryfall')->debug("created bulkdata entry '{$arr['name']}' last updated @ {$arr['updated_at']}.");
    }

    /**
     * Fetch and store the bulk-data catalog from the Scryfall API.
     *
     * Replaces the live entries (or builds the shadow set) with the latest
     * catalog so subsequent imports use up-to-date download URIs and
     * sizes. The live table is only truncated once the catalog has arrived
     * and every entry carries the expected fields — truncating first left
     * a standalone run that failed with an empty table.
     */
    public function getBulkMetadata(bool $shadow = false): void
    {
        $this->shadow = $shadow;
        $this->bulkDataTable = $this->tableName('bulk_data', $shadow);
        Log::channel('scryfall')->debug('Updating bulk metadata from scryfall.');
        $response = $this->api()
            ->get('https://api.scryfall.com/bulk-data');
        if ($response->failed()) {
            Log::channel('scryfall')->error('Failed scryfall api request: '.$response->body());
            throw new RuntimeException('scryfall /bulk-data request failed with HTTP '.$response->status());
        }
        $json = $response->json();
        if (! is_array($json['data'] ?? null)) {
            throw new RuntimeException("scryfall /bulk-data response missing 'data' field");
        }
        foreach ($json['data'] as $bulk) {
            $missing = is_array($bulk)
                ? array_values(array_filter(self::REQUIRED_FIELDS, fn (string $field): bool => ! isset($bulk[$field])))
                : self::REQUIRED_FIELDS;
            $type = is_string($bulk['type'] ?? null) ? $bulk['type'] : 'unknown';
            if ($missing !== []) {
                throw new RuntimeException(
                    "scryfall /bulk-data entry '$type' is missing expected field(s): ".implode(', ', $missing)
                    .'. The Scryfall bulk-data schema has changed.'
                );
            }
            if (! is_string($bulk['jsonl_download_uri']) || ! self::isScryfallDownload($bulk['jsonl_download_uri'])) {
                throw new RuntimeException("scryfall /bulk-data entry '$type' names a download URI outside scryfall.io: ".json_encode($bulk['jsonl_download_uri']));
            }
        }
        Log::channel('scryfall')->debug('API request to scryfall successful.: '.json_encode($json, JSON_PRETTY_PRINT));
        $this->preRunCleanup();
        collect($json['data'])->each(fn ($item) => $this->insertBulkData($item));
    }
}
