<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Enums\Game;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Pauper Commander's command zone. Its commander is an uncommon creature,
 * Vehicle or Spacecraft — legendary or not — and a Background beside it must
 * be uncommon too; the rest of the deck is commons. Scryfall's
 * `paupercommander` legality describes only that rest: the uncommon
 * creatures that lead the decks are `not_legal` there. So the command zone
 * goes by the printings — at uncommon, on paper or Magic Online, outside
 * joke and memorabilia sets — and the format's bans.
 */
class PauperCommanderTest extends TestCase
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
    public function the_picker_offers_the_cards_printed_at_uncommon(): void
    {
        $druid = $this->card('Tidal Druid', 'Creature — Merfolk Druid', printings: [['uncommon', Game::Paper]]);
        $online = $this->card('Tidal Ranger', 'Creature — Merfolk Scout', printings: [['uncommon', Game::Mtgo]]);
        $vehicle = $this->card('Tidal Skiff', 'Artifact — Vehicle', printings: [['uncommon', Game::Paper]]);
        $commonLegend = $this->card('Tidal Legend', 'Legendary Creature — Merfolk', legality: 'legal', printings: [['common', Game::Paper]]);
        $arenaOnly = $this->card('Tidal Spirit', 'Creature — Spirit', printings: [['uncommon', Game::Arena]]);
        $joke = $this->card('Tidal Clown', 'Creature — Clown', printings: [['uncommon', Game::Paper, 'funny']]);
        $banned = $this->card('Tidal Tyrant', 'Creature — Merfolk', legality: 'banned', printings: [['uncommon', Game::Paper]]);
        $land = $this->card('Tidal Grove', 'Land Creature — Forest Dryad', printings: [['uncommon', Game::Paper]]);
        $instant = $this->card('Tidal Surge', 'Instant', printings: [['uncommon', Game::Paper]]);

        $offered = $this->getJson('/api/commander?format=paupercommander&q=tidal')->assertOk()->json('*.id');

        $this->assertEqualsCanonicalizing([$druid->id, $online->id, $vehicle->id], $offered);
        $this->assertNotContains($commonLegend->id, $offered);
        foreach ([$arenaOnly, $joke, $banned, $land, $instant] as $card) {
            $this->assertNotContains($card->id, $offered, $card->name);
        }
        // Commander keeps its own rule: legendary creatures from its pool.
        $this->assertSame([$commonLegend->id], $this->getJson('/api/commander?format=commander&q=tidal')->assertOk()->json('*.id'));
    }

    #[Test]
    public function only_an_uncommon_background_joins_the_commander(): void
    {
        $this->card('Cloaked Hero', 'Creature — Human', 'Choose a Background (You can have a Background as a second commander.)', printings: [['uncommon', Game::Paper]]);
        $uncommon = $this->card('Cloaked Guild', 'Legendary Enchantment — Background', printings: [['uncommon', Game::Paper]]);
        $common = $this->card('Cloaked Tavern', 'Legendary Enchantment — Background', legality: 'legal', printings: [['common', Game::Paper]]);

        $offered = $this->getJson('/api/commander?format=paupercommander&q=cloaked&background=1')->assertOk()->json('*.id');

        $this->assertContains($uncommon->id, $offered);
        $this->assertNotContains($common->id, $offered);
    }

    #[Test]
    public function the_legality_panel_judges_the_commander_by_its_printings(): void
    {
        $user = User::factory()->create();
        $uncommon = $this->card('Tidal Druid', 'Creature — Merfolk Druid', printings: [['uncommon', Game::Paper]]);
        $commonOnly = $this->card('Tidal Legend', 'Legendary Creature — Merfolk', legality: 'legal', printings: [['common', Game::Paper]]);
        $uncommonInThe99 = $this->card('Tidal Ranger', 'Creature — Merfolk Scout', printings: [['uncommon', Game::Paper]]);
        $banned = $this->card('Tidal Tyrant', 'Creature — Merfolk', legality: 'banned', printings: [['uncommon', Game::Paper]]);

        $legal = $this->deck($user, $uncommon, [$uncommonInThe99]);
        $commonLed = $this->deck($user, $commonOnly, []);
        $bannedLed = $this->deck($user, $banned, []);

        $this->assertSame([$this->row($legal, $uncommonInThe99)->id], $this->poolViolations($legal));
        $this->assertSame([$this->row($commonLed, $commonOnly)->id], $this->poolViolations($commonLed));
        $this->assertSame([$this->row($bannedLed, $banned)->id], $this->poolViolations($bannedLed));
    }

    #[Test]
    public function a_saved_background_must_be_uncommon_too(): void
    {
        $user = User::factory()->create();
        $hero = $this->card('Cloaked Hero', 'Creature — Human', 'Choose a Background (You can have a Background as a second commander.)', printings: [['uncommon', Game::Paper]]);
        $uncommon = $this->card('Cloaked Guild', 'Legendary Enchantment — Background', printings: [['uncommon', Game::Paper]]);
        $common = $this->card('Cloaked Tavern', 'Legendary Enchantment — Background', legality: 'legal', printings: [['common', Game::Paper]]);
        $create = fn (OracleCard $background) => $this->actingAs($user)->post('/decks/add', [
            'format' => 'paupercommander',
            'deck_name' => 'Pauper',
            'commander_id' => $hero->id,
            'companion_id' => $background->id,
        ]);

        $create($common)->assertSessionHasErrors(['companion_id']);
        $create($uncommon)->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_deck_page_reads_the_command_zone_by_its_printings(): void
    {
        $user = User::factory()->create();
        $uncommon = $this->card('Tidal Druid', 'Creature — Merfolk Druid', printings: [['uncommon', Game::Paper]]);
        $deck = $this->deck($user, $uncommon, []);

        $violations = $this->actingAs($user)->get("/decks/{$deck->id}")
            ->assertOk()
            ->viewData('page')['props']['violations'];

        $this->assertNull(collect($violations)->firstWhere('type', 'pool_legality'));
    }

    /**
     * @param  list<array{0: string, 1: Game, 2?: string}>  $printings  rarity, game, set type
     */
    private function card(string $name, string $typeLine, string $oracleText = '', string $legality = 'not_legal', array $printings = []): OracleCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 2,
            'color_identity' => 'U',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        $hasBody = str_contains($typeLine, 'Creature') || str_contains($typeLine, 'Vehicle');
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'face_index' => 0,
            'name' => $name,
            'type_line' => $typeLine,
            'oracle_text' => $oracleText,
            'power' => $hasBody ? '2' : null,
            'toughness' => $hasBody ? '2' : null,
        ]);
        OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => 'paupercommander', 'legality' => $legality]);
        OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => 'commander', 'legality' => 'legal']);
        foreach ($printings as $i => $printing) {
            $this->printing($oracle, $printing[0], $printing[1], $printing[2] ?? 'expansion', (string) ($i + 1));
        }

        return $oracle;
    }

    private function printing(OracleCard $oracle, string $rarity, Game $game, string $setType, string $number): DefaultCard
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Set '.Str::random(6),
            'code' => Str::lower(Str::random(4)),
            'set_type' => $setType,
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/set/x.svg',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => $number,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => $game->value,
            'rarity' => $rarity,
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }

    /**
     * @param  list<OracleCard>  $main
     */
    private function deck(User $user, OracleCard $commander, array $main): Deck
    {
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Pauper', 'format' => CardFormat::PauperCommander->value]);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $commander->id,
            'default_card_id' => $commander->defaults()->value('id'),
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);
        foreach ($main as $card) {
            DeckCard::create([
                'deck_id' => $deck->id,
                'oracle_card_id' => $card->id,
                'default_card_id' => $card->defaults()->value('id'),
                'zone' => DeckZone::Main->value,
                'quantity' => 1,
            ]);
        }

        return $deck;
    }

    private function row(Deck $deck, OracleCard $card): DeckCard
    {
        return $deck->deckCards()->where('oracle_card_id', $card->id)->firstOrFail();
    }

    /**
     * @return list<string>
     */
    private function poolViolations(Deck $deck): array
    {
        $deck->load([
            'commanders.oracleCard',
            'companion',
            'deckCards.oracleCard.faces',
            'deckCards.oracleCard.legalities' => fn ($q) => $q->where('format', CardFormat::PauperCommander->value),
        ]);

        return collect(DeckValidator::validate($deck))->firstWhere('type', 'pool_legality')['card_ids'] ?? [];
    }
}
