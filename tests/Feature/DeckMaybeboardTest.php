<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Enums\Scryfall\ScryfallRelatedComponent;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\DefaultCardRelation;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckCardWriter;
use App\Services\DeckValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The maybeboard (`zone = maybe`) is a scratch pile beside the deck, no part
 * of it: no copy limit, legality or colour rule judges it, no count, stat,
 * token or colour reads it, and it holds no claims — its cards carry the
 * collection's availability in every deck state instead.
 */
class DeckMaybeboardTest extends TestCase
{
    use RefreshDatabase;

    // ── copy limits ──────────────────────────────────────────────────────

    #[Test]
    public function adding_to_the_maybeboard_ignores_the_copy_limit(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Commander);
        $ring = $this->printing('Sol Ring');
        $this->row($deck, $ring, DeckZone::Main);

        $this->actingAs($user)
            ->postJson("/api/decks/{$deck->id}/cards", ['default_card_id' => $ring->id, 'zone' => DeckZone::Side->value])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'violates_singleton']);
        $this->actingAs($user)
            ->postJson("/api/decks/{$deck->id}/cards", ['default_card_id' => $ring->id, 'zone' => DeckZone::Maybe->value])
            ->assertCreated();
    }

    #[Test]
    public function maybeboard_copies_count_toward_no_limit_of_the_deck(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $bolt = $this->printing('Lightning Bolt');
        $main = $this->row($deck, $bolt, DeckZone::Main, 3);
        $maybe = $this->row($deck, $bolt, DeckZone::Maybe, 6);

        $this->actingAs($user)->patchJson($this->url($deck, $main, 'quantity'), ['delta' => 1])
            ->assertOk()->assertExactJson(['quantity' => 4]);
        $this->actingAs($user)->patchJson($this->url($deck, $maybe, 'quantity'), ['delta' => 3])
            ->assertOk()->assertExactJson(['quantity' => 9]);
        $this->actingAs($user)->patchJson($this->url($deck, $main, 'quantity'), ['delta' => 1])
            ->assertUnprocessable()->assertJson(['reason' => 'exceeds_max_copies']);
    }

    #[Test]
    public function a_copy_taken_out_of_the_maybeboard_joins_the_deck_under_its_limits(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Commander);
        $ring = $this->printing('Sol Ring');
        $maybe = $this->row($deck, $ring, DeckZone::Maybe, 2);

        $this->actingAs($user)->patchJson($this->url($deck, $maybe, 'move-zone'), ['zone' => DeckZone::Main->value])
            ->assertOk();
        $this->actingAs($user)->patchJson($this->url($deck, $maybe, 'move-zone'), ['zone' => DeckZone::Main->value])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'violates_singleton']);

        $this->assertSame(1, $maybe->fresh()->quantity);
        $this->assertSame(1, DeckCard::query()->where('deck_id', $deck->id)->where('zone', DeckZone::Main->value)->sole()->quantity);
    }

    #[Test]
    public function a_row_dragged_out_of_the_maybeboard_joins_the_deck_under_its_limits(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Commander);
        $ring = $this->printing('Sol Ring');
        $this->row($deck, $ring, DeckZone::Main);
        $maybe = $this->row($deck, $ring, DeckZone::Maybe);

        $this->actingAs($user)
            ->patchJson($this->url($deck, $maybe, 'category'), ['category_id' => null, 'zone' => DeckZone::Main->value])
            ->assertJsonValidationErrors(['zone' => __('decks.add_refused.violates_singleton')]);
        $this->actingAs($user)
            ->post("/decks/{$deck->id}/categories", ['group_name' => 'Ramp', 'card_id' => $maybe->id])
            ->assertSessionHasErrors(['card_id' => __('decks.add_refused.violates_singleton')]);

        $this->assertSame(DeckZone::Maybe, $maybe->fresh()->zone);
    }

    #[Test]
    public function a_maybeboard_card_joins_no_custom_group(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $card = $this->row($deck, $this->printing('Lightning Bolt'), DeckZone::Main);
        $group = $deck->categories()->create(['name' => 'Burn']);

        $this->actingAs($user)
            ->patchJson($this->url($deck, $card, 'category'), ['category_id' => $group->id, 'zone' => DeckZone::Maybe->value])
            ->assertJsonValidationErrors('category_id');
        $this->actingAs($user)
            ->patchJson($this->url($deck, $card, 'category'), ['category_id' => null, 'zone' => DeckZone::Maybe->value])
            ->assertRedirect();

        $this->assertSame(DeckZone::Maybe, $card->fresh()->zone);
    }

    #[Test]
    public function malformed_input_is_a_validation_error_not_a_crash(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $card = $this->row($deck, $this->printing('Lightning Bolt'), DeckZone::Maybe);

        $this->actingAs($user)
            ->patchJson($this->url($deck, $card, 'category'), ['category_id' => null, 'zone' => ['main']])
            ->assertJsonValidationErrors('zone');
        $this->actingAs($user)
            ->postJson("/decks/{$deck->id}/categories", ['group_name' => 'Ramp', 'card_id' => 'not-a-uuid'])
            ->assertJsonValidationErrors('card_id');
        $this->actingAs($user)
            ->postJson("/decks/{$deck->id}/categories", ['group_name' => 'Ramp', 'card_id' => [$card->id]])
            ->assertJsonValidationErrors('card_id');
    }

    // ── no rule judges the maybeboard ────────────────────────────────────

    #[Test]
    public function the_validator_flags_nothing_in_the_maybeboard(): void
    {
        [, $deck] = $this->deck(CardFormat::Commander);
        $commander = $this->printing('Krenko, Mob Boss', 'R', 'Legendary Creature — Goblin Warrior');
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $commander->oracle_id,
            'default_card_id' => $commander->id,
            'zone' => DeckZone::Command->value,
            'role' => 'commander',
        ]);
        $blue = $this->printing('Counterspell', 'U');
        $ring = $this->printing('Sol Ring');
        $mainRing = $this->row($deck, $ring, DeckZone::Main);
        $maybeBlue = $this->row($deck, $blue, DeckZone::Maybe);
        $maybeRing = $this->row($deck, $ring, DeckZone::Maybe, 3);

        $illegal = DeckValidator::illegalDeckCardIds(DeckValidator::validate($deck->fresh()));

        // The fixture has no legality data, so a card in the deck is flagged
        // as outside the format's pool; the same card considered is not.
        $this->assertArrayHasKey($mainRing->id, $illegal);
        $this->assertArrayNotHasKey($maybeBlue->id, $illegal);
        $this->assertArrayNotHasKey($maybeRing->id, $illegal);
    }

    #[Test]
    public function the_deck_colors_leave_the_maybeboard_out(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $this->actingAs($user)
            ->postJson("/api/decks/{$deck->id}/cards", ['default_card_id' => $this->printing('Shock', 'R', 'Instant', '{R}')->id, 'zone' => 'main'])
            ->assertCreated();
        $counterspell = $this->printing('Counterspell', 'U', 'Instant', '{U}{U}');
        $this->actingAs($user)
            ->postJson("/api/decks/{$deck->id}/cards", ['default_card_id' => $counterspell->id, 'zone' => 'maybe'])
            ->assertCreated();

        $this->assertSame('R', $deck->fresh()->colors);

        $maybe = DeckCard::query()->where('deck_id', $deck->id)->where('zone', 'maybe')->sole();
        $this->actingAs($user)->patchJson($this->url($deck, $maybe, 'move-zone'), ['zone' => 'main'])->assertOk();

        $this->assertSame('UR', $deck->fresh()->colors);
    }

    // ── the deck page ────────────────────────────────────────────────────

    #[Test]
    public function the_deck_page_counts_no_maybeboard_card_and_lists_no_token_of_one(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $this->row($deck, $this->printing('Lightning Bolt'), DeckZone::Main, 4);
        $tokenMaker = $this->printing('Raise the Alarm');
        $this->row($deck, $tokenMaker, DeckZone::Maybe, 3);
        DefaultCardRelation::insert([
            'source_default_card_id' => $tokenMaker->id,
            'related_default_card_id' => $this->printing('Soldier', 'W', 'Token Creature — Soldier')->id,
            'component' => ScryfallRelatedComponent::Token->value,
        ]);

        $this->actingAs($user)->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deck.card_count', ['main' => 4, 'companion' => 0, 'side' => 0])
                ->where('tokens', [])
                ->has('cards', 2)
            );
    }

    #[Test]
    public function a_built_deck_ships_availability_for_its_maybeboard_and_mode_badges_for_the_rest(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $bolt = $this->printing('Lightning Bolt');
        $shock = $this->printing('Shock');
        $this->stackOf($user, $shock, 1);
        $main = $this->row($deck, $bolt, DeckZone::Main);
        $maybe = $this->row($deck, $shock, DeckZone::Maybe, 2);

        $this->actingAs($user)->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cards', fn ($cards) => collect($cards)->keyBy('id')->pipe(fn ($rows) => $rows[$main->id]['collection_status']['state'] === 'not_owned'
                    && $rows[$main->id]['collection_availability'] === null
                    && $rows[$maybe->id]['collection_status'] === null
                    && $rows[$maybe->id]['collection_availability']['state'] === 'partial'
                    && $rows[$maybe->id]['collection_availability']['exact'] === 1))
            );
    }

    #[Test]
    public function a_maybeboard_card_finds_no_spare_copy_among_those_its_own_deck_uses(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $deckbox = $this->container($user, 'Deckbox');
        $deck->update(['container_id' => $deckbox->id]);
        $bolt = $this->printing('Lightning Bolt');
        $main = $this->row($deck, $bolt, DeckZone::Main, 3);
        $main->cardStacks()->attach($this->stackOf($user, $bolt, 3)->id);
        $this->stackOf($user, $bolt, 1, $deckbox);
        $this->row($deck, $bolt, DeckZone::Maybe);

        $this->actingAs($user)->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cards', fn ($cards) => collect($cards)->firstWhere('zone', 'maybe')['collection_availability'] === [
                    'state' => 'unavailable', 'needed' => 1, 'exact' => 0, 'other' => 0, 'blocked' => 4,
                ])
            );
    }

    #[Test]
    public function a_planned_deck_judges_its_own_cards_and_its_maybeboard_apart(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Planned, 'C');
        $bolt = $this->printing('Lightning Bolt');
        $main = $this->row($deck, $bolt, DeckZone::Main);
        $main->cardStacks()->attach($this->stackOf($user, $bolt, 1)->id);
        $maybe = $this->row($deck, $bolt, DeckZone::Maybe);

        $this->actingAs($user)->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cards', fn ($cards) => collect($cards)->keyBy('id')->pipe(fn ($rows) => $rows[$main->id]['collection_availability']['state'] === 'available'
                    && $rows[$maybe->id]['collection_availability']['state'] === 'unavailable'))
            );
    }

    #[Test]
    public function the_master_switch_silences_the_maybeboard_too(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $user->update(['collection_integration_enabled' => false]);
        $this->row($deck, $this->printing('Shock'), DeckZone::Maybe);

        $this->actingAs($user)->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('cards.0.collection_availability', null));
    }

    // ── claims ───────────────────────────────────────────────────────────

    #[Test]
    public function a_claimed_copy_put_into_the_maybeboard_asks_where_it_goes_and_leaves_its_claim(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $deckbox = $this->container($user, 'Deckbox');
        $binder = $this->container($user, 'Binder');
        $deck->update(['container_id' => $deckbox->id]);
        $bolt = $this->printing('Lightning Bolt');
        $card = $this->row($deck, $bolt, DeckZone::Main, 2);
        $stack = $this->stackOf($user, $bolt, 2, $deckbox);
        $card->cardStacks()->attach($stack->id);

        $this->actingAs($user)->patchJson($this->url($deck, $card, 'move-zone'), ['zone' => 'maybe'])
            ->assertStatus(409)
            ->assertJson(['reason' => 'freed_copies_need_a_place', 'count' => 1]);
        $this->assertSame(2, $card->fresh()->quantity);

        $this->actingAs($user)->patchJson($this->url($deck, $card, 'move-zone'), ['zone' => 'maybe', 'move_to' => $binder->id])
            ->assertOk()
            ->assertJson(['source_quantity' => 1, 'target_quantity' => 1, 'target_claimed_stacks' => []]);

        $maybe = DeckCard::query()->where('deck_id', $deck->id)->where('zone', 'maybe')->sole();
        $this->assertSame(0, $maybe->cardStacks()->count());
        $this->assertSame(1, $card->fresh()->cardStacks()->sum('amount'));
        $freed = CardStack::query()->where('id', '!=', $stack->id)->sole();
        $this->assertSame($binder->id, $freed->container_id);
        $this->assertFalse($freed->isClaimed());
    }

    #[Test]
    public function a_claimed_row_is_not_dragged_into_the_maybeboard(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $bolt = $this->printing('Lightning Bolt');
        $card = $this->row($deck, $bolt, DeckZone::Main);
        $card->cardStacks()->attach($this->stackOf($user, $bolt, 1)->id);

        $this->actingAs($user)
            ->patchJson($this->url($deck, $card, 'category'), ['category_id' => null, 'zone' => 'maybe'])
            ->assertJsonValidationErrors(['zone' => __('decks.maybeboard.claimed')]);

        $this->assertSame(DeckZone::Main, $card->fresh()->zone);
    }

    #[Test]
    public function with_the_master_switch_off_a_drag_into_the_maybeboard_frees_the_hidden_claims_in_place(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $binder = $this->container($user, 'Binder');
        $bolt = $this->printing('Lightning Bolt');
        $card = $this->row($deck, $bolt, DeckZone::Main, 2);
        $stack = $this->stackOf($user, $bolt, 2, $binder);
        $card->cardStacks()->attach($stack->id);
        $user->update(['collection_integration_enabled' => false]);

        $this->actingAs($user)
            ->patchJson($this->url($deck, $card, 'category'), ['category_id' => null, 'zone' => 'maybe'])
            ->assertRedirect();

        $this->assertSame(DeckZone::Maybe, $card->fresh()->zone);
        $this->assertSame(0, $card->cardStacks()->count());
        $this->assertSame($binder->id, $stack->fresh()->container_id);
        $this->assertSame(2, $stack->fresh()->amount);
    }

    #[Test]
    public function no_claim_reaches_a_maybeboard_card(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy, DeckState::Built, 'C');
        $container = $this->container($user, 'Binder');
        $bolt = $this->printing('Lightning Bolt');
        $maybe = $this->row($deck, $bolt, DeckZone::Maybe, 2);
        $main = $this->row($deck, $this->printing('Shock'), DeckZone::Main);
        $stack = $this->stackOf($user, $bolt, 2);

        $this->actingAs($user)
            ->patchJson($this->url($deck, $maybe, 'assigned-stacks'), ['card_stack_id' => $stack->id])
            ->assertForbidden();

        $this->actingAs($user)
            ->post("/decks/{$deck->id}/bulk-claim", ['assignments' => [$maybe->id => [$stack->id]], 'buy_new' => [$maybe->id => true]])
            ->assertRedirect();
        $this->assertSame(0, $maybe->cardStacks()->count());

        $this->actingAs($user)
            ->post("/decks/{$deck->id}/add-all-to-collection", ['container_id' => $container->id])
            ->assertRedirect();
        $this->assertSame(0, $maybe->cardStacks()->count());
        $this->assertSame(1, $main->cardStacks()->count());
        $this->assertSame(2, CardStack::query()->count());

        $this->actingAs($user)->get(route('decks.unclaimed', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', []));
    }

    // ── imports and exports ──────────────────────────────────────────────

    #[Test]
    public function the_csv_export_lists_the_maybeboard_after_the_sideboard(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $this->row($deck, $this->printing('Aether Vial'), DeckZone::Maybe);
        $this->row($deck, $this->printing('Bolt'), DeckZone::Side);
        $this->row($deck, $this->printing('Counterspell'), DeckZone::Main);

        $body = (string) preg_replace('/^\xEF\xBB\xBF/', '', $this->actingAs($user)->get("/decks/{$deck->id}/export")->assertOk()->streamedContent());
        $rows = array_map(str_getcsv(...), explode("\n", trim($body)));
        $zone = array_search('Zone', $rows[0], true);

        $this->assertSame(['main', 'side', 'maybe'], array_column(array_slice($rows, 1), $zone));
    }

    #[Test]
    public function a_maybeboard_row_imported_from_csv_claims_nothing_and_joins_no_group(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $bolt = $this->printing('Lightning Bolt');
        $stack = $this->stackOf($user, $bolt, 1);

        DeckCardWriter::write($deck, [[
            'oracle_card_id' => $bolt->oracle_id,
            'default_card_id' => $bolt->id,
            'role' => 'card',
            'is_partner' => false,
            'zone' => 'maybe',
            'quantity' => 1,
            'category' => 'Burn',
            'card_stack_ids' => [$stack->id],
        ]]);

        $maybe = DeckCard::query()->where('deck_id', $deck->id)->sole();
        $this->assertSame(DeckZone::Maybe, $maybe->zone);
        $this->assertNull($maybe->category_id);
        $this->assertSame(0, $maybe->cardStacks()->count());
        $this->assertSame(0, $deck->categories()->count());
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    /**
     * @return array{0: User, 1: Deck}
     */
    private function deck(CardFormat $format, DeckState $state = DeckState::Planned, string $mode = 'A'): array
    {
        $user = User::factory()->create(['collection_integration_enabled' => true]);

        return [$user, Deck::create([
            'user_id' => $user->id,
            'name' => 'Deck '.Str::random(4),
            'format' => $format->value,
            'state' => $state->value,
            'collection_mode' => $mode,
        ])];
    }

    private function row(Deck $deck, DefaultCard $printing, DeckZone $zone, int $quantity = 1): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'quantity' => $quantity,
        ]);
    }

    private function url(Deck $deck, DeckCard $card, string $action): string
    {
        return "/api/decks/{$deck->id}/cards/{$card->id}/{$action}";
    }

    private function printing(string $name, string $identity = '', string $typeLine = 'Artifact', ?string $manaCost = null): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => $identity,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'name' => $name,
            'type_line' => $typeLine,
            'mana_cost' => $manaCost,
            'face_index' => 0,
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

    private function stackOf(User $user, DefaultCard $printing, int $amount, ?Container $container = null): CardStack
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

    private function container(User $user, string $name): Container
    {
        return Container::create([
            'user_id' => $user->id,
            'name' => $name,
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
    }
}
