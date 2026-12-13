<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The upload step of both imports: what it accepts, and what it recognises
 * the file as — the source, and for decks the kind (a CSV table or a deck
 * list for the review) and the format the file suggests.
 */
class ImportUploadTest extends TestCase
{
    use RefreshDatabase;

    private const SCRYFALL_ID = '0b3e1c55-31f2-4d1f-9b9e-8f1a2a1a6c11';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tmp');
    }

    private function upload(string $url, string $name, string $content, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? User::factory()->create())
            ->postJson($url, ['file' => UploadedFile::fake()->createWithContent($name, $content)]);
    }

    // ── collection ───────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function collectionFiles(): array
    {
        return [
            'cantrip.me' => [
                "Scryfall ID,Count,Name,Edition,Collector Number,Language,Foil,Condition,Container ID,Proxy\n".self::SCRYFALL_ID.",1,Forest,tst,1,en,nonfoil,,,false\n",
                'cantrip',
            ],
            'Moxfield, without the Scryfall ID cantrip.me adds' => [
                "Count,Tradelist Count,Name,Edition,Condition,Language,Foil,Tags,Last Modified,Collector Number,Alter,Proxy,Purchase Price\n1,0,Forest,tst,Near Mint,English,,,2024-01-01,1,False,False,\n",
                'moxfield',
            ],
            'Archidekt, semicolon-separated' => [
                "Quantity;Name;Finish;Condition;Language;Edition Code;Collector Number\n1;Forest;Normal;NM;English;tst;1\n",
                'archidekt',
            ],
            'ManaBox' => [
                "Binder Name,Binder Type,Name,Set code,Set name,Collector number,Foil,Rarity,Quantity,ManaBox ID,Scryfall ID,Purchase price,Misprint,Altered,Signed,Condition,Language,Proxy,Purchase price currency,Added\r\ntest,binder,Forest,TST,Test,1,normal,common,1,1,".self::SCRYFALL_ID.',0.10,false,false,false,near_mint,en,false,EUR,2026-12-13T06:06:19.056Z',
                'manabox',
            ],
            'Delver Lens, tab-separated' => [
                "QuantityX\tName\tEdition\tCollector's number\tIs Commander?\tCondition\tFoil\tScryfall ID\n1x\tForest\tTest\t1\t\tNear Mint\t\t".self::SCRYFALL_ID."\n",
                'delverlens',
            ],
            'Dragon Shield, below its sep line' => [
                "\"sep=,\"\r\nFolder Name,Quantity,Trade Quantity,Card Name,Set Code,Set Name,Card Number,Condition,Printing,Language,Price Bought,Date Bought,LOW,MID,MARKET\r\nTV Wall,1,0,Forest,TST,Test,1,NearMint,Normal,English,0.00,2025-06-14,0.1,0.1,0.1\r\n",
                'dragonshield',
            ],
            'Deckbox' => [
                "Count,Tradelist Count,Name,Edition,Edition Code,Card Number,Condition,Language,Foil,Signed,Artist Proof,Altered Art,Misprint,Printing Id,Printing Note,Tags,My Price\n1,1,Forest,Test,tst,1,Near Mint,English,,,,,,1,,\"\",$0.00\n",
                'deckbox',
            ],
            'a table of unknown columns' => [
                "Card,Amount,Set\nForest,1,tst\n",
                null,
            ],
        ];
    }

    #[Test]
    #[DataProvider('collectionFiles')]
    public function a_collection_upload_names_the_source_its_headers_fit(string $content, ?string $source): void
    {
        $response = $this->upload('/collection/import/upload', 'export.csv', $content)->assertOk();

        $this->assertSame($source, $response->json('source'));
        Storage::disk('tmp')->assertExists($response->json('filename'));
    }

    #[Test]
    public function a_collection_upload_may_be_a_txt_file(): void
    {
        $this->upload('/collection/import/upload', 'export.txt', "Count,Name,Edition,Condition,Language,Foil,Collector Number\n1,Forest,tst,,English,,1\n")
            ->assertOk()
            ->assertJson(['source' => 'moxfield']);
    }

    #[Test]
    public function a_collection_upload_refuses_a_deck_list_and_binary_files(): void
    {
        $this->upload('/collection/import/upload', 'deck.txt', "4 Lightning Bolt\n20 Mountain\n")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
        $this->upload('/collection/import/upload', 'image.csv', "PNG\0\0binary")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
        $this->assertSame([], Storage::disk('tmp')->allFiles());
    }

    #[Test]
    public function uploads_need_a_signed_in_user(): void
    {
        $file = UploadedFile::fake()->createWithContent('export.csv', "A,B\n1,2\n");

        $this->postJson('/collection/import/upload', ['file' => $file])->assertUnauthorized();
        $this->postJson('/decks/import/upload', ['file' => $file])->assertUnauthorized();
    }

    #[Test]
    public function an_upload_over_the_size_limit_is_refused(): void
    {
        config(['cantrip.csv_upload.max_bytes' => 1024]);

        $this->upload('/decks/import/upload', 'big.csv', "A,B\n".str_repeat("1,2\n", 600))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }

    // ── decks ────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null, 3: string|null}>
     */
    public static function deckFiles(): array
    {
        $id = self::SCRYFALL_ID;
        $cantrip = "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner\n";
        $archidekt = "Quantity,Name,Edition Code,Collector Number,Category,Scryfall ID\n";

        return [
            'cantrip.me with a commander' => [
                $cantrip."commander,,{$id},Atraxa,tst,1,1,command,,\ncard,,{$id},Sol Ring,tst,2,1,main,,\n",
                'csv', 'cantrip', 'commander',
            ],
            'cantrip.me with a signature spell' => [
                $cantrip."commander,,{$id},Wrenn,tst,1,1,command,,\nsignature_spell,,{$id},Bolt,tst,3,1,command,,\n",
                'csv', 'cantrip', 'oathbreaker',
            ],
            'cantrip.me without a command zone' => [
                $cantrip."card,,{$id},Sol Ring,tst,2,4,main,,\n",
                'csv', 'cantrip', null,
            ],
            'Archidekt with a Commander category' => [
                $archidekt."1,Atraxa,tst,1,Commander,{$id}\n1,Sol Ring,tst,2,Artifact,{$id}\n",
                'csv', 'archidekt', 'commander',
            ],
            'Archidekt without one' => [
                $archidekt."4,Lightning Bolt,tst,3,Instant,{$id}\n",
                'csv', 'archidekt', null,
            ],
            'a deck list with a commander section' => [
                "// COMMANDER\n1 Atraxa, Praetors' Voice (C16) 28\n\n1 Sol Ring (C21) 263\n",
                'list', null, 'commander',
            ],
            'a deck list without one' => [
                "4 Lightning Bolt\n4x Counterspell\n\nSideboard\nSB: 2 Duress\n",
                'list', null, null,
            ],
            'an Oathbreaker list' => [
                "Oathbreaker\n1 Wrenn and Six\n\nSignature Spell\n1 Crop Rotation\n\nDeck\n58 Forest\n",
                'list', null, 'oathbreaker',
            ],
            'a list of names without quantities' => [
                "Sol Ring\nCommand Tower\nArcane Signet\n",
                'list', null, null,
            ],
            'a list of names holding commas' => [
                "1 Atraxa, Praetors' Voice\n1 Kozilek, Butcher of Truth\n1 Ulamog, the Infinite Gyre\n",
                'list', null, null,
            ],
            'a table of unknown columns' => [
                "Card,Amount\nSol Ring,1\nForest,10\n",
                'csv', null, null,
            ],
        ];
    }

    #[Test]
    #[DataProvider('deckFiles')]
    public function a_deck_upload_names_its_kind_source_and_suggested_format(string $content, string $kind, ?string $source, ?string $format): void
    {
        $response = $this->upload('/decks/import/upload', 'deck.txt', $content)->assertOk();

        $this->assertSame(
            ['kind' => $kind, 'source' => $source, 'format' => $format],
            ['kind' => $response->json('kind'), 'source' => $response->json('source'), 'format' => $response->json('format')],
        );
        Storage::disk('tmp')->assertExists($response->json('filename'));
    }

    #[Test]
    public function a_deck_upload_refuses_what_holds_no_card(): void
    {
        $this->upload('/decks/import/upload', 'notes.txt', "Deck\n=====\n\n// nothing here yet\n")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => __('validation.custom.file.not_importable')]);
        $this->upload('/decks/import/upload', 'image.csv', "PNG\0\0binary")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
        $this->assertSame([], Storage::disk('tmp')->allFiles());
    }

    #[Test]
    public function a_deck_list_upload_is_held_to_the_list_import_limits(): void
    {
        $this->upload('/decks/import/upload', 'deck.txt', implode("\n", array_fill(0, 501, '1 Sol Ring')))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->upload('/decks/import/upload', 'deck.txt', implode("\n\n", array_fill(0, 500, '1 Sol Ring')))
            ->assertOk()
            ->assertJson(['kind' => 'list']);
    }
}
