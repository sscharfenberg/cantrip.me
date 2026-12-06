<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The writes that claim stacks for a deck — "Add all to collection" and
 * "Assign physical copy" — cover only a card's open copies, need the
 * collection integration switched on, and (assign) explicit tracking.
 * Freeing a claim stays allowed in every mode.
 */
class DeckClaimWritesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function add_all_mints_a_stack_for_the_open_copies_only(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'A');
        $bolt = $this->printing('Lightning Bolt');
        $ring = $this->printing('Sol Ring');
        $partly = $this->deckCard($deck, $bolt, 4);
        $partly->cardStacks()->attach($this->stack($user, $bolt, 1)->id);
        $whole = $this->deckCard($deck, $ring, 2);
        $whole->cardStacks()->attach($this->stack($user, $ring, 2)->id);

        $this->actingAs($user)
            ->post("/decks/{$deck->id}/add-all-to-collection", [])
            ->assertRedirect();

        $this->assertSame([1, 3], $partly->cardStacks()->orderBy('card_stacks.amount')->pluck('card_stacks.amount')->all());
        $this->assertSame([2], $whole->cardStacks()->pluck('card_stacks.amount')->all());
        $this->assertSame(3, CardStack::query()->count());
        $this->assertSame('C', $deck->fresh()->collection_mode);
    }

    #[Test]
    public function add_all_is_refused_while_the_collection_integration_is_off(): void
    {
        $user = User::factory()->create(['collection_integration_enabled' => false]);
        $deck = $this->deck($user, 'C');
        $this->deckCard($deck, $this->printing('Lightning Bolt'), 4);

        $this->actingAs($user)
            ->post("/decks/{$deck->id}/add-all-to-collection", [])
            ->assertForbidden();

        $this->assertSame(0, CardStack::query()->count());
    }

    #[Test]
    public function assigning_a_stack_needs_explicit_tracking_with_the_integration_on(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'B');
        $bolt = $this->printing('Lightning Bolt');
        $card = $this->deckCard($deck, $bolt, 1);
        $stack = $this->stack($user, $bolt, 1);
        $url = "/api/decks/{$deck->id}/cards/{$card->id}/assigned-stacks";

        $this->actingAs($user)->patchJson($url, ['card_stack_id' => $stack->id])->assertForbidden();

        $deck->update(['collection_mode' => 'C']);
        $user->update(['collection_integration_enabled' => false]);
        $this->actingAs($user->fresh())->patchJson($url, ['card_stack_id' => $stack->id])->assertForbidden();
        $this->assertFalse($card->cardStacks()->exists());

        $user->update(['collection_integration_enabled' => true]);
        $this->actingAs($user->fresh())->patchJson($url, ['card_stack_id' => $stack->id])->assertNoContent();
        $this->assertSame([$stack->id], $card->cardStacks()->pluck('card_stacks.id')->all());
    }

    #[Test]
    public function clearing_an_assignment_stays_allowed_outside_explicit_tracking(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'A');
        $bolt = $this->printing('Lightning Bolt');
        $card = $this->deckCard($deck, $bolt, 1);
        $card->cardStacks()->attach($this->stack($user, $bolt, 1)->id);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$card->id}/assigned-stacks", ['card_stack_id' => null])
            ->assertNoContent();

        $this->assertFalse($card->cardStacks()->exists());
    }

    #[Test]
    public function a_stack_in_another_decks_deckbox_cannot_be_assigned(): void
    {
        $user = User::factory()->create();
        $deck = $this->deck($user, 'C');
        $box = $this->container($user, 'Theirs');
        $ownBox = $this->container($user, 'Mine');
        $this->deck($user, 'A', 'Elves')->update(['container_id' => $box->id]);
        $deck->update(['container_id' => $ownBox->id]);
        $bolt = $this->printing('Lightning Bolt');
        $card = $this->deckCard($deck, $bolt, 1);
        $held = $this->stack($user, $bolt, 1, $box);
        $mine = $this->stack($user, $bolt, 1, $ownBox);
        $url = "/api/decks/{$deck->id}/cards/{$card->id}/assigned-stacks";

        $this->actingAs($user)->patchJson($url, ['card_stack_id' => $held->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.card_stack_id.0', __('decks.assign_stack.errors.held_by_other_deck', ['deck' => 'Elves']));
        $this->assertFalse($card->cardStacks()->exists());

        $this->actingAs($user)->patchJson($url, ['card_stack_id' => $mine->id])->assertNoContent();
        $this->assertSame([$mine->id], $card->cardStacks()->pluck('card_stacks.id')->all());
    }

    private function deck(User $user, string $mode, string $name = 'Burn'): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => $name,
            'format' => CardFormat::Legacy->value,
            'state' => DeckState::Planned->value,
            'collection_mode' => $mode,
        ]);
    }

    private function container(User $user, string $name): Container
    {
        return Container::create(['user_id' => $user->id, 'name' => $name, 'type' => 'deckbox', 'sort_order' => 1]);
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
            'color_identity' => 'R',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Set '.Str::random(6),
            'code' => Str::lower(Str::random(3)),
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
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

    private function deckCard(Deck $deck, DefaultCard $printing, int $quantity): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => DeckZone::Main->value,
            'quantity' => $quantity,
        ]);
    }

    private function stack(User $user, DefaultCard $printing, int $amount, ?Container $container = null): CardStack
    {
        return CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'container_id' => $container?->id,
            'amount' => $amount,
            'finish' => 1,
            'language' => 'en',
        ]);
    }
}
