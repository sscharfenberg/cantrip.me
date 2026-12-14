<?php

namespace Tests\Feature;

use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Services\CardNameNormalizer;
use App\Services\DeckList\DeckListParser;
use App\Services\DeckList\DeckTableList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A deck table of a card-scanner app read as the deck list the list import
 * reviews: each card's printing kept where an id or set and number find it,
 * its finish, and the sections its columns place it in.
 */
class DeckTableListTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_scryfall_id_or_set_and_number_keep_the_printing_as_the_list_writes_it(): void
    {
        $signet = $this->printing('cmm', 'Arcane Signet', '1009');
        $sol = $this->printing('plst', 'Sol Ring', 'ZEN-213');
        $this->printing('fin', "Adventurer's Inn", '271', 'Final Fantasy');

        $list = DeckTableList::convert(implode("\n", [
            "QuantityX\tEdition\tName\tCollector's number\tIs Commander?\tFoil\tScryfall ID",
            "1x\tCommander Masters\tArcane Signet\t1009\t\tFoil\t{$signet->id}",
            "1x\tFinal Fantasy\tAdventurer's Inn\t271\t\t\t",
            "2x\tNowhere\tCommand Tower\t1\t\tEtched\t".Str::uuid(),
            "1x\tThe List\tSol Ring\t\t\t\t{$sol->id}",
        ]));

        $this->assertSame("Deck\n1 Arcane Signet (CMM) 1009 *F*\n1 Adventurer's Inn (FIN) 271\n2 Command Tower *E*\n1 Sol Ring (PLST) ZEN-213\n", $list['text']);
        $this->assertSame('delverlens', $list['app']);

        $lines = DeckListParser::parse($list['text'])['lines'];
        $this->assertSame(
            [['cmm', '1009', 'foil'], ['fin', '271', null], [null, null, 'etched'], ['plst', 'ZEN-213', null]],
            array_map(fn (array $line): array => [$line['set'], $line['number'], $line['finish']], $lines),
        );
    }

    #[Test]
    public function the_sections_a_column_names_become_the_lists_sections(): void
    {
        $list = DeckTableList::convert(implode("\n", [
            'Count,Name,Section',
            '1,Sol Ring,main',
            '1,Pyroblast,sideboard',
            '1,Goblin Lackey,Considering',
            '1,Krenko Mob Boss,Commander',
        ]));

        $this->assertSame("Commander\n1 Krenko Mob Boss\nDeck\n1 Sol Ring\nSideboard\n1 Pyroblast\nMaybeboard\n1 Goblin Lackey\n", $list['text']);
        $this->assertSame(
            ['command', 'main', 'side', 'maybe'],
            array_column(DeckListParser::parse($list['text'])['lines'], 'zone'),
        );
    }

    #[Test]
    public function an_edition_is_read_as_a_set_code_and_else_as_a_set_name(): void
    {
        $this->printing('c21', 'Sol Ring', '263', 'Commander 2021');
        $this->printing('mir', 'Lion\'s Eye Diamond', '307', 'Mirage');

        $list = DeckTableList::convert(implode("\n", [
            'Count,Tradelist Count,Name,Edition,Condition,Language,Foil,Collector Number',
            '1,0,Sol Ring,c21,Near Mint,English,,263',
            "1,0,Lion's Eye Diamond,Mirage,Near Mint,English,foil,307",
        ]));

        $this->assertSame("Deck\n1 Sol Ring (C21) 263\n1 Lion's Eye Diamond (MIR) 307 *F*\n", $list['text']);
    }

    #[Test]
    public function a_category_column_is_handed_on_for_the_parser_to_place(): void
    {
        $list = DeckTableList::convert(implode("\n", [
            'Quantity,Name,Category',
            '1,Krenko Mob Boss,Commander',
            '1,Pyroblast,Sideboard',
            '1,Sol Ring,"Ramp,Artifact"',
            '1,Goblin Lackey,Creature',
            '1,Lightning Bolt,[Removal]',
        ]));

        $this->assertSame("Deck\n1 Krenko Mob Boss [Commander]\n1 Pyroblast [Sideboard]\n1 Sol Ring [Ramp]\n1 Goblin Lackey [Creature]\n1 Lightning Bolt [Removal]\n", $list['text']);
        $lines = DeckListParser::parse($list['text'])['lines'];
        $this->assertSame(
            [['command', null], ['side', null], ['main', 'Ramp'], ['main', null], ['main', 'Removal']],
            array_map(fn (array $line): array => [$line['zone'], $line['category']], $lines),
        );
    }

    #[Test]
    public function a_table_without_a_count_and_a_card_name_or_without_cards_is_none(): void
    {
        $this->assertNull(DeckTableList::convert("Title,Notes\nMy deck,Sol Ring first\n"));
        $this->assertNull(DeckTableList::convert("Count,Name\n0,Sol Ring\n,Forest\n"));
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
        $oracle = OracleCard::create([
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
            'finishes' => 7,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
