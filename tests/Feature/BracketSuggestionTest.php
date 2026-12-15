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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The bracket hint reads the cards the deck plays — main deck, command
 * zone, companion — and not the sideboard or maybeboard, and suggests the
 * lowest bracket their Game Changers, Permanent Fast Mana and mass land
 * denial allow (Commander Brackets, December 14, 2026).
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
            ['minimum' => 3, 'reason' => 'game_changers', 'game_changers' => 3, 'fast_mana' => 0, 'mld' => 0],
            BracketSuggestionService::suggest($deck->load('deckCards')),
        );
    }

    /**
     * @param  array<string, array{game_changer: bool, mld?: bool}>  $cards  name → flags
     * @param  array{minimum: int, reason: string, game_changers: int, fast_mana: int, mld: int}|null  $expected
     */
    #[Test]
    #[DataProvider('decks')]
    public function it_suggests_the_lowest_bracket_the_cards_allow(array $cards, ?array $expected): void
    {
        $deck = Deck::create(['user_id' => User::factory()->create()->id, 'name' => 'Deck', 'format' => CardFormat::Commander->value]);
        foreach ($cards as $name => $flags) {
            $this->row($deck, $name, DeckZone::Main, gameChanger: $flags['game_changer'], mld: $flags['mld'] ?? false);
        }

        $this->assertSame($expected, BracketSuggestionService::suggest($deck->load('deckCards')));
    }

    /**
     * @return array<string, array{array<string, array{game_changer: bool, mld?: bool}>, array<string, int|string>|null}>
     */
    public static function decks(): array
    {
        $gameChangers = fn (string ...$names): array => array_fill_keys($names, ['game_changer' => true]);
        $others = ['Rhystic Study', 'Demonic Tutor', 'Cyclonic Rift', 'Smothering Tithe', 'Force of Will', 'Necropotence', 'Vampiric Tutor'];

        return [
            'nothing that counts' => [['Sol Ring' => ['game_changer' => false]], null],
            'three Game Changers: bracket 3' => [
                $gameChangers(...array_slice($others, 0, 3)),
                ['minimum' => 3, 'reason' => 'game_changers', 'game_changers' => 3, 'fast_mana' => 0, 'mld' => 0],
            ],
            'one fast-mana Game Changer: bracket 4, though one Game Changer alone allows 3' => [
                $gameChangers('Mana Vault'),
                ['minimum' => 4, 'reason' => 'fast_mana', 'game_changers' => 1, 'fast_mana' => 1, 'mld' => 0],
            ],
            'four Game Changers: bracket 4' => [
                $gameChangers(...array_slice($others, 0, 4)),
                ['minimum' => 4, 'reason' => 'game_changers', 'game_changers' => 4, 'fast_mana' => 0, 'mld' => 0],
            ],
            'six Game Changers, three of them fast mana: still bracket 4' => [
                $gameChangers('Mana Vault', 'Ancient Tomb', 'Chrome Mox', ...array_slice($others, 0, 3)),
                ['minimum' => 4, 'reason' => 'game_changers', 'game_changers' => 6, 'fast_mana' => 3, 'mld' => 0],
            ],
            'seven Game Changers: bracket 5' => [
                $gameChangers(...$others),
                ['minimum' => 5, 'reason' => 'game_changers', 'game_changers' => 7, 'fast_mana' => 0, 'mld' => 0],
            ],
            'four fast-mana Game Changers: bracket 5, though four Game Changers allow 4' => [
                $gameChangers('Mana Vault', 'Ancient Tomb', 'Chrome Mox', "Gaea's Cradle"),
                ['minimum' => 5, 'reason' => 'fast_mana', 'game_changers' => 4, 'fast_mana' => 4, 'mld' => 0],
            ],
            'a listed name Scryfall does not mark as a Game Changer is no fast mana' => [
                ['Mana Vault' => ['game_changer' => false]],
                null,
            ],
            'mass land denial: bracket 5, named before the Game Changers that ask for it too' => [
                ['Armageddon' => ['game_changer' => false, 'mld' => true], ...$gameChangers(...$others)],
                ['minimum' => 5, 'reason' => 'mld', 'game_changers' => 7, 'fast_mana' => 0, 'mld' => 1],
            ],
        ];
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
