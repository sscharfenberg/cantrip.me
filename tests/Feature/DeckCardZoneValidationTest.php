<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The generic card endpoints move cards between main, sideboard and
 * maybeboard only, and into the deck's own groups; the command zone and the
 * companion slot keep their own endpoints, which set `role` with the zone.
 */
class DeckCardZoneValidationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_card_cannot_be_added_straight_into_the_command_zone(): void
    {
        [$user, $deck] = $this->deck();
        $printing = $this->printing('Sol Ring');

        $this->actingAs($user)
            ->postJson("/api/decks/{$deck->id}/cards", ['default_card_id' => $printing->id, 'zone' => DeckZone::Command->value])
            ->assertJsonValidationErrors('zone');
        $this->actingAs($user)
            ->postJson("/api/decks/{$deck->id}/cards", ['default_card_id' => $printing->id, 'zone' => DeckZone::Maybe->value])
            ->assertCreated();
    }

    #[Test]
    public function a_commander_does_not_move_through_the_zone_endpoint(): void
    {
        [$user, $deck] = $this->deck();
        $commander = $this->row($deck, 'Atraxa', DeckZone::Command, DeckCardRole::Commander);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$commander->id}/move-zone", ['zone' => DeckZone::Main->value])
            ->assertJsonValidationErrors('zone');

        $this->assertSame(DeckZone::Command, $commander->fresh()->zone);
    }

    #[Test]
    public function a_card_does_not_move_into_the_command_zone_through_the_zone_endpoint(): void
    {
        [$user, $deck] = $this->deck();
        $card = $this->row($deck, 'Sol Ring', DeckZone::Main);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$card->id}/move-zone", ['zone' => DeckZone::Command->value])
            ->assertJsonValidationErrors('zone');
    }

    #[Test]
    public function a_card_cannot_join_another_decks_group(): void
    {
        [$user, $deck] = $this->deck();
        [, $otherDeck] = $this->deck($user);
        $foreign = DeckCategory::create(['deck_id' => $otherDeck->id, 'name' => 'Ramp']);
        $card = $this->row($deck, 'Sol Ring', DeckZone::Main);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$card->id}/category", ['category_id' => $foreign->id])
            ->assertJsonValidationErrors('category_id');

        $this->assertNull($card->fresh()->category_id);
    }

    #[Test]
    public function a_commander_cannot_join_a_group_or_change_zone_by_drag(): void
    {
        [$user, $deck] = $this->deck();
        $group = DeckCategory::create(['deck_id' => $deck->id, 'name' => 'Ramp']);
        $commander = $this->row($deck, 'Atraxa', DeckZone::Command, DeckCardRole::Commander);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$commander->id}/category", ['category_id' => $group->id])
            ->assertJsonValidationErrors('category_id');
        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$commander->id}/category", ['category_id' => null, 'zone' => DeckZone::Side->value])
            ->assertJsonValidationErrors('zone');

        $this->assertSame(DeckZone::Command, $commander->fresh()->zone);
        $this->assertNull($commander->fresh()->category_id);
    }

    #[Test]
    public function a_sideboard_card_dropped_on_a_new_group_joins_the_main_deck(): void
    {
        [$user, $deck] = $this->deck();
        $card = $this->row($deck, 'Pyroblast', DeckZone::Side);

        $this->actingAs($user)
            ->post("/decks/{$deck->id}/categories", ['group_name' => 'Answers', 'card_id' => $card->id])
            ->assertSessionHasNoErrors();

        $card->refresh();
        $this->assertSame(DeckZone::Main, $card->zone);
        $this->assertSame('Answers', DeckCategory::query()->find($card->category_id)?->name);
    }

    #[Test]
    public function the_partner_cannot_be_the_commander_itself(): void
    {
        [$user, $deck] = $this->deck();
        $commander = $this->row($deck, 'Atraxa', DeckZone::Command, DeckCardRole::Commander);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/commander", [
                'commander_id' => $commander->oracle_card_id,
                'companion_id' => $commander->oracle_card_id,
            ])
            ->assertJsonValidationErrors('companion_id');
    }

    /**
     * @return array{0: User, 1: Deck}
     */
    private function deck(?User $user = null): array
    {
        $user ??= User::factory()->create();

        return [$user, Deck::create([
            'user_id' => $user->id,
            'name' => 'Deck '.Str::random(4),
            'format' => CardFormat::Commander->value,
        ])];
    }

    private function row(Deck $deck, string $name, DeckZone $zone, ?DeckCardRole $role = null): DeckCard
    {
        $printing = $this->printing($name);

        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'role' => $role?->value,
            'quantity' => 1,
        ]);
    }

    private function printing(string $name): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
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
            'name' => $name,
            'searchable_name' => strtolower($name),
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
