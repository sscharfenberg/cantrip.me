<?php

namespace Tests\Postgres;

use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\Set;
use App\Services\CardSearchFilters;
use App\Services\CardSearchParser;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The card tokens' SQL on Postgres, where it differs from SQLite's: the
 * colour comparison's grouped subquery, which reads a split card's colours
 * from its halves' costs, and the printing check, kept a check per card by
 * `OFFSET 0`.
 */
class CardSearchFiltersTest extends PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->card('Fire // Ice', 'split', 'UR', [[null, '{1}{R}'], [null, '{1}{U}']], ['uncommon']);
        $this->card('Valki, God of Lies // Tibalt, Cosmic Impostor', 'modal_dfc', 'BR', [['B', '{1}{B}'], ['R', '{5}{R}{R}']], ['mythic']);
        $this->card('Inverter of Truth', 'normal', 'B', [[null, '{2}{B}{B}']], ['mythic']);
        $this->card('Drowner of Truth // Drowned Jungle', 'modal_dfc', 'GU', [[null, '{5}{G/U}'], [null, '']], ['uncommon']);
        $this->card('Counterspell', 'normal', 'U', [['U', '{U}{U}']], ['common', 'uncommon']);
        $this->card('Lightning Bolt', 'normal', 'R', [['R', '{R}']], ['common']);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function queries(): array
    {
        return [
            'a split card is the colours of its halves' => ['c=ur', ['Fire // Ice']],
            'a double-faced card the colours of its faces' => ['c=br', ['Valki, God of Lies // Tibalt, Cosmic Impostor']],
            'devoid is colourless, one face or two' => ['c:c', ['Drowner of Truth // Drowned Jungle', 'Inverter of Truth']],
            'multicoloured' => ['c:m', ['Fire // Ice', 'Valki, God of Lies // Tibalt, Cosmic Impostor']],
            'fewer than multicoloured' => ['c<m c:r', ['Lightning Bolt']],
            'a printing not at a rarity' => ['-r:common c:u', ['Counterspell', 'Fire // Ice']],
            'one printing at neither rarity' => ['r!=common r!=uncommon', ['Inverter of Truth', 'Valki, God of Lies // Tibalt, Cosmic Impostor']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('queries')]
    public function the_tokens_find_the_cards_they_describe(string $query, array $expected): void
    {
        $oracles = OracleCard::query();
        CardSearchFilters::apply($oracles, CardSearchParser::parse($query)['filters'], 'oracle_cards.id');

        $this->assertSame($expected, $oracles->orderBy('name')->pluck('name')->all());
    }

    #[Test]
    public function the_printing_check_stays_a_check_per_card(): void
    {
        $counterspellSet = DefaultCard::query()->where('name', 'Counterspell')->where('rarity', 'common')->sole()->set->code;
        $boltSet = DefaultCard::query()->where('name', 'Lightning Bolt')->sole()->set->code;
        $oracles = OracleCard::query();
        CardSearchFilters::apply($oracles, CardSearchParser::parse("-set:{$counterspellSet} -set:{$boltSet} c<=ur")['filters'], 'oracle_cards.id');

        $this->assertStringContainsString('offset 0', $oracles->toSql());
        $this->assertSame(['Counterspell', 'Drowner of Truth // Drowned Jungle', 'Fire // Ice', 'Inverter of Truth'], $oracles->orderBy('name')->pluck('name')->all(), 'Lightning Bolt has no printing elsewhere, Counterspell has');
    }

    /**
     * @param  list<array{0: string|null, 1: string}>  $faces  colours and mana cost of each face
     * @param  list<string>  $rarities  one printing at each
     */
    private function card(string $name, string $layout, string $identity, array $faces, array $rarities): void
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => Str::lower($name),
            'collector_number' => '1',
            'layout' => $layout,
            'lang' => 'en',
            'cmc' => 2,
            'color_identity' => $identity,
            'type_line' => 'Instant',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        foreach ($faces as $i => [$colors, $manaCost]) {
            OracleCardFace::create([
                'id' => (string) Str::uuid(),
                'oracle_card_id' => $oracle->id,
                'face_index' => $i,
                'name' => explode(' // ', $name)[$i] ?? $name,
                'type_line' => 'Instant',
                'colors' => $colors,
                'mana_cost' => $manaCost,
            ]);
        }
        foreach ($rarities as $i => $rarity) {
            $set = Set::create([
                'id' => (string) Str::uuid(),
                'name' => 'Set '.Str::random(6),
                'code' => Str::lower(Str::random(4)),
                'released_at' => now()->subYears($i)->toDateString(),
                'card_count' => 1,
                'set_type' => 'expansion',
                'scryfall_uri' => 'https://example.com/set',
                'path' => 'tst',
            ]);
            DefaultCard::create([
                'id' => (string) Str::uuid(),
                'name' => $name,
                'searchable_name' => Str::lower($name),
                'collector_number' => (string) ($i + 1),
                'layout' => $layout,
                'lang' => 'en',
                'finishes' => 1,
                'games' => 1,
                'rarity' => $rarity,
                'set_id' => $set->id,
                'oracle_id' => $oracle->id,
                'card_image_0' => 'image.jpg',
            ]);
        }
    }
}
