<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\BracketSuggestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The bracket hint reads the cards the deck plays — main deck, command
 * zone, companion — and not the sideboard or maybeboard.
 */
class BracketSuggestionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function sideboard_and_maybeboard_cards_do_not_raise_the_hint(): void
    {
        $deck = Deck::create(['user_id' => User::factory()->create()->id, 'name' => 'Deck', 'format' => CardFormat::Commander->value]);
        $this->row($deck, 'Armageddon', DeckZone::Maybe, mld: true);
        $this->row($deck, 'Rhystic Study', DeckZone::Side, gameChanger: true);

        $this->assertNull(BracketSuggestionService::suggest($deck->load('deckCards')));
    }

    #[Test]
    public function the_main_deck_command_zone_and_companion_count(): void
    {
        $deck = Deck::create(['user_id' => User::factory()->create()->id, 'name' => 'Deck', 'format' => CardFormat::Commander->value]);
        $this->row($deck, 'Rhystic Study', DeckZone::Main, gameChanger: true);
        $this->row($deck, 'Kinnan, Bonder Prodigy', DeckZone::Command, gameChanger: true, role: DeckCardRole::Commander);
        $this->row($deck, 'Gyruda, Doom of Depths', DeckZone::Companion, gameChanger: true, role: DeckCardRole::Companion);

        $this->assertSame(
            ['minimum' => 3, 'reason' => 'game_changers', 'game_changers' => 3, 'mld' => 0],
            BracketSuggestionService::suggest($deck->load('deckCards')),
        );
    }

    private function row(Deck $deck, string $name, DeckZone $zone, bool $gameChanger = false, bool $mld = false, ?DeckCardRole $role = null): void
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 3,
            'color_identity' => 'U',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
            'game_changer' => $gameChanger,
            'mld' => $mld,
        ]);
        $set = Set::firstOrCreate(['code' => 'tst'], [
            'id' => (string) Str::uuid(),
            'name' => 'Test Set',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);
        $printing = DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'role' => $role?->value,
            'quantity' => 1,
        ]);
    }
}
