<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Verifies that {@see DeckValidator} surfaces the `commander_banned`
 * violation when a deck's commander is on the active format's
 * banned-as-commander overlay (Duel Commander has its own list for
 * cards that are legal in the 99 but banned from the command zone).
 *
 * Skipped on the staging suite — uses RefreshDatabase + a small set
 * of synthetic OracleCard rows.
 */
class DeckValidatorCommanderBanTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function flags_breya_as_banned_commander_in_duel(): void
    {
        $user = User::factory()->create();
        $breya = $this->makeOracleCard('Breya, Etherium Shaper');
        $deck = $this->makeDeck($user->id, CardFormat::Duel);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $breya->id,
            'default_card_id' => $this->makeDefaultCard($breya)->id,
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);
        $deck->load(['commanders.oracleCard', 'companion', 'deckCards.oracleCard']);

        $violations = DeckValidator::validate($deck);

        $banned = collect($violations)->firstWhere('type', 'commander_banned');
        $this->assertNotNull($banned, 'expected a commander_banned violation');
        $this->assertSame(['Breya, Etherium Shaper'], $banned['names']);
    }

    #[Test]
    public function does_not_flag_breya_in_regular_commander(): void
    {
        $user = User::factory()->create();
        $breya = $this->makeOracleCard('Breya, Etherium Shaper');
        $deck = $this->makeDeck($user->id, CardFormat::Commander);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $breya->id,
            'default_card_id' => $this->makeDefaultCard($breya)->id,
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);
        $deck->load(['commanders.oracleCard', 'companion', 'deckCards.oracleCard']);

        $violations = DeckValidator::validate($deck);

        $this->assertNull(
            collect($violations)->firstWhere('type', 'commander_banned'),
            'commander_banned must not fire outside Duel Commander'
        );
    }

    #[Test]
    public function flags_a_commander_restricted_in_duel(): void
    {
        $user = User::factory()->create();
        $commander = $this->makeOracleCard('Some Restricted Legend');
        OracleCardLegality::create(['oracle_card_id' => $commander->id, 'format' => 'duel', 'legality' => 'restricted']);
        $deck = $this->makeDeck($user->id, CardFormat::Duel);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $commander->id,
            'default_card_id' => $this->makeDefaultCard($commander)->id,
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);
        $deck->load(['commanders.oracleCard', 'companion', 'deckCards.oracleCard.legalities']);

        $banned = collect(DeckValidator::validate($deck))->firstWhere('type', 'commander_banned');

        $this->assertSame(['Some Restricted Legend'], $banned['names'] ?? null);
    }

    #[Test]
    public function a_restricted_card_is_limited_to_one_copy_in_vintage(): void
    {
        $user = User::factory()->create();
        $ancestral = $this->makeOracleCard('Ancestral Recall');
        OracleCardLegality::create(['oracle_card_id' => $ancestral->id, 'format' => 'vintage', 'legality' => 'restricted']);
        $deck = $this->makeDeck($user->id, CardFormat::Vintage);
        $row = DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $ancestral->id,
            'default_card_id' => $this->makeDefaultCard($ancestral)->id,
            'zone' => DeckZone::Main->value,
            'quantity' => 1,
        ]);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$row->id}/quantity", ['delta' => 1])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'exceeds_max_copies']);

        $row->update(['quantity' => 2]);
        $deck->load(['commanders.oracleCard', 'companion', 'deckCards.oracleCard.legalities', 'deckCards.oracleCard.faces']);
        $copyLimit = collect(DeckValidator::validate($deck))->firstWhere('type', 'copy_limit');
        $this->assertSame([$row->id], $copyLimit['card_ids'] ?? null);
    }

    private function makeOracleCard(string $name): OracleCard
    {
        return OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 4,
            'color_identity' => 'WUBR',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
    }

    private function makeDeck(string $userId, CardFormat $format): Deck
    {
        return Deck::create([
            'user_id' => $userId,
            'name' => 'Test Deck',
            'format' => $format->value,
        ]);
    }

    private function makeDefaultCard(OracleCard $oracle): DefaultCard
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set '.Str::random(6),
            'code' => Str::lower(Str::random(3)),
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/sets/test',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
