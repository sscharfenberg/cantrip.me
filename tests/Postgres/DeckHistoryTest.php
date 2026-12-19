<?php

namespace Tests\Postgres;

use App\Enums\CardFormat;
use App\Enums\DeckCardEventKind;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCardEvent;
use App\Models\DeckCategory;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckHistory\DeckHistoryService;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

/**
 * The deck history's SQL on Postgres: the snapshot's claimed-copies subquery, the printing and
 * group names, the burst that folds a +/− into the entry before it, and the paged read. The
 * middleware reports a failure instead of failing the request, so these assert that nothing was
 * reported as well as what was written.
 */
class DeckHistoryTest extends PostgresTestCase
{
    private User $user;

    private Deck $deck;

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
        $this->user = User::factory()->create(['collection_integration_enabled' => true]);
        $this->deck = Deck::create([
            'user_id' => $this->user->id,
            'name' => 'Goblins',
            'format' => CardFormat::Legacy->value,
            'state' => DeckState::Built->value,
            'collection_mode' => 'C',
        ]);
    }

    #[Test]
    public function a_burst_of_plus_and_minus_on_a_claimed_card_is_one_entry_and_the_claims_are_read(): void
    {
        [$printing] = $this->printings('Goblin Guide', 1);
        $row = $this->row($printing, 2);
        $container = Container::create(['user_id' => $this->user->id, 'name' => 'Binder', 'type' => 'binder', 'sort_order' => 1]);
        $row->cardStacks()->attach(CardStack::create([
            'user_id' => $this->user->id,
            'default_card_id' => $printing->id,
            'container_id' => $container->id,
            'amount' => 2,
            'finish' => Finish::Nonfoil->value,
            'language' => 'en',
        ])->id);

        foreach ([1, 1, -1] as $delta) {
            $this->actingAs($this->user)
                ->patchJson("/api/decks/{$this->deck->id}/cards/{$row->id}/quantity", ['delta' => $delta])
                ->assertOk();
        }

        $this->assertNothingReported();
        $events = DeckCardEvent::query()->where('deck_id', $this->deck->id)->get();
        $this->assertCount(1, $events);
        $this->assertSame([DeckCardEventKind::Quantity, 1, 'Goblin Guide'], [$events[0]->kind, $events[0]->quantity, $events[0]->card_name]);
        $this->assertSame([[3, 2]], array_map(
            fn (array $row) => [$row['quantity'], $row['claimed']],
            DeckHistoryService::snapshot($this->deck->id)['rows'],
        ), 'the snapshot reads the copies of the stacks claimed for the row');
    }

    #[Test]
    public function a_printing_switch_and_a_group_move_are_named_and_paged_newest_first(): void
    {
        [$old, $new] = $this->printings('Lightning Bolt', 2);
        $row = $this->row($old, 1);

        $this->actingAs($this->user)
            ->patchJson("/api/decks/{$this->deck->id}/cards/{$row->id}/printing", ['default_card_id' => $new->id])
            ->assertSuccessful();
        $burn = DeckCategory::create(['deck_id' => $this->deck->id, 'name' => 'Burn']);
        $this->actingAs($this->user)
            ->patchJson("/api/decks/{$this->deck->id}/cards/{$row->id}/category", ['category_id' => $burn->id, 'zone' => 'main'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertNothingReported();
        $page = $this->actingAs($this->user)->getJson("/api/decks/{$this->deck->id}/history")->assertOk()->json();
        $this->assertSame(['group', 'printing'], array_column($page['events'], 'kind'));
        $this->assertSame(['zone' => 'main', 'from' => null, 'to' => 'Burn'], $page['events'][0]['details']);
        $this->assertSame(
            ['from' => ['set' => strtoupper($old->set->code), 'number' => '10'], 'to' => ['set' => strtoupper($new->set->code), 'number' => '11']],
            $page['events'][1]['details'],
        );
        $this->assertNull($page['next_before']);
    }

    /** Nothing reported, naming whatever was — the middleware swallows a failure. */
    private function assertNothingReported(): void
    {
        $this->assertSame([], array_map(fn (Throwable $e) => $e::class.': '.$e->getMessage(), Exceptions::reported()));
    }

    /**
     * An oracle card with `$count` printings, oldest first.
     *
     * @return list<DefaultCard>
     */
    private function printings(string $name, int $count): array
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => Str::lower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => 'R',
            'type_line' => 'Instant',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);

        $printings = [];
        for ($i = 0; $i < $count; $i++) {
            $code = Str::lower(Str::random(4));
            $set = Set::create([
                'id' => (string) Str::uuid(),
                'name' => "Set {$code}",
                'code' => $code,
                'released_at' => (2000 + $i).'-01-01',
                'card_count' => 1,
                'set_type' => 'core',
                'scryfall_uri' => 'https://example.com/set',
                'path' => $code,
            ]);
            $printings[] = DefaultCard::create([
                'id' => (string) Str::uuid(),
                'name' => $name,
                'searchable_name' => Str::lower($name),
                'collector_number' => (string) (10 + $i),
                'layout' => 'normal',
                'lang' => 'en',
                'finishes' => 3,
                'games' => 1,
                'rarity' => 'common',
                'released_at' => (2000 + $i).'-01-01',
                'set_id' => $set->id,
                'oracle_id' => $oracle->id,
            ]);
        }

        return $printings;
    }

    private function row(DefaultCard $printing, int $quantity): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $this->deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => DeckZone::Main->value,
            'quantity' => $quantity,
        ]);
    }
}
