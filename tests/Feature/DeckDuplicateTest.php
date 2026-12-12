<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\CardLanguage;
use App\Enums\ContainerVisibility;
use App\Enums\DeckCardRole;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckDuplicateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Copying a deck (`POST /decks/{deck}/duplicate`): who may, what the copy
 * takes along — settings, groups, every row with its role, zone, group,
 * printing and plan — and what it leaves behind: claims, the deckbox, the
 * state and the visibility.
 */
class DeckDuplicateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_owner_gets_a_planned_private_copy_with_every_card_and_its_plan(): void
    {
        $owner = User::factory()->create(['locale' => 'en']);
        $deckbox = Container::create(['user_id' => $owner->id, 'name' => 'Deckbox', 'type' => 'deckbox', 'sort_order' => 1]);
        $source = $this->makeDeck($owner, ContainerVisibility::Public, [
            'description' => 'Go wide.',
            'state' => DeckState::Built,
            'bracket' => 3,
            'colors' => 'WU',
            'rulebreaker_color' => 'B',
            'container_id' => $deckbox->id,
            'collection_mode' => 'C',
        ]);
        $ramp = DeckCategory::create(['deck_id' => $source->id, 'name' => 'Ramp']);
        DeckCategory::create(['deck_id' => $source->id, 'name' => 'Unused']);

        $commander = $this->makePrinting('Grand Arbiter Augustin IV', 'dis', '1');
        $this->addRow($source, $commander, DeckZone::Command, DeckCardRole::Commander);
        $sol = $this->makePrinting('Sol Ring', 'cmd', '263', finishes: 3);
        $solRow = $this->addRow($source, $sol, DeckZone::Main, quantity: 1, category: $ramp, plan: [
            'finish' => Finish::Foil, 'language' => CardLanguage::De, 'proxy' => true,
        ]);
        $this->addRow($source, $this->makePrinting('Swords to Plowshares', 'ice', '54'), DeckZone::Side, quantity: 2);
        $source->update(['default_card_id' => $sol->id]);

        $stack = $this->makeStack($owner, $sol, $deckbox);
        $solRow->cardStacks()->attach($stack->id);

        $response = $this->actingAs($owner)->post("/decks/{$source->id}/duplicate");

        $copy = Deck::query()->whereKeyNot($source->id)->sole();
        $response->assertRedirect(route('decks.show', $copy))
            ->assertSessionHas('message', __('decks.deck_duplicated', ['name' => $copy->name]));

        $this->assertSame($owner->id, $copy->user_id);
        $this->assertSame('Test Deck (copy)', $copy->name);
        $this->assertSame('Go wide.', $copy->description);
        $this->assertSame(CardFormat::Commander, $copy->format);
        $this->assertSame(3, $copy->bracket);
        $this->assertSame('WU', $copy->colors);
        $this->assertSame('B', $copy->rulebreaker_color);
        $this->assertSame($sol->id, $copy->default_card_id);
        $this->assertSame(ContainerVisibility::Private, $copy->visibility);
        $this->assertSame(DeckState::Planned, $copy->state);
        $this->assertNull($copy->container_id);
        $this->assertSame('C', $copy->collection_mode);

        $this->assertSame(['Ramp', 'Unused'], $copy->categories()->orderBy('name')->pluck('name')->all());
        $copyRamp = $copy->categories()->where('name', 'Ramp')->sole();

        $rows = $copy->deckCards()->get()->keyBy('default_card_id');
        $this->assertCount(3, $rows);
        $this->assertSame(DeckCardRole::Commander, $rows[$commander->id]->role);
        $this->assertSame(DeckZone::Command, $rows[$commander->id]->zone);
        $this->assertSame(DeckZone::Side, $rows->firstWhere('zone', DeckZone::Side)->zone);
        $this->assertSame(2, $rows->firstWhere('zone', DeckZone::Side)->quantity);

        $copiedSol = $rows[$sol->id];
        $this->assertSame($copyRamp->id, $copiedSol->category_id);
        $this->assertSame(
            ['finish' => Finish::Foil, 'language' => CardLanguage::De, 'proxy' => true],
            $copiedSol->planAttributes(),
        );
        $this->assertSame(0, $copiedSol->cardStacks()->count(), 'claims stay with the original');

        $this->assertSame(1, $solRow->cardStacks()->count(), 'the original keeps its claims');
        $this->assertSame(3, $source->deckCards()->count());
    }

    #[Test]
    public function anyone_signed_in_may_copy_a_public_deck_into_a_deck_of_their_own(): void
    {
        $owner = User::factory()->create();
        $visitor = User::factory()->create();
        $source = $this->makeDeck($owner, ContainerVisibility::Public, ['collection_mode' => 'C']);
        $sol = $this->makePrinting('Sol Ring', 'cmd', '263');
        $row = $this->addRow($source, $sol, DeckZone::Main);
        $row->cardStacks()->attach($this->makeStack($owner, $sol)->id);

        $this->actingAs($visitor)->post("/decks/{$source->id}/duplicate")->assertRedirect();

        $copy = Deck::query()->where('user_id', $visitor->id)->sole();
        $this->assertSame('A', $copy->collection_mode, "a copy of someone else's deck gets the default mode");
        $this->assertSame(1, $copy->deckCards()->count());
        $this->assertSame(0, $copy->deckCards()->sole()->cardStacks()->count());
    }

    #[Test]
    public function a_private_deck_of_someone_else_answers_404_and_copies_nothing(): void
    {
        $owner = User::factory()->create();
        $source = $this->makeDeck($owner, ContainerVisibility::Private);

        $this->actingAs(User::factory()->create())
            ->post("/decks/{$source->id}/duplicate")
            ->assertNotFound();

        $this->assertSame(1, Deck::query()->count());
    }

    #[Test]
    public function a_guest_is_sent_to_the_login(): void
    {
        $source = $this->makeDeck(User::factory()->create(), ContainerVisibility::Public);

        $this->post("/decks/{$source->id}/duplicate")->assertRedirect(route('login'));

        $this->assertSame(1, Deck::query()->count());
    }

    #[Test]
    public function the_name_is_shortened_so_the_suffix_fits(): void
    {
        app()->setLocale('en');

        $name = DeckDuplicateService::copyName(str_repeat('a', Deck::NAME_MAX - 3).' end');

        $this->assertSame(Deck::NAME_MAX, mb_strlen($name));
        $this->assertStringEndsWith('a (copy)', $name);
    }

    #[Test]
    public function the_suffix_is_in_the_users_language(): void
    {
        app()->setLocale('de');

        $this->assertSame('Bant (Kopie)', DeckDuplicateService::copyName('Bant'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeDeck(User $user, ContainerVisibility $visibility, array $attributes = []): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => 'Test Deck',
            'format' => CardFormat::Commander->value,
            'visibility' => $visibility->value,
            ...$attributes,
        ]);
    }

    private function makePrinting(string $name, string $setCode, string $collectorNumber, int $finishes = 1): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => $collectorNumber,
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => 'C',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        $set = Set::firstOrCreate(['code' => $setCode], [
            'id' => (string) Str::uuid(),
            'name' => 'Test Set '.strtoupper($setCode),
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set/'.$setCode,
            'path' => $setCode,
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => $collectorNumber,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => $finishes,
            'games' => 1,
            'rarity' => 'common',
            'oracle_id' => $oracle->id,
            'set_id' => $set->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function addRow(Deck $deck, DefaultCard $printing, DeckZone $zone, ?DeckCardRole $role = null, int $quantity = 1, ?DeckCategory $category = null, array $plan = []): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'role' => $role?->value,
            'quantity' => $quantity,
            'category_id' => $category?->id,
            ...$plan,
        ]);
    }

    private function makeStack(User $user, DefaultCard $printing, ?Container $container = null): CardStack
    {
        $stack = new CardStack;
        $stack->id = (string) Str::uuid();
        $stack->user_id = $user->id;
        $stack->default_card_id = $printing->id;
        $stack->container_id = $container?->id;
        $stack->amount = 1;
        $stack->finish = 1;
        $stack->language = 'en';
        $stack->save();

        return $stack;
    }
}
