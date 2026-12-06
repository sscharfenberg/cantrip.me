<?php

namespace Tests\Postgres;

use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckPrintingsService;
use App\Services\DeckService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;

/**
 * A printing of a set without a release date is never a card's newest.
 * Postgres sorts NULL first in a descending order, so a bare
 * `ORDER BY released_at DESC` made the undated printing the default for new
 * deck cards in production while SQLite — NULL last — picked the dated one.
 */
class UndatedSetsSortLastTest extends PostgresTestCase
{
    #[Test]
    public function the_newest_printing_is_the_newest_dated_one(): void
    {
        [$oracle, $dated, $undated] = $this->printings();

        $this->assertSame($dated->id, DeckService::newestDefaultCard($oracle->id)?->id);
        $this->assertNotSame($undated->id, DeckService::newestDefaultCard($oracle->id)?->id);
    }

    #[Test]
    public function the_printing_list_puts_the_undated_printing_last(): void
    {
        [$oracle, $dated, $undated] = $this->printings();

        $ids = array_column(DeckPrintingsService::listForOracle(User::factory()->create(), $oracle->id, $dated->id), 'id');

        $this->assertSame([$dated->id, $undated->id], $ids);
    }

    /**
     * One card with a printing in a dated set and one in an undated set.
     *
     * @return array{0: OracleCard, 1: DefaultCard, 2: DefaultCard}
     */
    private function printings(): array
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Sol Ring',
            'searchable_name' => 'sol ring',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/oracle',
        ]);

        return [
            $oracle,
            $this->printing($oracle, $this->set('cmd', '2011-06-17')),
            $this->printing($oracle, $this->set('pmei', null)),
        ];
    }

    private function set(string $code, ?string $releasedAt): Set
    {
        return Set::create([
            'id' => (string) Str::uuid(),
            'name' => Str::upper($code),
            'code' => $code,
            'released_at' => $releasedAt,
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => $code,
        ]);
    }

    private function printing(OracleCard $oracle, Set $set): DefaultCard
    {
        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'uncommon',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
