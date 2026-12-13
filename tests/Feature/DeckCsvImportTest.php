<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\CardLanguage;
use App\Enums\ContainerVisibility;
use App\Enums\DeckCardRole;
use App\Enums\DeckImportSource;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Models\CardStack;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckCsvImportService;
use App\Services\TempUploads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * End-to-end tests for the deck CSV import endpoint.
 *
 * Covers route auth (private deck → 404 for non-owner), happy paths
 * for the cantrip and Archidekt formats, the replace-mode contract
 * (existing deck contents are wiped before re-load), category
 * auto-creation, skipped-row reporting, and which of a cantrip file's
 * card stacks the new deck claims.
 */
class DeckCsvImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tmp');
    }

    #[Test]
    public function show_page_renders_for_any_authenticated_user(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->get('/decks/import')
            ->assertOk();
    }

    #[Test]
    public function show_page_redirects_unauthenticated(): void
    {
        $this->get('/decks/import')
            ->assertRedirect();
    }

    #[Test]
    public function archidekt_post_creates_a_brand_new_deck_with_chosen_format(): void
    {
        $owner = $this->makeUser();
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."4,Lightning Bolt,lea,161,Instant,{$boltPrint->id}\n";
        $filename = $this->stashCsv($csv);

        $deckCountBefore = Deck::query()->where('user_id', $owner->id)->count();

        $this->actingAs($owner)
            ->post('/decks/import', [
                'source' => 'archidekt',
                'format' => CardFormat::Modern->value,
                'filename' => $filename,
            ])
            ->assertOk();

        $this->assertSame($deckCountBefore + 1, Deck::query()->where('user_id', $owner->id)->count());
        $newDeck = Deck::query()->where('user_id', $owner->id)->orderByDesc('created_at')->first();
        $this->assertSame(CardFormat::Modern->value, $newDeck->format->value);
        $this->assertSame(1, DeckCard::query()->where('deck_id', $newDeck->id)->count());
    }

    #[Test]
    public function the_import_answers_with_the_report_page_which_names_the_new_deck_until_the_next_import(): void
    {
        $owner = $this->makeUser();
        $boltPrint = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'lea', '161');
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."4,Lightning Bolt,lea,161,Instant,{$boltPrint->id}\n"
            ."1,Nowhere Card,xxx,1,Instant,\n";
        $payload = ['source' => 'archidekt', 'format' => CardFormat::Modern->value, 'deck_name' => 'Burn'];

        $this->actingAs($owner)
            ->postJson('/decks/import', [...$payload, 'filename' => $this->stashCsv($csv)])
            ->assertOk()
            ->assertExactJson(['redirect' => route('decks.import.report')]);

        $deck = Deck::query()->where('user_id', $owner->id)->sole();
        foreach ([1, 2] as $visit) {
            $this->actingAs($owner)
                ->get('/decks/import/report')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('Deck/Import/ImportReportPage')
                    ->where('report.imported', 4)
                    ->where('report.skipped', 1)
                    ->where('report.skipped_rows.0.name', 'Nowhere Card')
                    ->where('report.source', 'archidekt')
                    ->where('report.deck', ['id' => $deck->id, 'name' => 'Burn']));
        }

        $this->actingAs($owner)->postJson('/decks/import', [...$payload, 'deck_name' => 'Burn 2', 'filename' => $this->stashCsv($csv)])->assertOk();
        $this->actingAs($owner)
            ->get('/decks/import/report')
            ->assertInertia(fn ($page) => $page->where('report.deck.name', 'Burn 2'));
    }

    #[Test]
    public function without_a_report_of_its_own_the_report_page_leads_to_the_import(): void
    {
        $owner = $this->makeUser();
        $boltPrint = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'lea', '161');
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n4,Lightning Bolt,lea,161,Instant,{$boltPrint->id}\n";

        $this->actingAs($owner)->get('/decks/import/report')->assertRedirect('/decks/import');

        $this->actingAs($owner)
            ->postJson('/decks/import', ['source' => 'archidekt', 'format' => 'modern', 'filename' => $this->stashCsv($csv)])
            ->assertOk();
        $this->actingAs($this->makeUser())->get('/decks/import/report')->assertRedirect('/decks/import');
    }

    #[Test]
    public function an_upload_is_imported_once_and_only_by_the_session_that_sent_it(): void
    {
        $owner = $this->makeUser();
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."4,Lightning Bolt,lea,161,Instant,{$boltPrint->id}\n";

        $foreign = (string) Str::uuid().'.csv';
        Storage::disk('tmp')->put($foreign, $csv);
        $payload = ['source' => 'archidekt', 'format' => CardFormat::Modern->value];

        $this->actingAs($owner)
            ->post('/decks/import', [...$payload, 'filename' => $foreign])
            ->assertSessionHasErrors('filename');

        $filename = $this->stashCsv($csv);
        $this->actingAs($owner)->post('/decks/import', [...$payload, 'filename' => $filename])->assertOk();
        $this->actingAs($owner)
            ->post('/decks/import', [...$payload, 'filename' => $filename])
            ->assertSessionHasErrors('filename');

        $this->assertSame(1, Deck::query()->where('user_id', $owner->id)->count());
    }

    #[Test]
    public function an_upload_refused_as_the_wrong_source_can_be_submitted_again(): void
    {
        $owner = $this->makeUser();
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,\n";
        $filename = $this->stashCsv($csv);
        $payload = ['format' => CardFormat::Legacy->value, 'filename' => $filename];

        $this->actingAs($owner)
            ->post('/decks/import', [...$payload, 'source' => 'archidekt'])
            ->assertSessionHasErrors('filename');
        $this->assertSame([$filename], Storage::disk('tmp')->allFiles());

        $this->actingAs($owner)
            ->post('/decks/import', [...$payload, 'source' => 'cantrip'])
            ->assertOk()
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Deck::query()->where('user_id', $owner->id)->count());
    }

    #[Test]
    public function cantrip_post_creates_a_brand_new_deck_with_chosen_format(): void
    {
        $owner = $this->makeUser();
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,\n";
        $filename = $this->stashCsv($csv);

        $deckCountBefore = Deck::query()->where('user_id', $owner->id)->count();

        $this->actingAs($owner)
            ->post('/decks/import', [
                'source' => 'cantrip',
                'format' => CardFormat::Legacy->value,
                'filename' => $filename,
            ])
            ->assertOk();

        $this->assertSame($deckCountBefore + 1, Deck::query()->where('user_id', $owner->id)->count());
        $newDeck = Deck::query()->where('user_id', $owner->id)->orderByDesc('created_at')->first();
        $this->assertSame(CardFormat::Legacy->value, $newDeck->format->value);
        $this->assertSame(1, DeckCard::query()->where('deck_id', $newDeck->id)->count());
    }

    #[Test]
    public function user_supplied_deck_name_wins_over_auto_naming(): void
    {
        $owner = $this->makeUser();
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,\n";
        $filename = $this->stashCsv($csv);

        $this->actingAs($owner)
            ->post('/decks/import', [
                'source' => 'cantrip',
                'format' => CardFormat::Legacy->value,
                'deck_name' => '  My Burn Deck  ',
                'filename' => $filename,
            ])
            ->assertOk();

        $newDeck = Deck::query()->where('user_id', $owner->id)->orderByDesc('created_at')->first();
        $this->assertSame('My Burn Deck', $newDeck->name);
    }

    #[Test]
    public function commander_format_without_user_name_inherits_primary_commander_name(): void
    {
        $owner = $this->makeUser();
        $atraxa = $this->makeOracleCard('Atraxa, Praetors\' Voice');
        $atraxaPrint = $this->makeDefaultCard($atraxa, 'cmr', '347');

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."commander,,{$atraxaPrint->id},Atraxa,CMR,347,1,,,false,\n";
        $filename = $this->stashCsv($csv);

        $this->actingAs($owner)
            ->post('/decks/import', [
                'source' => 'cantrip',
                'format' => CardFormat::Commander->value,
                'filename' => $filename,
            ])
            ->assertOk();

        $newDeck = Deck::query()->where('user_id', $owner->id)->orderByDesc('created_at')->first();
        $this->assertSame('Atraxa, Praetors\' Voice', $newDeck->name);
    }

    #[Test]
    public function non_commander_format_without_user_name_falls_back_to_timestamped_default(): void
    {
        $owner = $this->makeUser();
        $owner->update(['locale' => 'en']);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,\n";
        $filename = $this->stashCsv($csv);

        $this->actingAs($owner)
            ->post('/decks/import', [
                'source' => 'cantrip',
                'format' => CardFormat::Modern->value,
                'filename' => $filename,
            ])
            ->assertOk();

        $newDeck = Deck::query()->where('user_id', $owner->id)->orderByDesc('created_at')->first();
        $this->assertStringStartsWith('Imported deck ', $newDeck->name);
        $this->assertNotSame('Imported deck', $newDeck->name);
    }

    #[Test]
    public function archidekt_format_imports_deck_cards(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $sol = $this->makeOracleCard('Sol Ring');
        $solPrint = $this->makeDefaultCard($sol, 'cmd', '263');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Sol Ring,cmd,263,Ramp,{$solPrint->id}\n";
        $filename = $this->stashCsv($csv);

        $results = DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);

        $this->assertSame(1, $results['imported']);
        $this->assertSame(0, $results['commanders']);
        $this->assertSame(0, $results['companion']);
        $this->assertSame(0, $results['skipped']);

        $deckCards = DeckCard::query()->where('deck_id', $deck->id)->get();
        $this->assertCount(1, $deckCards);
        $this->assertSame($solPrint->id, $deckCards[0]->default_card_id);
        $this->assertSame(1, $deckCards[0]->quantity);

        // Category was created on the deck.
        $cat = DeckCategory::query()->where('deck_id', $deck->id)->first();
        $this->assertNotNull($cat);
        $this->assertSame('Ramp', $cat->name);
        $this->assertSame($cat->id, $deckCards[0]->category_id);
    }

    #[Test]
    public function a_category_differing_only_in_case_or_accents_joins_the_one_the_deck_has(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $ramp = DeckCategory::create(['deck_id' => $deck->id, 'name' => 'Ramp']);
        $spells = DeckCategory::create(['deck_id' => $deck->id, 'name' => 'Zaubersprüche']);
        $sol = $this->makeDefaultCard($this->makeOracleCard('Sol Ring'), 'cmd', '263');
        $signet = $this->makeDefaultCard($this->makeOracleCard('Arcane Signet'), 'cmd', '264');
        $bolt = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'm10', '146');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Sol Ring,cmd,263,ramp,{$sol->id}\n"
            ."1,Arcane Signet,cmd,264,RAMP,{$signet->id}\n"
            ."1,Lightning Bolt,m10,146,zauberspruche,{$bolt->id}\n";

        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Archidekt);

        $this->assertEqualsCanonicalizing(
            [$ramp->id, $spells->id],
            DeckCategory::query()->where('deck_id', $deck->id)->pluck('id')->all(),
        );
        $categoryOf = DeckCard::query()->where('deck_id', $deck->id)->pluck('category_id', 'default_card_id');
        $this->assertSame($ramp->id, $categoryOf[$sol->id]);
        $this->assertSame($ramp->id, $categoryOf[$signet->id]);
        $this->assertSame($spells->id, $categoryOf[$bolt->id]);
    }

    #[Test]
    public function two_spellings_of_a_category_in_one_file_become_one_category(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $sol = $this->makeDefaultCard($this->makeOracleCard('Sol Ring'), 'cmd', '263');
        $signet = $this->makeDefaultCard($this->makeOracleCard('Arcane Signet'), 'cmd', '264');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Sol Ring,cmd,263,Ramp,{$sol->id}\n"
            ."1,Arcane Signet,cmd,264,ramp,{$signet->id}\n";

        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Archidekt);

        $this->assertSame(['Ramp'], DeckCategory::query()->where('deck_id', $deck->id)->pluck('name')->all());
        $this->assertCount(1, DeckCard::query()->where('deck_id', $deck->id)->distinct()->pluck('category_id'));
    }

    #[Test]
    public function archidekt_routes_commander_category_to_command_zone(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private, CardFormat::Commander);
        $atraxa = $this->makeOracleCard('Atraxa, Praetors\' Voice');
        $atraxaPrint = $this->makeDefaultCard($atraxa, 'cmr', '347');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Atraxa,cmr,347,Commander,{$atraxaPrint->id}\n";
        $filename = $this->stashCsv($csv);

        $results = DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);

        $this->assertSame(0, $results['imported']);
        $this->assertSame(1, $results['commanders']);
        // The commander row IS a deck_card row now (zone=command), so
        // assert there are no plain mainboard rows rather than zero
        // deck_cards overall.
        $this->assertSame(0, DeckCard::query()->where('deck_id', $deck->id)->whereNull('role')->count());

        $row = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->where('zone', DeckZone::Command->value)
            ->first();
        $this->assertNotNull($row);
        $this->assertSame($atraxa->id, $row->oracle_card_id);
    }

    #[Test]
    public function archidekt_drops_default_type_categories_so_no_custom_groups_are_created(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $sol = $this->makeOracleCard('Sol Ring');
        $solPrint = $this->makeDefaultCard($sol, 'cmd', '263');
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Sol Ring,cmd,263,Artifact,{$solPrint->id}\n"
            ."1,Lightning Bolt,lea,161,instant,{$boltPrint->id}\n";
        $filename = $this->stashCsv($csv);

        DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);

        $this->assertSame(0, DeckCategory::query()->where('deck_id', $deck->id)->count());
        $deckCards = DeckCard::query()->where('deck_id', $deck->id)->get();
        $this->assertCount(2, $deckCards);
        foreach ($deckCards as $dc) {
            $this->assertNull($dc->category_id);
        }
    }

    #[Test]
    public function cantrip_format_round_trips_commander_companion_and_card_rows(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private, CardFormat::Commander);
        $atraxa = $this->makeOracleCard('Atraxa, Praetors\' Voice');
        $atraxaPrint = $this->makeDefaultCard($atraxa, 'cmr', '347');
        $lurrus = $this->makeOracleCard('Lurrus of the Dream-Den');
        $lurrusPrint = $this->makeDefaultCard($lurrus, 'iko', '226');
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."commander,,{$atraxaPrint->id},Atraxa,CMR,347,1,,,false,\n"
            ."companion,,{$lurrusPrint->id},Lurrus,IKO,226,1,,,,\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,Burn,,\n";
        $filename = $this->stashCsv($csv);

        $results = DeckCsvImportService::import($deck, $filename, DeckImportSource::Cantrip);

        $this->assertSame(4, $results['imported']);
        $this->assertSame(1, $results['commanders']);
        $this->assertSame(1, $results['companion']);
        $this->assertSame(0, $results['skipped']);

        $deck->refresh();

        // Companion now lives in deck_cards with role=companion.
        $companionRow = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->where('role', DeckCardRole::Companion->value)
            ->first();
        $this->assertNotNull($companionRow);
        $this->assertSame($lurrus->id, $companionRow->oracle_card_id);
        $this->assertSame($lurrusPrint->id, $companionRow->default_card_id);

        // Command zone — primary commander, no partner/sig spell.
        $commanderRows = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->where('zone', DeckZone::Command->value)
            ->get();
        $this->assertCount(1, $commanderRows);
        $this->assertSame($atraxa->id, $commanderRows[0]->oracle_card_id);
        $this->assertSame($atraxaPrint->id, $commanderRows[0]->default_card_id);
        $this->assertSame(DeckCardRole::Commander, $commanderRows[0]->role);

        // Mainboard row.
        $deckCard = DeckCard::query()
            ->where('deck_id', $deck->id)
            ->where('zone', DeckZone::Main->value)
            ->first();
        $this->assertNotNull($deckCard);
        $this->assertSame($boltPrint->id, $deckCard->default_card_id);
        $this->assertSame(4, $deckCard->quantity);
        $this->assertSame('main', $deckCard->zone->value);
    }

    #[Test]
    public function cantrip_format_reads_each_cards_plan_and_older_files_get_the_defaults(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'm10', '146');
        $boltPrint->update(['finishes' => 3]);
        $ring = $this->makeOracleCard('Sol Ring');
        $ringPrint = $this->makeDefaultCard($ring, 'cmd', '263');

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID,Finish,Language,Proxy\n"
            ."card,,{$boltPrint->id},Lightning Bolt,M10,146,2,main,,,,foil,de,true\n"
            ."card,,{$ringPrint->id},Sol Ring,CMD,263,1,main,,,,,,\n";
        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $rows = DeckCard::query()->where('deck_id', $deck->id)->get()->keyBy('oracle_card_id');
        $this->assertSame(
            [Finish::Foil, CardLanguage::De, true],
            [$rows[$bolt->id]->finish, $rows[$bolt->id]->language, $rows[$bolt->id]->proxy],
        );
        $this->assertSame(
            [Finish::Nonfoil, CardLanguage::En, false],
            [$rows[$ring->id]->finish, $rows[$ring->id]->language, $rows[$ring->id]->proxy],
        );
    }

    #[Test]
    public function archidekt_format_reads_the_optional_finish_and_language_columns(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'm10', '146');
        $boltPrint->update(['finishes' => 3]);

        $csv = "Quantity,Name,Finish,Language,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."4,Lightning Bolt,Foil,JA,m10,146,Burn,{$boltPrint->id}\n";
        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Archidekt);

        $row = DeckCard::query()->where('deck_id', $deck->id)->sole();
        $this->assertSame([Finish::Foil, CardLanguage::Ja], [$row->finish, $row->language]);
    }

    #[Test]
    public function cantrip_format_attaches_owned_card_stacks_via_pivot(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $stack = $this->makeCardStack($owner, $boltPrint, 4);

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,{$stack->id}\n";
        $filename = $this->stashCsv($csv);

        DeckCsvImportService::import($deck, $filename, DeckImportSource::Cantrip);

        $deckCard = DeckCard::query()->where('deck_id', $deck->id)->first();
        $this->assertNotNull($deckCard);
        $attached = $deckCard->cardStacks()->pluck('card_stacks.id')->all();
        $this->assertSame([$stack->id], $attached);
    }

    #[Test]
    public function cantrip_format_silently_drops_card_stacks_owned_by_someone_else(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $strangerStack = $this->makeCardStack($stranger, $boltPrint, 4);

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,{$strangerStack->id}\n";
        $filename = $this->stashCsv($csv);

        DeckCsvImportService::import($deck, $filename, DeckImportSource::Cantrip);

        $deckCard = DeckCard::query()->where('deck_id', $deck->id)->first();
        $this->assertNotNull($deckCard);
        $this->assertSame([], $deckCard->cardStacks()->pluck('card_stacks.id')->all());
    }

    /**
     * Each stack the row names is one reason not to claim it, and each would
     * fit the count if its own check were gone: the 3 + 1 that do claim leave
     * room for none of the others, and the 2 between them overflows.
     */
    #[Test]
    public function cantrip_format_claims_only_free_stacks_of_the_rows_printing_that_fit_its_count(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $otherPrint = $this->makeDefaultCard($bolt, 'm10', '146');

        $claimedElsewhere = $this->makeCardStack($owner, $boltPrint, 1);
        $otherDeckCard = $this->claimForAnotherDeck($owner, $claimedElsewhere);
        $wrongPrinting = $this->makeCardStack($owner, $otherPrint, 1);
        $strangers = $this->makeCardStack($stranger, $boltPrint, 1);
        $fits = $this->makeCardStack($owner, $boltPrint, 3);
        $overflows = $this->makeCardStack($owner, $boltPrint, 2);
        $fillsUp = $this->makeCardStack($owner, $boltPrint, 1);

        $stackIds = implode(',', [
            $claimedElsewhere->id, $wrongPrinting->id, $strangers->id, $fits->id, $overflows->id, $fillsUp->id,
        ]);
        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,4,main,,,\"{$stackIds}\"\n";
        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $deckCard = DeckCard::query()->where('deck_id', $deck->id)->sole();
        $this->assertEqualsCanonicalizing([$fits->id, $fillsUp->id], $this->claimedStackIds($deckCard));
        $this->assertSame([$otherDeckCard->id], $claimedElsewhere->deckCards()->pluck('deck_cards.id')->all());
    }

    #[Test]
    public function a_stack_two_rows_name_is_claimed_by_the_first_of_them_only(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $stack = $this->makeCardStack($owner, $boltPrint, 2);

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,2,main,,,{$stack->id}\n"
            ."card,,{$boltPrint->id},Lightning Bolt,LEA,161,2,side,,,{$stack->id}\n";
        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $rows = DeckCard::query()->where('deck_id', $deck->id)->get()->keyBy(fn (DeckCard $row) => $row->zone->value);
        $this->assertSame([$stack->id], $this->claimedStackIds($rows['main']));
        $this->assertSame([], $this->claimedStackIds($rows['side']));
    }

    /**
     * The export names the source deck's claims; importing it beside that
     * deck claims nothing, importing it once the source has let go claims
     * the stack again.
     */
    #[Test]
    public function importing_an_export_beside_its_source_deck_leaves_the_source_its_claims(): void
    {
        $owner = $this->makeUser();
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $stack = $this->makeCardStack($owner, $boltPrint, 4);
        $sourceCard = $this->claimForAnotherDeck($owner, $stack, 4);

        $export = $this->actingAs($owner)->get('/decks/'.$sourceCard->deck_id.'/export');
        $export->assertOk();
        $csv = $export->streamedContent();

        $beside = $this->makeDeck($owner, ContainerVisibility::Private);
        DeckCsvImportService::import($beside, $this->stashCsv($csv), DeckImportSource::Cantrip);
        $this->assertSame([], $this->claimedStackIds(DeckCard::query()->where('deck_id', $beside->id)->sole()));
        $this->assertSame([$stack->id], $this->claimedStackIds($sourceCard));

        $sourceCard->cardStacks()->detach();
        $restored = $this->makeDeck($owner, ContainerVisibility::Private);
        DeckCsvImportService::import($restored, $this->stashCsv($csv), DeckImportSource::Cantrip);
        $this->assertSame([$stack->id], $this->claimedStackIds(DeckCard::query()->where('deck_id', $restored->id)->sole()));
    }

    /**
     * A command-zone or companion card is one copy, whatever the file's
     * count says: the stack of two overflows it, the single after it fits.
     */
    #[Test]
    public function cantrip_format_claims_stacks_for_the_command_zone_and_the_companion_too(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private, CardFormat::Commander);
        $atraxa = $this->makeOracleCard('Atraxa, Praetors\' Voice');
        $atraxaPrint = $this->makeDefaultCard($atraxa, 'cmr', '347');
        $lurrus = $this->makeOracleCard('Lurrus of the Dream-Den');
        $lurrusPrint = $this->makeDefaultCard($lurrus, 'iko', '226');
        $pair = $this->makeCardStack($owner, $atraxaPrint, 2);
        $single = $this->makeCardStack($owner, $atraxaPrint, 1);
        $lurrusStack = $this->makeCardStack($owner, $lurrusPrint, 1);

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID\n"
            ."commander,,{$atraxaPrint->id},Atraxa,CMR,347,2,command,,false,\"{$pair->id},{$single->id}\"\n"
            ."companion,,{$lurrusPrint->id},Lurrus,IKO,226,1,companion,,,{$lurrusStack->id}\n";
        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $rows = DeckCard::query()->where('deck_id', $deck->id)->get()->keyBy(fn (DeckCard $row) => $row->role->value);
        $this->assertSame([$single->id], $this->claimedStackIds($rows[DeckCardRole::Commander->value]));
        $this->assertSame([$lurrusStack->id], $this->claimedStackIds($rows[DeckCardRole::Companion->value]));
    }

    #[Test]
    public function claims_covering_every_copy_hand_the_card_their_values_and_partial_ones_keep_the_plan(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'm10', '146');
        $boltPrint->update(['finishes' => 3]);
        $ring = $this->makeOracleCard('Sol Ring');
        $ringPrint = $this->makeDefaultCard($ring, 'cmd', '263');
        $ringPrint->update(['finishes' => 3]);
        $boltA = $this->makeCardStack($owner, $boltPrint, 1, Finish::Foil, CardLanguage::De);
        $boltB = $this->makeCardStack($owner, $boltPrint, 1, Finish::Foil, CardLanguage::De);
        $ringStack = $this->makeCardStack($owner, $ringPrint, 1, Finish::Foil, CardLanguage::De);

        $csv = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID,Finish,Language,Proxy\n"
            ."card,,{$boltPrint->id},Lightning Bolt,M10,146,2,main,,,\"{$boltA->id},{$boltB->id}\",nonfoil,en,false\n"
            ."card,,{$ringPrint->id},Sol Ring,CMD,263,3,main,,,{$ringStack->id},nonfoil,en,false\n";
        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $rows = DeckCard::query()->where('deck_id', $deck->id)->get()->keyBy('oracle_card_id');
        $this->assertSame([Finish::Foil, CardLanguage::De], [$rows[$bolt->id]->finish, $rows[$bolt->id]->language]);
        $this->assertSame([Finish::Nonfoil, CardLanguage::En], [$rows[$ring->id]->finish, $rows[$ring->id]->language]);
        $this->assertSame([$ringStack->id], $this->claimedStackIds($rows[$ring->id]));
    }

    /**
     * @return array<string, array{0: CardFormat, 1: list<string>, 2: array<string, string>}>
     */
    public static function rolesTheFormatLacks(): array
    {
        return [
            'Legacy: no command zone, no signature spell' => [
                CardFormat::Legacy,
                ['commander', 'partner', 'signature_spell', 'companion'],
                ['commander' => 'no_command_zone', 'partner' => 'no_command_zone', 'signature_spell' => 'no_signature_spell'],
            ],
            'Commander: no signature spell' => [
                CardFormat::Commander,
                ['commander', 'signature_spell', 'partner_signature_spell', 'companion'],
                ['signature_spell' => 'no_signature_spell', 'partner_signature_spell' => 'no_signature_spell'],
            ],
            'Oathbreaker: no companion' => [
                CardFormat::Oathbreaker,
                ['commander', 'signature_spell', 'companion'],
                ['companion' => 'no_companion'],
            ],
        ];
    }

    /**
     * @param  list<string>  $roles  One row per role, in file order.
     * @param  array<string, string>  $moved  Role → why the format has no place for it.
     */
    #[Test]
    #[DataProvider('rolesTheFormatLacks')]
    public function a_role_the_format_lacks_imports_as_a_main_deck_card_and_is_listed(CardFormat $format, array $roles, array $moved): void
    {
        $deck = $this->makeDeck($this->makeUser(), ContainerVisibility::Private, $format);
        $csv = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner\n";
        $prints = [];
        foreach ($roles as $index => $role) {
            $prints[$role] = $this->makeDefaultCard($this->makeOracleCard("Card {$role}"), 'cmr', (string) ($index + 1));
            // A sideboard zone on a command-zone row still lands the moved card in the main deck.
            $csv .= "{$role},{$prints[$role]->id},Card {$role},CMR,".($index + 1).",1,side,,\n";
        }

        $results = DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $expectedRows = [];
        foreach ($roles as $index => $role) {
            if (isset($moved[$role])) {
                $expectedRows[] = ['row' => $index + 2, 'name' => "Card {$role}", 'reason' => $moved[$role]];
            }
        }
        $this->assertSame($expectedRows, $results['moved_rows']);
        $this->assertSame(count($moved), $results['imported']);
        $cards = DeckCard::query()->where('deck_id', $deck->id)->get()->keyBy('default_card_id');
        foreach ($roles as $role) {
            $card = $cards[$prints[$role]->id];
            if (isset($moved[$role])) {
                $this->assertNull($card->role, $role);
                $this->assertSame(DeckZone::Main, $card->zone, $role);
            } else {
                $this->assertSame($role, $card->role?->value, $role);
            }
        }
    }

    #[Test]
    public function a_second_commander_row_becomes_the_partner_and_a_third_is_left_out(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private, CardFormat::Commander);
        $prints = [];
        foreach (['Kraum, Ludevic\'s Opus', 'Tymna the Weaver', 'Thrasios, Triton Hero'] as $index => $name) {
            $prints[] = $this->makeDefaultCard($this->makeOracleCard($name), 'c16', (string) ($index + 1));
        }
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n";
        foreach ($prints as $index => $print) {
            $csv .= "1,Card {$index},c16,".($index + 1).",Commander,{$print->id}\n";
        }

        $results = DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Archidekt);

        $this->assertSame(2, $results['commanders']);
        $roles = DeckCard::query()->where('deck_id', $deck->id)->pluck('role', 'default_card_id');
        $this->assertSame(DeckCardRole::Commander, $roles[$prints[0]->id]);
        $this->assertSame(DeckCardRole::Partner, $roles[$prints[1]->id]);
        $this->assertArrayNotHasKey($prints[2]->id, $roles->all());
        $this->assertSame(1, $results['skipped']);
        $this->assertSame([['row' => 4, 'name' => 'Card 2', 'reason' => 'slot_taken']], $results['skipped_rows']);
    }

    #[Test]
    public function a_second_companion_and_a_partners_spell_without_a_partner_are_reported_as_left_out(): void
    {
        $oathbreaker = $this->makeDeck($this->makeUser(), ContainerVisibility::Private, CardFormat::Oathbreaker);
        $commander = $this->makeDeck($this->makeUser(), ContainerVisibility::Private, CardFormat::Commander);
        $prints = [];
        foreach (['Walker', 'Spell', 'Partner Spell', 'Lurrus', 'Jegantha'] as $index => $name) {
            $prints[$name] = $this->makeDefaultCard($this->makeOracleCard($name), 'cmr', (string) ($index + 1));
        }
        $header = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner\n";

        $spells = DeckCsvImportService::import($oathbreaker, $this->stashCsv($header
            ."commander,{$prints['Walker']->id},Walker,CMR,1,1,,,\n"
            ."signature_spell,{$prints['Spell']->id},Spell,CMR,2,1,,,\n"
            ."partner_signature_spell,{$prints['Partner Spell']->id},Partner Spell,CMR,3,1,,,\n"), DeckImportSource::Cantrip);
        $companions = DeckCsvImportService::import($commander, $this->stashCsv($header
            ."companion,{$prints['Lurrus']->id},Lurrus,CMR,4,1,,,\n"
            ."companion,{$prints['Jegantha']->id},Jegantha,CMR,5,1,,,\n"), DeckImportSource::Cantrip);

        $this->assertSame([['row' => 4, 'name' => 'Partner Spell', 'reason' => 'slot_taken']], $spells['skipped_rows']);
        $this->assertSame([['row' => 3, 'name' => 'Jegantha', 'reason' => 'slot_taken']], $companions['skipped_rows']);
        $this->assertSame(1, $companions['skipped']);
        $this->assertSame([], $companions['moved_rows']);
    }

    #[Test]
    public function a_commander_row_on_a_deck_with_a_commander_becomes_its_partner(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private, CardFormat::Commander);
        $kraum = $this->makeDefaultCard($this->makeOracleCard('Kraum, Ludevic\'s Opus'), 'c16', '1');
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $kraum->oracle_id,
            'default_card_id' => $kraum->id,
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);
        $tymna = $this->makeDefaultCard($this->makeOracleCard('Tymna the Weaver'), 'c16', '2');
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Tymna,c16,2,Commander,{$tymna->id}\n";

        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Archidekt);

        $this->assertSame(
            DeckCardRole::Partner,
            DeckCard::query()->where('deck_id', $deck->id)->where('default_card_id', $tymna->id)->value('role'),
        );
    }

    #[Test]
    public function cantrip_format_keeps_maybeboard_rows_in_the_maybeboard(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'lea', '161');
        $csv = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone\n"
            ."card,{$bolt->id},Lightning Bolt,LEA,161,2,maybe\n";

        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $this->assertSame(DeckZone::Maybe, DeckCard::query()->where('deck_id', $deck->id)->sole()->zone);
    }

    #[Test]
    public function an_unknown_or_malformed_scryfall_id_falls_back_to_set_and_collector_number(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'lea', '161');
        $unknown = (string) Str::uuid();
        $csv = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Card Stack ID\n"
            ."card,{$unknown},Lightning Bolt,LEA,161,1,main,\n"
            ."card,not-a-uuid,Lightning Bolt,LEA,161,1,side,not-a-uuid\n";

        $results = DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $this->assertSame(2, $results['imported']);
        $this->assertSame([$bolt->id], DeckCard::query()->where('deck_id', $deck->id)->distinct()->pluck('default_card_id')->all());
    }

    #[Test]
    public function a_row_of_more_than_999_copies_is_left_out(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'lea', '161');
        $csv = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone\n"
            ."card,{$bolt->id},Lightning Bolt,LEA,161,100000,main\n";

        $results = DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Cantrip);

        $this->assertSame(1, $results['skipped']);
        $this->assertSame(0, DeckCard::query()->where('deck_id', $deck->id)->count());
    }

    #[Test]
    public function archidekt_sideboard_and_maybeboard_rows_land_in_their_zones_with_their_language(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $pyro = $this->makeDefaultCard($this->makeOracleCard('Pyroblast'), 'ice', '212');
        $bolt = $this->makeDefaultCard($this->makeOracleCard('Lightning Bolt'), 'lea', '161');
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID,Language\n"
            ."2,Pyroblast,ice,212,Sideboard,{$pyro->id},JP\n"
            ."1,Lightning Bolt,lea,161,Maybeboard,{$bolt->id},KR\n";

        DeckCsvImportService::import($deck, $this->stashCsv($csv), DeckImportSource::Archidekt);

        $rows = DeckCard::query()->where('deck_id', $deck->id)->get()->keyBy('default_card_id');
        $this->assertSame([DeckZone::Side, 'ja'], [$rows[$pyro->id]->zone, $rows[$pyro->id]->language->value]);
        $this->assertSame([DeckZone::Maybe, 'ko'], [$rows[$bolt->id]->zone, $rows[$bolt->id]->language->value]);
        $this->assertSame(0, DeckCategory::query()->where('deck_id', $deck->id)->count());
    }

    #[Test]
    public function archidekt_import_preserves_existing_commanders_on_target_deck(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $atraxa = $this->makeOracleCard('Atraxa, Praetors\' Voice');
        $atraxaPrint = $this->makeDefaultCard($atraxa, 'cmr', '347');
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $atraxa->id,
            'default_card_id' => $atraxaPrint->id,
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);

        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');
        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Lightning Bolt,lea,161,,{$boltPrint->id}\n";
        $filename = $this->stashCsv($csv);

        DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);

        $this->assertSame(
            1,
            DeckCard::query()->where('deck_id', $deck->id)->where('zone', DeckZone::Command->value)->count()
        );
    }

    #[Test]
    public function uploading_a_file_that_does_not_match_the_chosen_source_format_is_reported(): void
    {
        app()->setLocale('en');

        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);

        // Cantrip-flavored CSV (uses "Edition" / "Count"), uploaded as Archidekt
        // (which expects "Edition Code" / "Quantity"). The header check should
        // surface the wrong-source-format message rather than the raw missing
        // headers list.
        $csv = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone\n"
            ."card,abc,Lightning Bolt,LEA,161,4,main\n";
        $filename = $this->stashCsv($csv);

        try {
            DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);
            $this->fail('Expected ValidationException for wrong source format.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filename', $e->errors());
            $message = $e->errors()['filename'][0];
            $this->assertStringContainsString('does not match the chosen source format', $message);
            $this->assertStringNotContainsString('validation.custom.file', $message);
        }
    }

    #[Test]
    public function failed_import_does_not_leave_an_orphan_deck_behind(): void
    {
        $owner = $this->makeUser();

        $csv = "Role,Scryfall ID,Name,Edition,Collector Number,Count,Zone\n"
            ."card,abc,Lightning Bolt,LEA,161,4,main\n";
        $filename = $this->stashCsv($csv);

        $deckCountBefore = Deck::query()->where('user_id', $owner->id)->count();

        $this->actingAs($owner)
            ->post('/decks/import', [
                'source' => 'archidekt',
                'format' => CardFormat::Modern->value,
                'filename' => $filename,
            ])
            ->assertSessionHasErrors('filename');

        $this->assertSame(
            $deckCountBefore,
            Deck::query()->where('user_id', $owner->id)->count(),
            'A failed import should not have created a deck.',
        );
    }

    #[Test]
    public function rows_with_unknown_scryfall_id_are_reported_as_skipped(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            .'1,Mystery,xxx,000,,'.(string) Str::uuid()."\n";
        $filename = $this->stashCsv($csv);

        $results = DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);

        $this->assertSame(0, $results['imported']);
        $this->assertSame(1, $results['skipped']);
        $this->assertSame('card_not_found', $results['skipped_rows'][0]['reason']);
    }

    #[Test]
    public function uploaded_tmp_file_is_deleted_after_successful_import(): void
    {
        $owner = $this->makeUser();
        $deck = $this->makeDeck($owner, ContainerVisibility::Private);
        $bolt = $this->makeOracleCard('Lightning Bolt');
        $boltPrint = $this->makeDefaultCard($bolt, 'lea', '161');

        $csv = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n"
            ."1,Lightning Bolt,lea,161,,{$boltPrint->id}\n";
        $filename = $this->stashCsv($csv);

        DeckCsvImportService::import($deck, $filename, DeckImportSource::Archidekt);

        $this->assertFalse(Storage::disk('tmp')->exists($filename));
    }

    /**
     * Put a CSV on the tmp disk as an upload of this test's session, the
     * way the upload endpoint does ({@see TempUploads}).
     */
    private function stashCsv(string $contents): string
    {
        $filename = (string) Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, $contents);
        $this->withSession(['csv_uploads' => [...session('csv_uploads', []), $filename]]);

        return $filename;
    }

    private function makeUser(): User
    {
        return User::factory()->create();
    }

    private function makeDeck(User $user, ContainerVisibility $visibility, CardFormat $format = CardFormat::Legacy): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => 'Test Deck',
            'format' => $format->value,
            'visibility' => $visibility->value,
        ]);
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
            'cmc' => 1,
            'color_identity' => 'C',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
    }

    private function makeDefaultCard(OracleCard $oracle, string $setCode, string $collectorNumber): DefaultCard
    {
        $set = Set::firstOrCreate(
            ['code' => $setCode],
            [
                'id' => (string) Str::uuid(),
                'name' => 'Test Set '.strtoupper($setCode),
                'released_at' => '2026-01-01',
                'card_count' => 1,
                'set_type' => 'expansion',
                'scryfall_uri' => 'https://example.com/set/'.$setCode,
                'path' => $setCode,
            ]
        );

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => $collectorNumber,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }

    private function makeCardStack(
        User $user,
        DefaultCard $default,
        int $amount = 1,
        Finish $finish = Finish::Nonfoil,
        CardLanguage $language = CardLanguage::En,
    ): CardStack {
        return CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $default->id,
            'amount' => $amount,
            'finish' => $finish,
            'language' => $language,
        ]);
    }

    /**
     * A deck card of the stack's printing on a deck of its own, claiming it.
     */
    private function claimForAnotherDeck(User $owner, CardStack $stack, int $quantity = 1): DeckCard
    {
        $deckCard = DeckCard::create([
            'deck_id' => $this->makeDeck($owner, ContainerVisibility::Private)->id,
            'oracle_card_id' => DefaultCard::query()->whereKey($stack->default_card_id)->value('oracle_id'),
            'default_card_id' => $stack->default_card_id,
            'zone' => DeckZone::Main->value,
            'quantity' => $quantity,
        ]);
        $deckCard->cardStacks()->attach($stack->id);

        return $deckCard;
    }

    /**
     * @return list<string>
     */
    private function claimedStackIds(DeckCard $deckCard): array
    {
        return $deckCard->cardStacks()->pluck('card_stacks.id')->all();
    }
}
