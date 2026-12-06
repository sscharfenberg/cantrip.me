<?php

namespace Tests\Postgres;

use App\Models\CardStack;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\StatsService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;

/**
 * The collection's most-valuable tile counts an unpriced card as 0.
 * Postgres sorts NULL first in a descending order, so a bare `MAX(price)
 * DESC` put the unpriced card on top — and then hid the tile, whose top
 * price was not positive. SQLite sorts NULL last and cannot show it.
 */
class MostValuableCardTest extends PostgresTestCase
{
    #[Test]
    public function an_unpriced_card_does_not_hide_the_priced_ones(): void
    {
        $user = User::factory()->create(['currency' => 'eur']);
        $set = $this->set();
        $this->stack($user, $this->printing($set, 'Black Lotus', '4.50'));
        $this->stack($user, $this->printing($set, 'Unpriced Promo', null));

        $tile = StatsService::forUserCollection($user)['mostValuableCard'];

        $this->assertSame(['name' => 'Black Lotus', 'price' => 4.5, 'printingsOwned' => 1], $tile);
    }

    private function set(): Set
    {
        return Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Alpha',
            'code' => 'lea',
            'released_at' => '1993-08-05',
            'card_count' => 2,
            'set_type' => 'core',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'lea',
        ]);
    }

    private function printing(Set $set, string $name, ?string $priceEur): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => Str::lower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 0,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/oracle',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => Str::lower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
            'price_eur' => $priceEur,
        ]);
    }

    private function stack(User $user, DefaultCard $printing): void
    {
        CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'amount' => 1,
            'finish' => 1,
            'language' => 'en',
        ]);
    }
}
