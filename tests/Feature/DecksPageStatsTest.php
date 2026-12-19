<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\Set;
use App\Models\User;
use App\Services\StatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The decks page's stats read from the decks' cards: each deck's average
 * mana value (as the deck page's mana curve reads it) and the card types
 * across every deck.
 */
class DecksPageStatsTest extends TestCase
{
    use RefreshDatabase;

    private ?Set $set = null;

    #[Test]
    public function a_decks_average_mana_value_leaves_out_lands_the_sideboard_the_maybeboard_and_the_companion(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'Boros', 'RW');

        $this->row($deck, $this->oracle('Two-drop', 'Creature — Human', 2), DeckZone::Main, 3);
        $this->row($deck, $this->oracle('Five-drop', 'Sorcery', 5), DeckZone::Main, 1);
        $this->row($deck, $this->oracle('Commander', 'Legendary Creature — Angel', 6), DeckZone::Command, 1);
        $this->row($deck, $this->oracle('Mountain', 'Basic Land — Mountain', 0), DeckZone::Main, 30);
        $this->row($deck, $this->oracle('Side spell', 'Instant', 9), DeckZone::Side, 1);
        $this->row($deck, $this->oracle('Maybe spell', 'Instant', 9), DeckZone::Maybe, 1);
        $this->row($deck, $this->oracle('Companion', 'Legendary Creature — Cat', 9), DeckZone::Companion, 1);

        $stats = StatsService::forUserDecks($user);

        // (3 × 2 + 5 + 6) / 5 = 3.4
        $this->assertSame([['id' => $deck->id, 'name' => 'Boros', 'colors' => 'RW', 'average' => 3.4]], $stats['manaValues']);
    }

    #[Test]
    public function a_spell_with_a_land_on_its_back_counts_by_its_front_face(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'Modal', 'G');
        $modal = $this->oracle('Spell // Land', 'Sorcery', 4);
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $modal->id,
            'name' => 'Land side',
            'type_line' => 'Land',
            'face_index' => 1,
        ]);
        $this->row($deck, $modal, DeckZone::Main, 1);

        $this->assertSame(4.0, StatsService::forUserDecks($user)['manaValues'][0]['average']);
    }

    #[Test]
    public function decks_are_listed_lowest_average_first_and_a_deck_without_spells_is_left_out(): void
    {
        $user = User::factory()->create();
        $high = $this->deck($user, 'High', 'U');
        $low = $this->deck($user, 'Low', 'B');
        $lands = $this->deck($user, 'Lands only', 'G');
        $this->deck($user, 'Empty', null);
        $this->row($high, $this->oracle('Big', 'Sorcery', 7), DeckZone::Main, 1);
        $this->row($low, $this->oracle('Small', 'Instant', 1), DeckZone::Main, 1);
        $this->row($lands, $this->oracle('Forest', 'Basic Land — Forest', 0), DeckZone::Main, 10);

        $names = array_column(StatsService::forUserDecks($user)['manaValues'], 'name');

        $this->assertSame(['Low', 'High'], $names);
    }

    #[Test]
    public function the_types_count_copies_across_every_deck_a_card_of_two_types_in_both(): void
    {
        $user = User::factory()->create();
        $built = $this->deck($user, 'Built', 'W');
        $archived = $this->deck($user, 'Archived', 'W', DeckState::Archived);

        $this->row($built, $this->oracle('Golem', 'Artifact Creature — Golem', 3), DeckZone::Main, 2);
        $this->row($built, $this->oracle('Plains', 'Basic Land — Plains', 0), DeckZone::Main, 10);
        $this->row($built, $this->oracle('Commander', 'Legendary Creature — Human', 3), DeckZone::Command, 1);
        $this->row($built, $this->oracle('Companion', 'Legendary Creature — Cat', 3), DeckZone::Companion, 1);
        $this->row($built, $this->oracle('Sided', 'Instant', 1), DeckZone::Side, 4);
        $this->row($built, $this->oracle('Maybe', 'Sorcery', 1), DeckZone::Maybe, 4);
        $this->row($archived, $this->oracle('Saga', 'Enchantment — Saga', 3), DeckZone::Main, 1);

        $this->assertSame([
            'Creature' => 4,
            'Planeswalker' => 0,
            'Battle' => 0,
            'Artifact' => 2,
            'Enchantment' => 1,
            'Instant' => 0,
            'Sorcery' => 0,
            'Land' => 10,
        ], StatsService::forUserDecks($user)['types']);
    }

    #[Test]
    public function only_the_users_own_decks_count(): void
    {
        $user = User::factory()->create();
        $other = $this->deck(User::factory()->create(), 'Not mine', 'R');
        $this->row($other, $this->oracle('Bolt', 'Instant', 1), DeckZone::Main, 4);

        $stats = StatsService::forUserDecks($user);

        $this->assertSame([], $stats['manaValues']);
        $this->assertSame(0, array_sum($stats['types']));
    }

    #[Test]
    public function the_decks_page_ships_both(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'Shipped', 'U');
        $this->row($deck, $this->oracle('Counterspell', 'Instant', 2), DeckZone::Main, 1);

        $this->actingAs($user)->get('/decks')
            ->assertInertia(fn ($page) => $page
                ->where('stats.manaValues.0.name', 'Shipped')
                ->where('stats.manaValues.0.average', 2)
                ->where('stats.types.Instant', 1));
    }

    private function deck(User $user, string $name, ?string $colors, DeckState $state = DeckState::Built): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => $name,
            'format' => CardFormat::Commander->value,
            'state' => $state->value,
            'colors' => $colors,
        ]);
    }

    private function oracle(string $name, string $typeLine, float $manaValue): OracleCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => $manaValue,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'name' => $name,
            'type_line' => $typeLine,
            'face_index' => 0,
        ]);

        $this->set ??= Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test set',
            'code' => 'tst',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);
        DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $this->set->id,
            'oracle_id' => $oracle->id,
        ]);

        return $oracle;
    }

    private function row(Deck $deck, OracleCard $oracle, DeckZone $zone, int $quantity): void
    {
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => DefaultCard::query()->where('oracle_id', $oracle->id)->value('id'),
            'zone' => $zone->value,
            'quantity' => $quantity,
        ]);
    }
}
