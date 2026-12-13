<?php

namespace Tests\Feature;

use App\Enums\Finish;
use App\Enums\ImportSource;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\CsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The collection CSV carries what a stack is — proxies included — out and
 * back in, and an import only ever creates stacks that can exist: a finish
 * the printing has, a printing found by set and collector number when its
 * id is unknown, an amount a stack can hold. An upload the import refuses
 * stays available for another try.
 */
class CollectionCsvRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private const CANTRIP_HEADER = 'Scryfall ID,Count,Name,Edition,Condition,Language,Foil,Collector Number,Container ID,Proxy';

    #[Test]
    public function the_export_says_which_stacks_are_proxies(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing();
        $this->stack($user, $printing, proxy: true);

        $csv = $this->actingAs($user)->get('/collection/export')->streamedContent();

        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertStringEndsWith(',Proxy', trim($lines[0]));
        $this->assertStringEndsWith(',true', trim($lines[1]));
    }

    #[Test]
    public function imported_proxies_stay_proxies_and_join_only_a_proxy_twin(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing();
        $real = $this->stack($user, $printing, amount: 3);
        $proxies = $this->stack($user, $printing, amount: 1, proxy: true);

        $result = $this->import($user, ImportSource::Cantrip, [
            self::CANTRIP_HEADER,
            "{$printing->id},2,Forest,tst,,en,nonfoil,1,,true",
        ]);

        $this->assertSame(1, $result['merged']);
        $this->assertSame(3, $real->fresh()->amount);
        $this->assertSame(3, $proxies->fresh()->amount);
    }

    #[Test]
    public function a_moxfield_proxy_column_marks_the_stack_as_proxies(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing();

        $this->import($user, ImportSource::Moxfield, [
            'Count,Name,Edition,Condition,Language,Foil,Collector Number,Proxy',
            '1,Forest,tst,Near Mint,English,,1,True',
        ]);

        $this->assertTrue(CardStack::query()->where('default_card_id', $printing->id)->sole()->proxy);
    }

    #[Test]
    public function a_finish_the_printing_lacks_is_fitted_to_one_it_has(): void
    {
        $user = User::factory()->create();
        $foilOnly = $this->printing(Finish::Foil->value);

        $this->import($user, ImportSource::Cantrip, [
            self::CANTRIP_HEADER,
            "{$foilOnly->id},1,Forest,tst,,en,nonfoil,1,,false",
        ]);

        $this->assertSame(Finish::Foil, CardStack::query()->sole()->finish);
    }

    #[Test]
    public function an_unknown_or_malformed_id_falls_back_to_set_and_collector_number(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing();
        $unknown = (string) Str::uuid();

        $result = $this->import($user, ImportSource::Cantrip, [
            self::CANTRIP_HEADER,
            "{$unknown},1,Forest,tst,,en,nonfoil,1,,false",
            'not-a-uuid,1,Forest,tst,,en,foil,1,not-a-uuid,false',
        ]);

        $this->assertSame(0, $result['skipped']);
        $this->assertSame([$printing->id], CardStack::query()->distinct()->pluck('default_card_id')->all());
        $this->assertSame([null], CardStack::query()->distinct()->pluck('container_id')->all());
    }

    #[Test]
    public function a_picked_container_takes_every_row_whatever_the_file_names(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing(7);
        [$named, $picked] = [$this->container($user, 'Named'), $this->container($user, 'Picked')];
        $strangers = $this->container(User::factory()->create(), 'Theirs');

        $this->import($user, ImportSource::Cantrip, [
            self::CANTRIP_HEADER,
            "{$printing->id},1,Forest,tst,,en,nonfoil,1,{$named->id},false",
            "{$printing->id},1,Forest,tst,,en,foil,1,{$strangers->id},false",
            "{$printing->id},1,Forest,tst,,en,etched,1,,false",
        ], $picked->id);

        $this->assertSame([$picked->id], CardStack::query()->distinct()->pluck('container_id')->all());
    }

    #[Test]
    public function without_a_pick_each_row_returns_to_its_own_container_of_the_users(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing(7);
        $named = $this->container($user, 'Named');
        $strangers = $this->container(User::factory()->create(), 'Theirs');

        $this->import($user, ImportSource::Cantrip, [
            self::CANTRIP_HEADER,
            "{$printing->id},1,Forest,tst,,en,nonfoil,1,{$named->id},false",
            "{$printing->id},1,Forest,tst,,en,foil,1,{$strangers->id},false",
            "{$printing->id},1,Forest,tst,,en,etched,1,,false",
        ]);

        $containers = CardStack::query()->get()->mapWithKeys(fn (CardStack $stack): array => [$stack->finish->name => $stack->container_id]);
        $this->assertEquals(['Nonfoil' => $named->id, 'Foil' => null, 'Etched' => null], $containers->all());
    }

    #[Test]
    public function an_amount_no_stack_can_hold_is_skipped(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing();
        $tooMany = CardStack::MAX_AMOUNT + 1;

        $result = $this->import($user, ImportSource::Cantrip, [
            self::CANTRIP_HEADER,
            "{$printing->id},{$tooMany},Forest,tst,,en,nonfoil,1,,false",
        ]);

        $this->assertSame('invalid_amount', $result['skipped_rows'][0]['reason']);
        $this->assertSame(0, CardStack::query()->count());
    }

    #[Test]
    public function the_import_answers_with_the_report_page_which_shows_the_report_until_the_next_import(): void
    {
        Storage::fake('tmp');
        $user = User::factory()->create();
        $binder = $this->container($user, 'Binder');
        $printing = $this->printing();
        $upload = function (string $rows): string {
            $filename = Str::uuid().'.csv';
            Storage::disk('tmp')->put($filename, self::CANTRIP_HEADER."\n".$rows);
            $this->withSession(['csv_uploads' => [...session('csv_uploads', []), $filename]]);

            return $filename;
        };

        $this->actingAs($user)
            ->postJson('/collection/import', ['source' => 'cantrip', 'container' => $binder->id, 'filename' => $upload("{$printing->id},2,Forest,tst,,en,nonfoil,1,,false\n")])
            ->assertOk()
            ->assertExactJson(['redirect' => route('collection.import.report')]);

        foreach ([1, 2] as $visit) {
            $this->actingAs($user)
                ->get('/collection/import/report')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('Collection/Import/ImportReportPage')
                    ->where('report.imported', 1)
                    ->where('report.source', 'cantrip')
                    ->where('report.container', ['id' => $binder->id, 'name' => 'Binder']));
        }

        $this->actingAs($user)
            ->postJson('/collection/import', ['source' => 'cantrip', 'filename' => $upload("{$printing->id},1,Forest,tst,,en,nonfoil,1,,false\n")])
            ->assertOk();
        $this->actingAs($user)
            ->get('/collection/import/report')
            ->assertInertia(fn ($page) => $page->where('report.container', null)->where('report.imported', 1));
    }

    #[Test]
    public function without_a_report_of_its_own_the_report_page_leads_to_the_import(): void
    {
        Storage::fake('tmp');
        $user = User::factory()->create();
        $printing = $this->printing();
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, self::CANTRIP_HEADER."\n{$printing->id},2,Forest,tst,,en,nonfoil,1,,false\n");

        $this->actingAs($user)->get('/collection/import/report')->assertRedirect('/collection/import');

        $this->actingAs($user)
            ->withSession(['csv_uploads' => [$filename]])
            ->postJson('/collection/import', ['source' => 'cantrip', 'filename' => $filename])
            ->assertOk();
        $this->actingAs(User::factory()->create())->get('/collection/import/report')->assertRedirect('/collection/import');
    }

    #[Test]
    public function an_import_into_another_users_container_is_refused(): void
    {
        Storage::fake('tmp');
        $user = User::factory()->create();
        $foreign = $this->container(User::factory()->create(), 'Theirs');
        $printing = $this->printing();
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, self::CANTRIP_HEADER."\n{$printing->id},2,Forest,tst,,en,nonfoil,1,,false\n");

        $this->actingAs($user)
            ->withSession(['csv_uploads' => [$filename]])
            ->postJson('/collection/import', ['source' => 'cantrip', 'container' => $foreign->id, 'filename' => $filename])
            ->assertForbidden();
        $this->assertSame(0, CardStack::query()->count());
    }

    #[Test]
    public function an_upload_refused_as_the_wrong_source_can_be_submitted_again(): void
    {
        Storage::fake('tmp');
        $user = User::factory()->create();
        $printing = $this->printing();
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, self::CANTRIP_HEADER."\n{$printing->id},2,Forest,tst,,en,nonfoil,1,,false\n");
        $this->withSession(['csv_uploads' => [$filename]]);

        $this->actingAs($user)
            ->post('/collection/import', ['source' => ImportSource::Archidekt->value, 'filename' => $filename])
            ->assertSessionHasErrors('filename');
        $this->assertSame(0, CardStack::query()->count());

        $this->actingAs($user)
            ->post('/collection/import', ['source' => ImportSource::Cantrip->value, 'filename' => $filename])
            ->assertOk()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, CardStack::query()->sole()->amount);
    }

    /**
     * @param  list<string>  $lines
     * @return array{imported: int, merged: int, skipped: int, skipped_rows: array<int, array{row: int, name: string, reason: string}>}
     */
    private function import(User $user, ImportSource $source, array $lines, ?string $containerId = null): array
    {
        Storage::fake('tmp');
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, implode("\n", $lines)."\n");

        return CsvImportService::import($user, $filename, $source, $containerId);
    }

    private function container(User $user, string $name): Container
    {
        return Container::create(['user_id' => $user->id, 'name' => $name, 'type' => 'binder', 'sort_order' => 1]);
    }

    private function stack(User $user, DefaultCard $printing, int $amount = 1, bool $proxy = false): CardStack
    {
        return CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'container_id' => null,
            'amount' => $amount,
            'finish' => Finish::Nonfoil->value,
            'language' => 'en',
            'proxy' => $proxy,
        ]);
    }

    private function printing(int $finishes = 3): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Forest',
            'searchable_name' => 'forest',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 0,
            'color_identity' => 'G',
            'scryfall_uri' => 'https://example.com/forest',
        ]);
        $set = Set::firstOrCreate(['code' => 'tst'], [
            'id' => (string) Str::uuid(),
            'name' => 'Test Set',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Forest',
            'searchable_name' => 'forest',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => $finishes,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
