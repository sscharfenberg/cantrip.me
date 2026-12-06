<?php

namespace Tests\Unit\Services\Scryfall;

use App\Services\Scryfall\BulkdataService;
use App\Services\Scryfall\DefaultCardsService;
use App\Services\Scryfall\OracleCardsService;
use App\Services\Scryfall\RulingsService;
use App\Services\Scryfall\TranslationsService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Coverage for {@see BulkdataService}, the entry point of every Scryfall
 * import — it resolves the download URIs the four bulk importers read.
 *
 * Scryfall's /bulk-data response is faked, so these tests pin the
 * field-name contract without network I/O. That contract is the whole
 * point: an unannounced `size` → `compressed_size` rename broke the
 * nightly `scryfall:update` with an `Undefined array key` fatal.
 *
 * Runs against shadow tables where a write is needed, as the
 * orchestrator does.
 */
class BulkdataServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Stand in for the shadow table the orchestrator would have created
     * via `CREATE TABLE LIKE` before invoking the service.
     */
    private function createShadowTable(): void
    {
        DB::statement('CREATE TABLE bulk_data__shadow AS SELECT * FROM bulk_data WHERE 0');
    }

    /**
     * Fake the Scryfall /bulk-data catalog with a single entry, shaped
     * exactly as the live API returns it today.
     *
     * @param  array<string, mixed>  $entry
     */
    private function fakeCatalog(array $entry): void
    {
        Http::fake([
            'api.scryfall.com/bulk-data' => Http::response([
                'object' => 'list',
                'has_more' => false,
                'data' => [$entry],
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentApiEntry(): array
    {
        return [
            'object' => 'bulk_data',
            'id' => '06f54c0b-ab9c-452d-b35a-8297db5eb940',
            'type' => 'rulings',
            'updated_at' => '2026-07-28T21:00:37.120+00:00',
            'uri' => 'https://api.scryfall.com/bulk-data/06f54c0b-ab9c-452d-b35a-8297db5eb940',
            'name' => 'Rulings',
            'description' => 'A JSON file containing all Rulings on Scryfall.',
            'jsonl_download_uri' => 'https://data.scryfall.io/rulings/rulings-20260728210037.jsonl.gz',
            'compressed_size' => 5300458,
        ];
    }

    #[Test]
    public function it_maps_compressed_size_and_jsonl_download_uri_onto_the_bulk_data_row(): void
    {
        $this->createShadowTable();
        $this->fakeCatalog($this->currentApiEntry());

        (new BulkdataService)->getBulkMetadata(shadow: true);

        $row = DB::table('bulk_data__shadow')->where('type', 'rulings')->first();

        $this->assertNotNull($row);
        $this->assertSame(5300458, (int) $row->size);
        $this->assertSame(
            'https://data.scryfall.io/rulings/rulings-20260728210037.jsonl.gz',
            $row->download_uri
        );
        $this->assertSame('2026-07-28 21:00:37', (string) $row->updated_at);
    }

    /**
     * The 2026-10-18 nightly failure: `/bulk-data` answered nothing within
     * the HTTP client's default 30 s. One slow response must not fail the
     * whole update any more.
     */
    #[Test]
    public function it_retries_the_catalog_request_after_a_timeout(): void
    {
        Sleep::fake();
        $this->createShadowTable();
        Http::fake([
            'api.scryfall.com/bulk-data' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Operation timed out after 30002 milliseconds with 0 bytes received')
                ->push(['object' => 'list', 'has_more' => false, 'data' => [$this->currentApiEntry()]]),
        ]);

        (new BulkdataService)->getBulkMetadata(shadow: true);

        Http::assertSentCount(2);
        $this->assertSame(1, DB::table('bulk_data__shadow')->where('type', 'rulings')->count());
    }

    #[Test]
    public function it_fails_with_a_named_error_when_scryfall_renames_a_bulk_field(): void
    {
        $this->createShadowTable();
        $legacy = $this->currentApiEntry();
        unset($legacy['compressed_size'], $legacy['jsonl_download_uri']);
        $legacy['size'] = 25_000_000;
        $legacy['download_uri'] = 'https://data.scryfall.io/rulings/rulings-20260728210037.json';
        $this->fakeCatalog($legacy);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/missing expected field\(s\): compressed_size, jsonl_download_uri/');

        (new BulkdataService)->getBulkMetadata(shadow: true);
    }

    /**
     * A standalone run must not truncate the live table before Scryfall
     * has answered, or a failed request leaves it empty.
     */
    #[Test]
    public function a_failed_catalog_request_leaves_the_live_table_as_it_was(): void
    {
        Sleep::fake();
        $this->seedLiveRow();
        Http::fake(['api.scryfall.com/bulk-data' => Http::response(['object' => 'error'], 503)]);

        $this->assertFailsWith('/bulk-data request failed', fn () => (new BulkdataService)->getBulkMetadata());

        $this->assertSame(1, DB::table('bulk_data')->count());
    }

    #[Test]
    public function a_catalog_with_a_renamed_field_leaves_the_live_table_as_it_was(): void
    {
        $this->seedLiveRow();
        $legacy = $this->currentApiEntry();
        unset($legacy['jsonl_download_uri']);
        $this->fakeCatalog($legacy);

        $this->assertFailsWith('missing expected field(s): jsonl_download_uri', fn () => (new BulkdataService)->getBulkMetadata());

        $this->assertSame(1, DB::table('bulk_data')->count());
    }

    #[Test]
    public function a_catalog_entry_with_a_null_field_leaves_the_live_table_as_it_was(): void
    {
        $this->seedLiveRow();
        $entry = $this->currentApiEntry();
        $entry['jsonl_download_uri'] = null;
        $this->fakeCatalog($entry);

        $this->assertFailsWith('missing expected field(s): jsonl_download_uri', fn () => (new BulkdataService)->getBulkMetadata());

        $this->assertSame(1, DB::table('bulk_data')->count());
    }

    #[Test]
    public function a_catalog_naming_a_download_outside_scryfall_io_fails_the_step(): void
    {
        $this->seedLiveRow();
        $entry = $this->currentApiEntry();
        $entry['jsonl_download_uri'] = 'https://data.scryfall.io.evil.test/rulings.jsonl.gz';
        $this->fakeCatalog($entry);

        $this->assertFailsWith('outside scryfall.io', fn () => (new BulkdataService)->getBulkMetadata());

        $this->assertSame('https://data.scryfall.io/rulings/rulings.jsonl.gz', DB::table('bulk_data')->value('download_uri'));
    }

    #[Test]
    public function a_stored_download_uri_outside_scryfall_io_is_never_handed_out(): void
    {
        $this->seedLiveRow();
        DB::table('bulk_data')->update(['download_uri' => 'http://data.scryfall.io/rulings/rulings.jsonl.gz']);

        $this->assertFailsWith('not a scryfall.io URL', fn () => (new BulkdataService)->downloadUri('rulings'));
    }

    private function seedLiveRow(): void
    {
        DB::table('bulk_data')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'rulings',
            'updated_at' => now()->toDateTimeString(),
            'uri' => 'https://api.scryfall.com/bulk-data/x',
            'name' => 'Rulings',
            'description' => 'yesterday',
            'size' => 5_000_000,
            'download_uri' => 'https://data.scryfall.io/rulings/rulings.jsonl.gz',
        ]);
    }

    private function assertFailsWith(string $message, callable $run): void
    {
        try {
            $run();
            $this->fail('expected the run to fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    #[Test]
    public function it_resolves_a_stored_download_uri_by_type(): void
    {
        DB::table('bulk_data')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'default_cards',
            'updated_at' => now()->toDateTimeString(),
            'uri' => 'https://api.scryfall.com/bulk-data/x',
            'name' => 'Default Cards',
            'description' => 'fixture',
            'size' => 77013126,
            'download_uri' => 'https://data.scryfall.io/default-cards/default-cards-20260728235710.jsonl.gz',
        ]);

        $service = new BulkdataService;

        $this->assertSame(
            'https://data.scryfall.io/default-cards/default-cards-20260728235710.jsonl.gz',
            $service->downloadUri('default_cards')
        );
    }

    #[Test]
    public function a_type_missing_from_the_catalog_is_an_error_not_an_empty_import(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("no 'all_cards' row found in bulk_data");

        (new BulkdataService)->downloadUri('all_cards');
    }

    /**
     * Each bulk importer must fail — not log and exit 0 — when its bulk
     * type is gone. Exiting 0 let the nightly shadow build swap empty
     * rulings and translations tables into live.
     *
     * @param  Closure(): void  $import
     */
    #[Test]
    #[DataProvider('bulkImporters')]
    public function every_bulk_importer_fails_when_its_bulk_type_is_missing(string $type, Closure $import): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("no '$type' row found");

        $import();
    }

    /**
     * The oracle and default-cards imports only build shadow tables (see
     * {@see LiveImportRefusalTest}), so they run against shadows here.
     *
     * @return array<string, array{string, Closure(): void}>
     */
    public static function bulkImporters(): array
    {
        return [
            'oracle cards' => ['oracle_cards', function (): void {
                self::createShadowsOf(['bulk_data', 'oracle_cards', 'oracle_card_faces', 'legalities']);
                (new OracleCardsService)->updateOracleCards(shadow: true);
            }],
            'default cards' => ['default_cards', function (): void {
                self::createShadowsOf(['bulk_data', 'default_cards', 'default_card_relations', 'artists']);
                (new DefaultCardsService)->updateAllCards(shadow: true);
            }],
            'rulings' => ['rulings', fn () => (new RulingsService)->updateRulings()],
            'translations' => ['all_cards', fn () => (new TranslationsService)->updateTranslations()],
        ];
    }

    /**
     * Empty copies of the given tables, as the orchestrator's
     * `CREATE TABLE LIKE` would leave them.
     *
     * @param  list<string>  $tables
     */
    private static function createShadowsOf(array $tables): void
    {
        foreach ($tables as $table) {
            DB::statement("CREATE TABLE {$table}__shadow AS SELECT * FROM $table WHERE 0");
        }
    }
}
