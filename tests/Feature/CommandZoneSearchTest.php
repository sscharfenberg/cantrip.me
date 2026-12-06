<?php

namespace Tests\Feature;

use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The command-zone pickers offer what the format lets lead or join a deck:
 * no restricted commander in Duel Commander, a whole pairing pool listed
 * without a name, colourless signature spells for a colourless oathbreaker.
 */
class CommandZoneSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The name ranking every card search shares orders by CHAR_LENGTH,
        // which Postgres has and SQLite lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('CHAR_LENGTH', fn ($value): int => mb_strlen((string) $value), 1);
    }

    #[Test]
    public function duel_commander_does_not_offer_a_restricted_commander(): void
    {
        $hero = $this->card('Restricted Hero', 'W', 'Legendary Creature — Human', legalities: ['duel' => 'restricted', 'commander' => 'legal']);

        $this->assertNotContains($hero->id, $this->getJson('/api/commander?format=duel&q=hero')->assertOk()->json('*.id'));
        $this->assertContains($hero->id, $this->getJson('/api/commander?format=commander&q=hero')->assertOk()->json('*.id'));
        $this->assertContains($hero->id, $this->getJson('/api/commander?format=duel&q=hero&rule0=1')->assertOk()->json('*.id'));
    }

    #[Test]
    public function a_listed_pairing_pool_is_not_cut_short_by_the_rest_of_the_format(): void
    {
        $cards = $faces = $legalities = [];
        for ($i = 0; $i < 510; $i++) {
            $id = (string) Str::uuid();
            $name = sprintf('Filler %03d', $i);
            $cards[] = ['id' => $id, 'name' => $name, 'searchable_name' => strtolower($name), 'collector_number' => '1', 'layout' => 'normal', 'lang' => 'en', 'cmc' => 2, 'color_identity' => 'G', 'scryfall_uri' => 'https://example.com/'.$i];
            $faces[] = ['id' => (string) Str::uuid(), 'oracle_card_id' => $id, 'face_index' => 0, 'name' => $name, 'type_line' => 'Legendary Creature — Elf', 'oracle_text' => '', 'power' => '1', 'toughness' => '1'];
            $legalities[] = ['oracle_card_id' => $id, 'format' => 'commander', 'legality' => 'legal'];
        }
        foreach (array_chunk($cards, 100) as $chunk) {
            DB::table('oracle_cards')->insert($chunk);
        }
        foreach (array_chunk($faces, 100) as $chunk) {
            DB::table('oracle_card_faces')->insert($chunk);
        }
        foreach (array_chunk($legalities, 100) as $chunk) {
            DB::table('legalities')->insert($chunk);
        }
        $friend = $this->card('A Friend With A Rather Long Name', 'U', 'Legendary Creature — Human', 'Friends forever (You can have two commanders if both have friends forever.)');

        $this->assertSame([$friend->id], $this->getJson('/api/commander?format=commander&friends_forever=1')->assertOk()->json('*.id'));
    }

    #[Test]
    public function a_colourless_oathbreaker_is_offered_colourless_spells_only(): void
    {
        $red = $this->card('Bolt Red', 'R', 'Instant', legalities: ['oathbreaker' => 'legal']);
        $colourless = $this->card('Bolt Grey', null, 'Instant', legalities: ['oathbreaker' => 'legal']);

        $this->assertSame([$colourless->id], $this->getJson('/api/oathbreaker?format=oathbreaker&type=spell&q=bolt&ci=')->assertOk()->json('*.id'));
        $this->assertEqualsCanonicalizing(
            [$red->id, $colourless->id],
            $this->getJson('/api/oathbreaker?format=oathbreaker&type=spell&q=bolt')->assertOk()->json('*.id'),
        );
    }

    #[Test]
    public function search_parameters_must_be_single_strings(): void
    {
        $this->getJson('/api/commander?format=commander&friends_forever=1&partner_type[]=x')->assertUnprocessable();
        $this->getJson('/api/commander?format[]=commander&q=hero')->assertUnprocessable();
        $this->getJson('/api/oathbreaker?format=oathbreaker&type=spell&q[]=bolt')->assertUnprocessable();
    }

    /**
     * @param  array<string, string>  $legalities  format => legality
     */
    private function card(string $name, ?string $identity, string $typeLine, string $oracleText = '', array $legalities = ['commander' => 'legal']): OracleCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 2,
            'color_identity' => $identity,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        $isCreature = str_contains($typeLine, 'Creature');
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'face_index' => 0,
            'name' => $name,
            'type_line' => $typeLine,
            'oracle_text' => $oracleText,
            'power' => $isCreature ? '2' : null,
            'toughness' => $isCreature ? '2' : null,
        ]);
        foreach ($legalities as $format => $legality) {
            OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => $format, 'legality' => $legality]);
        }

        return $oracle;
    }
}
