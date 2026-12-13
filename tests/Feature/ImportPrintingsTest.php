<?php

namespace Tests\Feature;

use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Services\CardNameNormalizer;
use App\Services\ImportPrintings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An import row's printing: its Scryfall id when cantrip.me knows it, else
 * its set and collector number — if that printing carries the row's name —
 * else the printing of that name in the same set.
 */
class ImportPrintingsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_known_scryfall_id_decides_whatever_set_number_and_name_say(): void
    {
        $bolt = $this->printing('lea', 'Lightning Bolt', '161');
        $this->printing('lea', 'Shivan Dragon', '174');

        $this->assertSame([$bolt->id], ImportPrintings::resolve([
            $this->row(['scryfall_id' => $bolt->id, 'set_code' => 'lea', 'collector_number' => '174', 'name' => 'Shivan Dragon']),
        ]));
    }

    #[Test]
    public function set_and_number_find_the_printing_when_it_carries_the_rows_name(): void
    {
        $vault = $this->printing('ice', "Lim-Dûl's Vault", '374');
        $nazgul = $this->printing('ltr', 'Nazgûl', '100');
        $delver = $this->printing('isd', 'Delver of Secrets // Insectile Aberration', '51');
        $mountain = $this->printing('ecl', 'Mountain // Mountain', '280');

        $this->assertSame([$vault->id, $nazgul->id, $delver->id, $mountain->id, $vault->id], ImportPrintings::resolve([
            $this->row(['set_code' => 'ice', 'collector_number' => '374', 'name' => "Lim-Dûl's Vault"]),
            $this->row(['set_code' => 'ltr', 'collector_number' => '100', 'name' => 'Nazgul']),
            $this->row(['set_code' => 'isd', 'collector_number' => '51', 'name' => 'Delver of Secrets']),
            $this->row(['set_code' => 'ecl', 'collector_number' => '280', 'name' => 'Mountain']),
            $this->row(['set_code' => 'ice', 'collector_number' => '374', 'name' => '']),
        ]));
    }

    #[Test]
    public function a_printing_at_the_number_of_another_name_gives_way_to_the_named_card_of_the_set(): void
    {
        $this->printing('por', 'Alabaster Dragon', '5');
        $angel = $this->printing('por', 'Angelic Blessing', '7');

        $this->assertSame([$angel->id], ImportPrintings::resolve([
            $this->row(['set_code' => 'por', 'collector_number' => '5', 'name' => 'Angelic Blessing']),
        ]));
    }

    #[Test]
    public function a_number_without_its_letter_finds_the_variant_numbered_like_it(): void
    {
        $this->printing('fem', 'Armor Thrull', '31a');
        $a = $this->printing('fem', 'Armor Thrull', '33a');
        $this->printing('fem', 'Armor Thrull', '33b');
        $this->printing('fem', 'Armor Thrull', '34a');
        $lowest = $this->printing('drk', 'Ashes to Ashes', '40b');
        $this->printing('drk', 'Ashes to Ashes', '41a');

        $this->assertSame([$a->id, $lowest->id], ImportPrintings::resolve([
            $this->row(['set_code' => 'fem', 'collector_number' => '33', 'name' => 'Armor Thrull']),
            $this->row(['set_code' => 'drk', 'collector_number' => '7', 'name' => 'Ashes to Ashes']),
        ]));
    }

    #[Test]
    public function a_double_faced_card_is_found_by_its_front_face_where_the_number_misses(): void
    {
        $delver = $this->printing('isd', 'Delver of Secrets // Insectile Aberration', '51');

        $this->assertSame([$delver->id], ImportPrintings::resolve([
            $this->row(['set_code' => 'isd', 'collector_number' => '51a', 'name' => 'Delver of Secrets']),
        ]));
    }

    #[Test]
    public function a_name_the_set_does_not_have_keeps_the_printing_at_the_number(): void
    {
        $forest = $this->printing('m21', 'Forest', '274');

        $this->assertSame([$forest->id, null], ImportPrintings::resolve([
            $this->row(['set_code' => 'm21', 'collector_number' => '274', 'name' => 'Wald']),
            $this->row(['set_code' => 'm21', 'collector_number' => '999', 'name' => 'Wald']),
        ]));
    }

    #[Test]
    public function a_set_named_instead_of_coded_is_found_by_its_name_folded_like_a_card_name(): void
    {
        $inn = $this->printing('fin', "Adventurer's Inn", '271', 'Final Fantasy');
        $sword = $this->printing('clb', 'Sword of the Animist', '343', "Commander Legends: Battle for Baldur's Gate");

        $this->assertSame(['first' => $inn->id, 'punctuation folded' => $sword->id, 'unknown set' => null, 'a code naming no set' => $inn->id], ImportPrintings::resolve([
            'first' => $this->row(['set_name' => 'final fantasy', 'collector_number' => '271', 'name' => "Adventurer's Inn"]),
            'punctuation folded' => $this->row(['set_name' => 'Commander Legends Battle for Baldurs Gate', 'collector_number' => '343', 'name' => 'Sword of the Animist']),
            'unknown set' => $this->row(['set_name' => 'Final Fantasy II', 'collector_number' => '271', 'name' => "Adventurer's Inn"]),
            'a code naming no set' => $this->row(['set_code' => 'ffx', 'set_name' => 'Final Fantasy', 'collector_number' => '271', 'name' => "Adventurer's Inn"]),
        ]));
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array{scryfall_id: ?string, set_code: string, set_name: string, collector_number: string, name: string}
     */
    private function row(array $values): array
    {
        return array_merge(['scryfall_id' => null, 'set_code' => '', 'set_name' => '', 'collector_number' => '', 'name' => ''], $values);
    }

    private function printing(string $code, string $name, string $number, ?string $setName = null): DefaultCard
    {
        $set = Set::firstOrCreate(['code' => $code], [
            'id' => (string) Str::uuid(),
            'name' => $setName ?? strtoupper($code),
            'released_at' => '2020-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/'.$code,
            'path' => $code,
        ]);
        $oracle = OracleCard::query()->where('name', $name)->first() ?? OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => CardNameNormalizer::normalize($name),
            'collector_number' => $number,
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 0,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => CardNameNormalizer::normalize($name),
            'collector_number' => $number,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 3,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
