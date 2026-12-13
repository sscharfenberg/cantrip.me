<?php

namespace Tests\Feature;

use App\Enums\Finish;
use App\Enums\ImportSource;
use App\Models\CardStack;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\CardNameNormalizer;
use App\Services\CsvImportService;
use App\Services\ImportFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The card-scanner apps' collection exports, each in the shape the app
 * writes it (headers, delimiter, extra lines, value spellings), recognised
 * by their headers and imported with every copy's language, condition and
 * finish. A value no app is known to write does not cost the row its
 * cards: the default is taken and the row reported.
 */
class AppCollectionImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tmp');
        $this->user = User::factory()->create();
    }

    #[Test]
    public function a_manabox_export_imports_each_rows_language_condition_and_finish(): void
    {
        $signet = $this->printing('tmc', 'Arcane Signet', '57');
        $angel = $this->printing('cmm', 'Avacyn, Angel of Hope', '183★');

        $result = $this->import(ImportSource::ManaBox, implode("\r\n", [
            'Binder Name,Binder Type,Name,Set code,Set name,Collector number,Foil,Rarity,Quantity,ManaBox ID,Scryfall ID,Purchase price,Misprint,Altered,Signed,Condition,Language,Proxy,Purchase price currency,Added',
            'test,binder,Arcane Signet,TMC,Teenage Mutant Ninja Turtles Eternal,57,normal,uncommon,1,111174,'.$signet->id.',0.54,false,false,false,played,ja,false,EUR,2026-12-13T06:06:19.056Z',
            'test,binder,Arcane Signet,TMC,Teenage Mutant Ninja Turtles Eternal,57,normal,uncommon,2,111174,'.$signet->id.',0.54,false,false,false,near_mint,zh_TW,false,EUR,2026-12-13T06:06:19.056Z',
            '"test","binder","Avacyn, Angel of Hope",CMM,Commander Masters,183★,etched,mythic,1,1,,,false,false,false,excellent,de,false,EUR,2026-12-13T06:06:19.056Z',
        ]));

        $this->assertSame(['imported' => 3, 'merged' => 0, 'skipped' => 0], array_intersect_key($result, array_flip(['imported', 'merged', 'skipped'])));
        $this->assertSame([], $result['adjusted_rows']);
        $this->assertStacks([
            [$signet->id, 1, 'ja', 'played', Finish::Nonfoil],
            [$signet->id, 2, 'zht', 'near_mint', Finish::Nonfoil],
            [$angel->id, 1, 'de', 'excellent', Finish::Etched],
        ]);
    }

    #[Test]
    public function a_delver_lens_export_is_read_from_tabs_with_the_set_named_and_counts_written_2x(): void
    {
        $inn = $this->printing('fin', "Adventurer's Inn", '271', 'Final Fantasy');
        $nazgul = $this->printing('ltr', 'Nazgûl', '100', 'The Lord of the Rings: Tales of Middle-earth');

        $result = $this->import(ImportSource::DelverLens, implode("\n", [
            "QuantityX\tName\tEdition\tCollector's number\tIs Commander?\tCondition\tFoil",
            "2x\tAdventurer's Inn\tFinal Fantasy\t271\t\tNear Mint\t",
            "3x\tNazgul\tThe Lord of the Rings: Tales of Middle-earth\t100\t\tNear Mint\tFoil",
        ]));

        $this->assertSame(0, $result['skipped']);
        $this->assertStacks([
            [$inn->id, 2, 'en', 'near_mint', Finish::Nonfoil],
            [$nazgul->id, 3, 'en', 'near_mint', Finish::Foil],
        ]);
    }

    #[Test]
    public function a_windows_1252_file_as_excel_saves_it_is_read_as_such_from_the_upload_to_the_cards(): void
    {
        // Jötun Grunt has no collector number: only its name, read right, finds it in its set.
        $vault = $this->printing('all', "Lim-Dûl's Vault", '23', 'Alliances');
        $grunt = $this->printing('csp', 'Jötun Grunt', '8', 'Coldsnap');
        $content = mb_convert_encoding(implode("\r\n", [
            '"sep=,"',
            'Folder Name,Quantity,Trade Quantity,Card Name,Set Code,Set Name,Card Number,Condition,Printing,Language,Price Bought,Date Bought',
            "Binder,2,0,Lim-Dûl's Vault,ALL,Alliances,23,NearMint,Normal,German,0.10,2026-01-01",
            'Binder,1,0,Jötun Grunt,CSP,Coldsnap,,Excellent,Foil,English,0.10,2026-01-01',
        ]), 'Windows-1252', 'UTF-8');
        $this->assertFalse(mb_check_encoding($content, 'UTF-8'), 'the file is no UTF-8');

        $upload = $this->actingAs($this->user)
            ->postJson('/collection/import/upload', ['file' => UploadedFile::fake()->createWithContent('Collection.csv', $content)])
            ->assertOk()
            ->assertJson(['source' => ImportSource::DragonShield->value]);
        $this->assertStringContainsString("Lim-Dûl's Vault,ALL", Storage::disk('tmp')->get($upload->json('filename')));
        $this->actingAs($this->user)
            ->postJson('/collection/import', ['source' => ImportSource::DragonShield->value, 'filename' => $upload->json('filename')])
            ->assertOk();

        $this->assertStacks([
            [$vault->id, 2, 'de', 'near_mint', Finish::Nonfoil],
            [$grunt->id, 1, 'en', 'excellent', Finish::Foil],
        ]);
    }

    #[Test]
    public function a_dragon_shield_export_steps_over_its_sep_line_and_reads_its_printing_and_condition_words(): void
    {
        $cradle = $this->printing('usg', "Gaea's Cradle", '321');
        $sol = $this->printing('plst', 'Sol Ring', 'ZEN-213');

        $result = $this->import(ImportSource::DragonShield, implode("\r\n", [
            '"sep=,"',
            'Folder Name,Quantity,Trade Quantity,Card Name,Set Code,Set Name,Card Number,Condition,Printing,Language,Price Bought,Date Bought,LOW,MID,MARKET',
            'TV Wall,1,0,"Gaea\'s Cradle",USG,"Urza\'s Saga",321,NearMint,Normal,English,0.00,2025-06-14,1498.00,1869.99,1737.91',
            '01,2,0,Sol Ring,PLST,The List,ZEN-213,Good,Surge Foil,German,0.00,2025-06-14,1.00,1.00,1.00',
            '01,1,0,Sol Ring,PLST,The List,ZEN-213,Excellent,,Japanese,0.00,2025-06-14,1.00,1.00,1.00',
        ]));

        $this->assertSame(0, $result['skipped']);
        $this->assertStacks([
            [$cradle->id, 1, 'en', 'near_mint', Finish::Nonfoil],
            [$sol->id, 2, 'de', 'good', Finish::Foil],
            [$sol->id, 1, 'ja', 'excellent', Finish::Nonfoil],
        ]);
    }

    #[Test]
    public function a_deckbox_export_finds_a_variant_by_name_and_reads_etched_from_its_printing_note(): void
    {
        $thrull = $this->printing('fem', 'Armor Thrull', '33a');
        $this->printing('fem', 'Armor Thrull', '33b');
        $this->printing('por', 'Alabaster Dragon', '5');
        $blessing = $this->printing('por', 'Angelic Blessing', '7');
        $sword = $this->printing('cmm', 'Sword of the Animist', '400');

        $result = $this->import(ImportSource::Deckbox, implode("\n", [
            'Count,Tradelist Count,Name,Edition,Edition Code,Card Number,Condition,Language,Foil,Signed,Artist Proof,Altered Art,Misprint,Printing Id,Printing Note,Tags,My Price',
            '1,1,Armor Thrull,Fallen Empires,fem,33,Good (Lightly Played),English,,,,,,1,,"",$0.00',
            '2,2,Angelic Blessing,Portal,por,5,Heavily Played,Traditional Chinese,,,,,,2,,"",$0.00',
            '1,1,Sword of the Animist,Commander Masters,cmm,400,Near Mint,Chinese,,,,,,3,Foil Etched,"",$0.00',
        ]));

        $this->assertSame(0, $result['skipped']);
        $this->assertStacks([
            [$thrull->id, 1, 'en', 'light_played', Finish::Nonfoil],
            [$blessing->id, 2, 'zht', 'poor', Finish::Nonfoil],
            [$sword->id, 1, 'zhs', 'near_mint', Finish::Etched],
        ]);
    }

    #[Test]
    public function a_deckbox_export_with_the_optional_scryfall_id_keeps_the_exact_printing(): void
    {
        $this->printing('fem', 'Armor Thrull', '33a');
        $b = $this->printing('fem', 'Armor Thrull', '33b');

        $result = $this->import(ImportSource::Deckbox, implode("\n", [
            'Count,Tradelist Count,Name,Edition,Edition Code,Card Number,Condition,Language,Foil,Printing Note,Scryfall ID',
            '1,1,Armor Thrull,Fallen Empires,fem,33,Near Mint,English,,,'.$b->id,
        ]));

        $this->assertSame(0, $result['skipped']);
        $this->assertStacks([[$b->id, 1, 'en', 'near_mint', Finish::Nonfoil]]);
    }

    #[Test]
    public function a_value_no_app_is_known_to_write_is_imported_as_the_default_and_reported(): void
    {
        $signet = $this->printing('tmc', 'Arcane Signet', '57');

        $result = $this->import(ImportSource::ManaBox, implode("\n", [
            'Name,Set code,Collector number,Foil,Quantity,Condition,Language',
            'Arcane Signet,TMC,57,shiny,1,gem_mint,tlh',
            'Arcane Signet,TMC,57,foil,2,near_mint,de',
        ]));

        $this->assertSame(0, $result['skipped']);
        $this->assertSame([
            ['row' => 2, 'name' => 'Arcane Signet', 'field' => 'language', 'value' => 'tlh'],
            ['row' => 2, 'name' => 'Arcane Signet', 'field' => 'condition', 'value' => 'gem_mint'],
            ['row' => 2, 'name' => 'Arcane Signet', 'field' => 'finish', 'value' => 'shiny'],
        ], $result['adjusted_rows']);
        $this->assertStacks([
            [$signet->id, 1, 'en', null, Finish::Nonfoil],
            [$signet->id, 2, 'de', 'near_mint', Finish::Foil],
        ]);
    }

    #[Test]
    public function a_language_an_older_mapper_cannot_read_no_longer_skips_the_row(): void
    {
        $forest = $this->printing('tst', 'Forest', '1');

        $result = $this->import(ImportSource::Archidekt, implode("\n", [
            'Quantity,Name,Finish,Condition,Language,Edition Code,Collector Number',
            '1,Forest,Normal,NM,XX,tst,1',
            '2,Forest,Normal,NM,,tst,1',
        ]));

        $this->assertSame(0, $result['skipped']);
        $this->assertSame([['row' => 2, 'name' => 'Forest', 'field' => 'language', 'value' => 'XX']], $result['adjusted_rows']);
        $this->assertSame(3, (int) CardStack::query()->where('default_card_id', $forest->id)->where('language', 'en')->sum('amount'));
    }

    private function import(ImportSource $source, string $content): array
    {
        $this->assertSame($source, ImportSource::detect(ImportFile::headers($content)), 'the headers are recognised');
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, $content);

        return CsvImportService::import($this->user, $filename, $source, null);
    }

    /**
     * @param  list<array{0: string, 1: int, 2: string, 3: ?string, 4: Finish}>  $expected  printing, amount, language, condition, finish
     */
    private function assertStacks(array $expected): void
    {
        $actual = CardStack::query()->get()
            ->map(fn (CardStack $stack): array => [$stack->default_card_id, $stack->amount, $stack->language->value, $stack->condition?->value, $stack->finish])
            ->all();
        $key = fn (array $stack): string => implode('|', [$stack[0], $stack[1], $stack[2], $stack[3] ?? '', $stack[4]->value]);
        $expectedKeys = array_map($key, $expected);
        $actualKeys = array_map($key, $actual);
        sort($expectedKeys);
        sort($actualKeys);

        $this->assertSame($expectedKeys, $actualKeys);
    }

    private function printing(string $code, string $name, string $number, ?string $setName = null): DefaultCard
    {
        $set = Set::firstOrCreate(['code' => $code], [
            'id' => (string) Str::uuid(),
            'name' => $setName ?? strtoupper($code),
            'released_at' => '2020-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/'.$code,
            'path' => $code,
        ]);
        $oracle = OracleCard::query()->where('name', $name)->first() ?? OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => CardNameNormalizer::normalize($name),
            'collector_number' => $number,
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 0,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => CardNameNormalizer::normalize($name),
            'collector_number' => $number,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 7,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
