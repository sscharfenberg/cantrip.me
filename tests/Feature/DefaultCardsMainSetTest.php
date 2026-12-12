<?php

namespace Tests\Feature;

use App\Services\Scryfall\DefaultCardsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The default_cards import marks the printings of each set's main set once
 * the whole bulk is in.
 */
class DefaultCardsMainSetTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_walk_marks_each_sets_main_printings(): void
    {
        Http::preventStrayRequests();
        $expansion = $this->set('exp', 'expansion', 0);
        $sized = $this->set('siz', 'expansion', 2);
        $promos = $this->set('prm', 'promo', 0);

        $this->walk([
            $this->printing($expansion, '1', ['booster' => true]),
            $this->printing($expansion, '2', ['booster' => true, 'promo_types' => ['boosterfun'], 'frame_effects' => ['showcase']]),
            $this->printing($expansion, '3', ['booster' => false]),
            $this->printing($sized, '1', ['booster' => true]),
            $this->printing($sized, '2', ['booster' => true, 'border_color' => 'borderless']),
            $this->printing($sized, '3', ['booster' => true]),
            $this->printing($promos, '1p', ['promo' => true]),
        ]);

        $this->assertSame(
            ['exp 1', 'siz 1', 'siz 2'],
            DB::table('default_cards')
                ->join('sets', 'sets.id', '=', 'default_cards.set_id')
                ->where('default_cards.main_set', true)
                ->orderBy('sets.code')
                ->orderBy('default_cards.collector_number')
                ->get(['sets.code', 'default_cards.collector_number'])
                ->map(fn (object $row): string => "{$row->code} {$row->collector_number}")
                ->all(),
        );
    }

    private function set(string $code, string $type, int $printedSize): string
    {
        $id = (string) Str::uuid();
        DB::table('sets')->insert([
            'id' => $id,
            'code' => $code,
            'name' => strtoupper($code),
            'set_type' => $type,
            'printed_size' => $printedSize,
            'card_count' => 3,
            'digital' => false,
            'scryfall_uri' => 'https://example.com/set',
            'path' => $code,
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function printing(string $setId, string $number, array $overrides = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Llanowar Elves',
            'collector_number' => $number,
            'lang' => 'en',
            'layout' => 'normal',
            'type_line' => 'Creature — Elf Druid',
            'finishes' => ['nonfoil'],
            'games' => ['paper'],
            'prices' => [],
            'digital' => false,
            'rarity' => 'common',
            'set_id' => $setId,
            'image_uris' => [],
        ], $overrides);
    }

    /**
     * Walk a bulk file of the given printings into the live tables, as
     * `scryfall:default_cards` walks Scryfall's.
     *
     * @param  list<array<string, mixed>>  $printings
     */
    private function walk(array $printings): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bulk');
        file_put_contents($file, implode("\n", array_map(fn (array $row): string => json_encode($row), $printings))."\n");

        try {
            (new ReflectionMethod(DefaultCardsService::class, 'traverseJson'))->invoke(new DefaultCardsService, $file);
        } finally {
            unlink($file);
        }
    }
}
