<?php

namespace Tests\Feature;

use App\Enums\Scryfall\ScryfallCardLayout;
use App\Services\Scryfall\DefaultCardsService;
use App\Services\Scryfall\OracleCardsService;
use App\Services\Scryfall\ScryfallService;
use App\Services\Scryfall\SetsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * An import step fails — leaving the live dataset as it is — rather than
 * store a value the models cannot read back, or swap in a dataset that lost
 * cards to failed inserts.
 */
class ScryfallImportValidationTest extends TestCase
{
    use RefreshDatabase;

    private string $setId;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->setId = (string) Str::uuid();
        DB::table('sets')->insert([
            'id' => $this->setId,
            'code' => 'tst',
            'name' => 'Test Set',
            'set_type' => 'expansion',
            'card_count' => 1,
            'digital' => false,
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);
    }

    #[Test]
    public function a_known_value_passes_and_an_unknown_one_names_the_enum_to_extend(): void
    {
        $this->assertSame('front_card', ScryfallService::knownEnumValue(ScryfallCardLayout::class, 'front_card', 'card x'));
        $this->assertNull(ScryfallService::knownEnumValue(ScryfallCardLayout::class, null, 'card x'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Scryfall sent 'hologram', which ScryfallCardLayout has no case for (card x).");
        ScryfallService::knownEnumValue(ScryfallCardLayout::class, 'hologram', 'card x');
    }

    #[Test]
    public function a_printing_with_an_unknown_layout_fails_the_step(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ScryfallCardLayout has no case for');

        $this->walkDefaultCards([$this->printing(['layout' => 'hologram'])]);
    }

    #[Test]
    public function a_printing_that_fails_to_insert_fails_the_step(): void
    {
        $printing = $this->printing();

        try {
            $this->walkDefaultCards([$printing, $printing]);
            $this->fail('expected the walk to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('1 of 2 printings could not be inserted — see the scryfall log.', $e->getMessage());
        }
    }

    #[Test]
    public function every_printing_inserted_passes(): void
    {
        $this->walkDefaultCards([$this->printing(['layout' => 'front_card']), $this->printing(['lang' => 'tlh'])]);

        $this->assertSame(2, DB::table('default_cards')->count());
    }

    #[Test]
    public function an_oracle_card_with_an_unknown_layout_fails_the_step(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ScryfallCardLayout has no case for');

        $this->walk(OracleCardsService::class, [$this->oracleCard(['layout' => 'hologram'])]);
    }

    #[Test]
    public function an_oracle_card_that_fails_to_insert_fails_the_step(): void
    {
        $card = $this->oracleCard();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('1 of 2 oracle cards could not be inserted');

        $this->walk(OracleCardsService::class, [$card, $card]);
    }

    #[Test]
    public function a_set_with_an_unknown_type_fails_the_step(): void
    {
        $insertSet = new ReflectionMethod(SetsService::class, 'insertSet');
        $service = new SetsService;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ScryfallSetType has no case for');

        $insertSet->invoke($service, [
            'id' => (string) Str::uuid(),
            'code' => 'new',
            'name' => 'New Set',
            'scryfall_uri' => 'https://example.com/new',
            'set_type' => 'hyperspace',
            'icon_svg_uri' => 'https://example.com/new.svg',
            'card_count' => 1,
            'digital' => false,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $printings
     */
    private function walkDefaultCards(array $printings): void
    {
        $this->walk(DefaultCardsService::class, $printings);
    }

    /**
     * Walk a bulk file of the given rows into the live tables, as the
     * import commands walk Scryfall's.
     *
     * @param  class-string<DefaultCardsService|OracleCardsService>  $service
     * @param  list<array<string, mixed>>  $rows
     */
    private function walk(string $service, array $rows): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bulk');
        file_put_contents($file, implode("\n", array_map(fn (array $row): string => json_encode($row), $rows))."\n");

        try {
            (new ReflectionMethod($service, 'traverseJson'))->invoke(new $service, $file);
        } finally {
            unlink($file);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function oracleCard(array $overrides = []): array
    {
        return array_merge([
            'oracle_id' => (string) Str::uuid(),
            'name' => 'Forest',
            'collector_number' => '1',
            'lang' => 'en',
            'layout' => 'normal',
            'cmc' => 0,
            'reserved' => false,
            'game_changer' => false,
            'scryfall_uri' => 'https://example.com/forest',
            'type_line' => 'Basic Land — Forest',
            'legalities' => ['commander' => 'legal'],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function printing(array $overrides = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Forest',
            'collector_number' => '1',
            'lang' => 'en',
            'layout' => 'normal',
            'finishes' => ['nonfoil'],
            'games' => ['paper'],
            'prices' => [],
            'digital' => false,
            'rarity' => 'common',
            'set' => 'tst',
            'set_id' => $this->setId,
            'image_uris' => [],
        ], $overrides);
    }
}
