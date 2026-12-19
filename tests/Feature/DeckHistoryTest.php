<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\DeckCardRole;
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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The deck history (DeckHistoryService, RecordDeckHistory): every way a deck's cards change
 * leaves the entries it should, through the real endpoints, each request one batch.
 */
class DeckHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Deck $deck;

    private Container $binder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['collection_integration_enabled' => true]);
        $this->deck = $this->makeDeck($this->user, 'Goblins');
        $this->binder = Container::create(['user_id' => $this->user->id, 'name' => 'Binder', 'type' => 'binder', 'sort_order' => 1]);
    }

    /* ------------------------------------------------------------------ */
    /* Cards in and out */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function adding_a_card_is_one_entry(): void
    {
        [$printing] = $this->card('Goblin Guide');

        $this->actingAs($this->user)
            ->postJson("/api/decks/{$this->deck->id}/cards", ['default_card_id' => $printing->id, 'zone' => 'side'])
            ->assertSuccessful();

        $this->assertSame([['quantity', 'Goblin Guide', 1, ['zone' => 'side']]], $this->entries());
    }

    #[Test]
    public function a_burst_of_plus_and_minus_is_one_entry_and_one_that_nets_nothing_leaves_none(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 1);

        foreach ([1, 1, 1, -1] as $delta) {
            $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => $delta])->assertSuccessful();
        }
        $this->assertSame([['quantity', 'Goblin Guide', 2, ['zone' => 'main']]], $this->entries());

        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => -2])->assertSuccessful();
        $this->assertSame([], $this->entries());
    }

    #[Test]
    public function a_burst_ends_after_some_minutes_and_at_any_other_entry(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        [$goblin] = $this->card('Goblin Guide');
        [$bolt] = $this->card('Lightning Bolt');
        $goblinRow = $this->row($goblin, 1);
        $boltRow = $this->row($bolt, 1);
        $plus = fn (DeckCard $row) => $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => 1])->assertSuccessful();

        $plus($goblinRow);
        $this->travel(DeckHistoryService::BURST_MINUTES + 1)->minutes();
        $plus($goblinRow);
        $plus($boltRow);
        $plus($goblinRow);

        $this->assertSame([
            ['quantity', 'Goblin Guide', 1, ['zone' => 'main']],
            ['quantity', 'Goblin Guide', 1, ['zone' => 'main']],
            ['quantity', 'Lightning Bolt', 1, ['zone' => 'main']],
            ['quantity', 'Goblin Guide', 1, ['zone' => 'main']],
        ], $this->entries());
    }

    #[Test]
    public function a_lone_plus_does_not_join_an_entry_that_came_with_others(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        [$goblin] = $this->card('Goblin Guide');
        [$bolt] = $this->card('Lightning Bolt');
        $row = $this->row($goblin, 1);
        $batch = (string) Str::uuid();
        foreach ([[$bolt, 'Lightning Bolt'], [$goblin, 'Goblin Guide']] as [$printing, $name]) {
            DeckCardEvent::create([
                'deck_id' => $this->deck->id, 'batch_id' => $batch, 'kind' => 'quantity', 'oracle_card_id' => $printing->oracle_id,
                'card_name' => $name, 'quantity' => 1, 'details' => ['zone' => 'main'], 'created_at' => now(),
            ]);
        }

        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => 1])->assertSuccessful();

        $this->assertSame([1, 1, 1], array_column($this->entries(), 2));
    }

    #[Test]
    public function claims_count_no_more_copies_than_the_row_has(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 2);
        $before = DeckHistoryService::snapshot($this->deck->id);
        $row->cardStacks()->attach($this->stack($printing, 5)->id);

        DeckHistoryService::record($this->deck->id, $before, DeckHistoryService::snapshot($this->deck->id));

        $this->assertSame([['claims', 'Goblin Guide', 2, []]], $this->entries());
    }

    #[Test]
    public function only_the_owners_requests_and_the_routes_that_can_change_decks_read_them(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $this->row($printing, 1)->cardStacks()->attach($this->stack($printing, 1)->id);
        $this->deck->forceFill(['visibility' => ContainerVisibility::Public->value])->save();
        $snapshots = 0;
        DB::listen(function ($query) use (&$snapshots): void {
            $snapshots += str_contains($query->sql, '"category_id" from "deck_cards"') ? 1 : 0;
        });

        $this->actingAs(User::factory()->create())->patchJson("/decks/{$this->deck->id}/visibility", ['visibility' => 'private']);
        $this->actingAs($this->user)->post('/deck-view-default', ['deck_view_default' => 'text']);

        $this->assertSame(0, $snapshots);
    }

    #[Test]
    public function removing_a_card_is_one_entry(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 3);

        $this->actingAs($this->user)->deleteJson($this->cardUrl($row, ''))->assertSuccessful();

        $this->assertSame([['quantity', 'Goblin Guide', -3, ['zone' => 'main']]], $this->entries());
    }

    /* ------------------------------------------------------------------ */
    /* Cards that stay */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_move_that_merges_rows_is_one_move(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $main = $this->row($printing, 2);
        $this->row($printing, 1, DeckZone::Side);

        $this->actingAs($this->user)->patchJson($this->cardUrl($main, 'move-zone'), ['zone' => 'side'])->assertSuccessful();

        $this->assertSame([['zone', 'Goblin Guide', 1, ['from' => 'main', 'to' => 'side']]], $this->entries());
    }

    #[Test]
    public function splitting_a_row_by_printing_tells_only_the_printing_change(): void
    {
        [$old, $new] = $this->card('Goblin Guide', 2);
        $row = $this->row($old, 3);

        $this->actingAs($this->user)
            ->patchJson($this->cardUrl($row, 'split'), ['splits' => [
                ['default_card_id' => $old->id, 'quantity' => 1],
                ['default_card_id' => $new->id, 'quantity' => 2],
            ]])
            ->assertSuccessful();

        $this->assertSame([['printing', 'Goblin Guide', 2, ['from' => $this->label($old), 'to' => $this->label($new)]]], $this->entries());
    }

    #[Test]
    public function switching_the_printing_names_both_printings(): void
    {
        [$old, $new] = $this->card('Goblin Guide', 2);
        $row = $this->row($old, 2);

        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'printing'), ['default_card_id' => $new->id])->assertSuccessful();

        $this->assertSame([['printing', 'Goblin Guide', 2, ['from' => $this->label($old), 'to' => $this->label($new)]]], $this->entries());
    }

    #[Test]
    public function re_planning_copies_tells_the_old_and_the_new_plan(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 2);

        $this->actingAs($this->user)
            ->patchJson($this->cardUrl($row, 'copies'), ['count' => 1, 'finish' => 'foil', 'language' => 'fr', 'proxy' => false])
            ->assertSuccessful();

        $this->assertSame([['plan', 'Goblin Guide', 1, [
            'from' => ['finish' => 'nonfoil', 'language' => 'en', 'proxy' => false],
            'to' => ['finish' => 'foil', 'language' => 'fr', 'proxy' => false],
        ]]], $this->entries());
    }

    #[Test]
    public function moving_a_card_to_a_group_names_the_groups(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $ramp = DeckCategory::create(['deck_id' => $this->deck->id, 'name' => 'Ramp']);
        $row = $this->row($printing, 1, attributes: ['category_id' => $ramp->id]);
        $removal = DeckCategory::create(['deck_id' => $this->deck->id, 'name' => 'Removal']);

        $this->actingAs($this->user)
            ->patchJson($this->cardUrl($row, 'category'), ['category_id' => $removal->id, 'zone' => 'main'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame([['group', 'Goblin Guide', 1, ['zone' => 'main', 'from' => 'Ramp', 'to' => 'Removal']]], $this->entries());
    }

    #[Test]
    public function a_new_group_made_from_a_sideboard_card_moves_it_to_the_main_deck(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 1, DeckZone::Side);

        $this->actingAs($this->user)
            ->post("/decks/{$this->deck->id}/categories", ['group_name' => 'Aggro', 'card_id' => $row->id])
            ->assertRedirect();

        $this->assertSame([['zone', 'Goblin Guide', 1, ['from' => 'side', 'to' => 'main']]], $this->entries());
    }

    /* ------------------------------------------------------------------ */
    /* The command zone */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_new_commander_is_one_entry_naming_the_one_it_replaced(): void
    {
        [$krenko] = $this->card('Krenko, Mob Boss');
        [$purphoros] = $this->card('Purphoros, God of the Forge');
        $this->row($krenko, 1, DeckZone::Command, DeckCardRole::Commander);

        $this->actingAs($this->user)
            ->patchJson("/api/decks/{$this->deck->id}/commander", ['commander_id' => $purphoros->oracle_id])
            ->assertNoContent();

        $this->assertSame([['role', 'Purphoros, God of the Forge', null, ['role' => 'commander', 'from' => 'Krenko, Mob Boss']]], $this->entries());
    }

    #[Test]
    public function removing_the_companion_empties_its_slot(): void
    {
        [$lurrus] = $this->card('Lurrus of the Dream-Den');
        $this->row($lurrus, 1, DeckZone::Companion, DeckCardRole::Companion);

        $this->actingAs($this->user)->deleteJson("/api/decks/{$this->deck->id}/companion")->assertSuccessful();

        $this->assertSame([['role', null, null, ['role' => 'companion', 'from' => 'Lurrus of the Dream-Den']]], $this->entries());
    }

    /* ------------------------------------------------------------------ */
    /* Claims */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function assigning_a_copy_from_the_collection_is_a_claim(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 2);
        $stack = $this->stack($printing, 2);

        $this->actingAs($this->user)
            ->patchJson($this->cardUrl($row, 'assigned-stacks'), ['card_stack_id' => $stack->id])
            ->assertSuccessful();

        $this->assertSame([['claims', 'Goblin Guide', 2, []]], $this->entries());
    }

    #[Test]
    public function freeing_a_claim_on_the_collection_side_is_written_to_the_deck(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 2);
        $stack = $this->stack($printing, 1);
        $row->cardStacks()->attach($stack->id);

        $this->actingAs($this->user)->delete("/collection/cardstack/{$stack->id}/claims")->assertRedirect();

        $this->assertSame([['claims', 'Goblin Guide', -1, []]], $this->entries());
    }

    #[Test]
    public function freeing_a_claim_on_the_collection_side_reads_only_the_decks_claiming_that_stack(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $stack = $this->stack($printing, 1);
        $this->row($printing, 1)->cardStacks()->attach($stack->id);
        $other = $this->makeDeck($this->user, 'Elves');
        DeckCard::create(['deck_id' => $other->id, 'oracle_card_id' => $printing->oracle_id, 'default_card_id' => $printing->id, 'zone' => 'main', 'quantity' => 1])
            ->cardStacks()->attach($this->stack($printing, 1)->id);
        $snapshots = 0;
        DB::listen(function ($query) use (&$snapshots): void {
            $snapshots += str_contains($query->sql, '"category_id" from "deck_cards"') ? 1 : 0;
        });

        $this->actingAs($this->user)->delete("/collection/cardstack/{$stack->id}/claims")->assertRedirect();

        $this->assertSame(2, $snapshots, 'before and after, for the one deck claiming the stack');
    }

    #[Test]
    public function deleting_a_container_or_the_stacks_picked_frees_their_claims_in_the_decks(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 3);
        $picked = $this->stack($printing, 1);
        $row->cardStacks()->attach($picked->id);
        $box = Container::create(['user_id' => $this->user->id, 'name' => 'Box', 'type' => 'box', 'sort_order' => 2]);
        $boxed = $this->stack($printing, 2);
        $boxed->update(['container_id' => $box->id]);
        $row->cardStacks()->attach($boxed->id);

        $this->actingAs($this->user)->deleteJson('/collection/cardstack/delete-selected', ['card_stack_ids' => [$picked->id]]);
        $this->actingAs($this->user)->delete("/containers/{$box->id}")->assertRedirect();

        $this->assertSame([['claims', 'Goblin Guide', -1, []], ['claims', 'Goblin Guide', -2, []]], $this->entries());
    }

    #[Test]
    public function leaving_explicit_tracking_frees_every_claim_in_one_batch(): void
    {
        [$bolt] = $this->card('Lightning Bolt');
        [$guide] = $this->card('Goblin Guide');
        $this->row($bolt, 1)->cardStacks()->attach($this->stack($bolt, 1)->id);
        $this->row($guide, 2)->cardStacks()->attach($this->stack($guide, 2)->id);

        $this->actingAs($this->user)
            ->patchJson("/decks/{$this->deck->id}/collection-mode", ['mode' => 'B'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame([['claims', 'Lightning Bolt', -1, []], ['claims', 'Goblin Guide', -2, []]], $this->entries());
        $this->assertSame(1, DeckCardEvent::query()->distinct()->count('batch_id'));
    }

    #[Test]
    public function editing_a_claimed_copy_in_the_collection_tells_its_new_values(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 2);
        $stack = $this->stack($printing, 2);
        $row->cardStacks()->attach($stack->id);

        $this->actingAs($this->user)
            ->patchJson($this->cardUrl($row, 'copies'), ['stack_id' => $stack->id, 'count' => 2, 'finish' => 'foil', 'language' => 'de', 'proxy' => false])
            ->assertSuccessful();

        $this->assertSame([['plan', 'Goblin Guide', 2, [
            'from' => ['finish' => 'nonfoil', 'language' => 'en', 'proxy' => false],
            'to' => ['finish' => 'foil', 'language' => 'de', 'proxy' => false],
        ]]], $this->entries());
    }

    #[Test]
    public function with_the_master_switch_off_a_claimed_copy_is_neither_claimed_nor_freed_and_keeps_its_plan(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        $this->user->update(['collection_integration_enabled' => false]);
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 2);
        $stack = $this->stack($printing, 2);
        $stack->update(['finish' => Finish::Foil->value]);
        $row->cardStacks()->attach($stack->id);

        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => -1])->assertOk();

        $this->assertSame(1, $row->cardStacks()->sum('amount'), 'the claim was freed, as "−" frees one');
        $this->assertSame([['quantity', 'Goblin Guide', -1, ['zone' => 'main']]], $this->entries());
    }

    /* ------------------------------------------------------------------ */
    /* Requests that change nothing, at once, or fail to be written */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_precognitive_request_reads_no_deck(): void
    {
        $snapshots = 0;
        DB::listen(function ($query) use (&$snapshots): void {
            $snapshots += str_contains($query->sql, '"category_id" from "deck_cards"') ? 1 : 0;
        });

        $this->actingAs($this->user)
            ->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => 'name'])
            ->patchJson("/decks/{$this->deck->id}", ['name' => 'Goblins']);

        $this->assertSame(0, $snapshots);
    }

    #[Test]
    public function the_deck_is_locked_while_a_request_changes_it(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 1);
        $lockedDuringTheWrite = null;
        DB::listen(function ($query) use (&$lockedDuringTheWrite): void {
            if ($lockedDuringTheWrite === null && str_starts_with($query->sql, 'update "deck_cards"')) {
                $probe = Cache::lock("deck-history:{$this->deck->id}", 1);
                $lockedDuringTheWrite = ! $probe->get();
                if (! $lockedDuringTheWrite) {
                    $probe->release();
                }
            }
        });

        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => 1])->assertOk();

        $this->assertTrue($lockedDuringTheWrite);
        $this->assertTrue(Cache::lock("deck-history:{$this->deck->id}", 1)->get(), 'and free again after it');
    }

    #[Test]
    public function a_history_that_cannot_be_written_fails_no_request(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        Exceptions::fake();
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 1);
        Schema::drop('deck_card_events');

        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => 1])->assertOk();

        $this->assertSame(2, $row->fresh()->quantity);
        Exceptions::assertReported(QueryException::class);
    }

    /* ------------------------------------------------------------------ */
    /* New decks */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_deck_made_elsewhere_meanwhile_is_no_deck_of_this_request(): void
    {
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into "decks"') && ! DB::table('decks')->where('name', 'Elsewhere')->exists()) {
                DB::table('decks')->insert([
                    'id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'name' => 'Elsewhere',
                    'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value,
                ]);
            }
        });

        $this->actingAs($this->user)
            ->post('/decks/add', ['format' => CardFormat::Legacy->value, 'deck_name' => 'Burn'])
            ->assertRedirect();

        $elsewhere = Deck::query()->where('name', 'Elsewhere')->sole();
        $this->assertSame([], $this->entries($elsewhere));
        $this->assertCount(1, $this->entries(Deck::query()->where('name', 'Burn')->sole()));
    }

    #[Test]
    public function a_deck_made_with_the_form_starts_with_one_entry(): void
    {
        $this->actingAs($this->user)
            ->post('/decks/add', ['format' => CardFormat::Legacy->value, 'deck_name' => 'Burn'])
            ->assertRedirect();

        $this->assertSame([['created', null, 0, ['source' => 'form', 'from' => null]]], $this->entries($this->newest()));
        $this->assertSame([], $this->entries(), 'a deck that was there before is no new deck');
    }

    #[Test]
    public function an_imported_list_starts_with_one_entry_counting_its_cards_without_the_maybeboard(): void
    {
        [$bolt] = $this->card('Lightning Bolt');
        [$guide] = $this->card('Goblin Guide');

        $this->actingAs($this->user)->postJson('/decks/import-list', [
            'format' => CardFormat::Legacy->value,
            'deck_name' => 'Burn',
            'rows' => [
                ['oracle_card_id' => $bolt->oracle_id, 'default_card_id' => $bolt->id, 'quantity' => 4, 'zone' => 'main', 'category' => null],
                ['oracle_card_id' => $guide->oracle_id, 'default_card_id' => $guide->id, 'quantity' => 2, 'zone' => 'side', 'category' => null],
                ['oracle_card_id' => $guide->oracle_id, 'default_card_id' => $guide->id, 'quantity' => 1, 'zone' => 'maybe', 'category' => null],
            ],
        ])->assertOk();

        $this->assertSame([['created', null, 6, ['source' => 'list', 'from' => null]]], $this->entries($this->newest()));
    }

    #[Test]
    public function an_imported_file_starts_with_one_entry(): void
    {
        [$bolt] = $this->card('Lightning Bolt');
        $filename = (string) Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n4,Lightning Bolt,x,1,Instant,{$bolt->id}\n");

        $this->actingAs($this->user)
            ->withSession(['csv_uploads' => [$filename]])
            ->postJson('/decks/import', ['source' => 'archidekt', 'format' => CardFormat::Legacy->value, 'deck_name' => 'Burn', 'filename' => $filename])
            ->assertOk();

        $this->assertSame([['created', null, 4, ['source' => 'csv', 'from' => null]]], $this->entries($this->newest()));
    }

    #[Test]
    public function a_copy_of_someone_elses_public_deck_names_it_and_leaves_it_untouched(): void
    {
        [$printing] = $this->card('Goblin Guide');
        $this->row($printing, 3);
        $this->deck->forceFill(['visibility' => ContainerVisibility::Public->value])->save();
        $visitor = User::factory()->create();

        $this->actingAs($visitor)->post("/decks/{$this->deck->id}/duplicate")->assertRedirect();

        $copy = Deck::query()->where('user_id', $visitor->id)->sole();
        $this->assertSame([['created', null, 3, ['source' => 'duplicate', 'from' => 'Goblins']]], $this->entries($copy));
        $this->assertSame([], $this->entries());
    }

    /* ------------------------------------------------------------------ */
    /* Writing nothing, reading */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_change_to_anything_but_the_cards_writes_nothing(): void
    {
        $this->actingAs($this->user)
            ->patchJson("/decks/{$this->deck->id}/visibility", ['visibility' => 'public'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(ContainerVisibility::Public, $this->deck->fresh()->visibility);

        $this->assertSame(0, DeckCardEvent::count());
    }

    #[Test]
    public function deleting_the_deck_takes_its_history_along(): void
    {
        $this->deck->update(['format' => CardFormat::Legacy->value]);
        [$printing] = $this->card('Goblin Guide');
        $row = $this->row($printing, 1);
        $this->actingAs($this->user)->patchJson($this->cardUrl($row, 'quantity'), ['delta' => 1])->assertSuccessful();

        $this->actingAs($this->user)->delete("/decks/{$this->deck->id}")->assertRedirect();

        $this->assertSame(0, DeckCardEvent::count());
    }

    #[Test]
    public function the_owner_reads_the_history_newest_first_in_pages(): void
    {
        [$printing] = $this->card('Goblin Guide');
        foreach (range(1, DeckHistoryService::PER_PAGE + 1) as $n) {
            DeckCardEvent::create([
                'deck_id' => $this->deck->id, 'batch_id' => (string) Str::uuid(), 'kind' => 'quantity',
                'oracle_card_id' => $printing->oracle_id, 'card_name' => "Card {$n}", 'quantity' => 1, 'details' => ['zone' => 'main'], 'created_at' => now(),
            ]);
        }

        $first = $this->actingAs($this->user)->getJson("/api/decks/{$this->deck->id}/history")->assertOk();
        $first->assertJsonCount(DeckHistoryService::PER_PAGE, 'events')
            ->assertJsonPath('events.0.card.name', 'Card '.(DeckHistoryService::PER_PAGE + 1))
            ->assertJsonPath('events.0.kind', 'quantity')
            ->assertJsonPath('events.0.details.zone', 'main')
            ->assertJsonPath('next_before', $first->json('events.49.id'));

        $this->actingAs($this->user)->getJson("/api/decks/{$this->deck->id}/history?before=".$first->json('next_before'))
            ->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.card.name', 'Card 1')
            ->assertJsonPath('next_before', null);
    }

    #[Test]
    public function claims_entries_show_only_while_the_collection_integration_is_on(): void
    {
        [$printing] = $this->card('Goblin Guide');
        foreach (['quantity', 'claims'] as $kind) {
            DeckCardEvent::create([
                'deck_id' => $this->deck->id, 'batch_id' => (string) Str::uuid(), 'kind' => $kind,
                'oracle_card_id' => $printing->oracle_id, 'card_name' => 'Goblin Guide', 'quantity' => 1, 'details' => [], 'created_at' => now(),
            ]);
        }
        $kinds = fn () => array_column($this->actingAs($this->user)->getJson("/api/decks/{$this->deck->id}/history")->json('events'), 'kind');
        $this->assertSame(['claims', 'quantity'], $kinds());

        $this->user->update(['collection_integration_enabled' => false]);

        $this->assertSame(['quantity'], $kinds());
    }

    #[Test]
    public function nobody_but_the_owner_reads_the_history_even_of_a_public_deck(): void
    {
        $this->deck->forceFill(['visibility' => ContainerVisibility::Public->value])->save();

        $this->actingAs(User::factory()->create())->getJson("/api/decks/{$this->deck->id}/history")->assertNotFound();
    }

    #[Test]
    public function a_guest_reads_no_history(): void
    {
        $this->deck->forceFill(['visibility' => ContainerVisibility::Public->value])->save();

        $this->getJson("/api/decks/{$this->deck->id}/history")->assertUnauthorized();
    }

    /* ------------------------------------------------------------------ */
    /* Fixtures */
    /* ------------------------------------------------------------------ */

    /**
     * The deck's entries, oldest first, as [kind, card name, quantity, details].
     *
     * @return list<array{0: string, 1: ?string, 2: ?int, 3: array<string, mixed>}>
     */
    private function entries(?Deck $deck = null): array
    {
        return DeckCardEvent::query()
            ->where('deck_id', ($deck ?? $this->deck)->id)
            ->orderBy('id')
            ->get()
            ->map(fn (DeckCardEvent $event) => [$event->kind->value, $event->card_name, $event->quantity, $event->details ?? []])
            ->all();
    }

    private function newest(): Deck
    {
        return Deck::query()->where('user_id', $this->user->id)->whereKeyNot($this->deck->id)->sole();
    }

    private function makeDeck(User $user, string $name): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => $name,
            'format' => CardFormat::Commander->value,
            'state' => DeckState::Built->value,
            'collection_mode' => 'C',
        ]);
    }

    private function cardUrl(DeckCard $row, string $action): string
    {
        return rtrim("/api/decks/{$this->deck->id}/cards/{$row->id}/{$action}", '/');
    }

    /** @return array{set: string, number: string} */
    private function label(DefaultCard $printing): array
    {
        return ['set' => strtoupper((string) $printing->set->code), 'number' => (string) $printing->collector_number];
    }

    /**
     * An oracle card with `$printings` printings, oldest first.
     *
     * @return list<DefaultCard>
     */
    private function card(string $name, int $printings = 1): array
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
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);

        $result = [];
        for ($i = 0; $i < $printings; $i++) {
            $code = Str::lower(Str::random(4));
            $set = Set::create([
                'id' => (string) Str::uuid(),
                'name' => "Set {$code}",
                'code' => $code,
                'released_at' => (2000 + $i).'-01-01',
                'card_count' => 1,
                'set_type' => 'core',
                'scryfall_uri' => 'https://example.com/set',
                'path' => 'tst',
            ]);
            $result[] = DefaultCard::create([
                'id' => (string) Str::uuid(),
                'name' => $oracle->name,
                'searchable_name' => $oracle->searchable_name,
                'collector_number' => (string) (10 + $i),
                'layout' => 'normal',
                'lang' => 'en',
                'finishes' => 3,
                'games' => 1,
                'rarity' => 'rare',
                'released_at' => (2000 + $i).'-01-01',
                'set_id' => $set->id,
                'oracle_id' => $oracle->id,
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(DefaultCard $printing, int $quantity, DeckZone $zone = DeckZone::Main, ?DeckCardRole $role = null, array $attributes = []): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $this->deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'role' => $role?->value,
            'quantity' => $quantity,
            ...$attributes,
        ]);
    }

    private function stack(DefaultCard $printing, int $amount): CardStack
    {
        return CardStack::create([
            'user_id' => $this->user->id,
            'default_card_id' => $printing->id,
            'container_id' => $this->binder->id,
            'amount' => $amount,
            'finish' => Finish::Nonfoil->value,
            'language' => 'en',
        ]);
    }
}
