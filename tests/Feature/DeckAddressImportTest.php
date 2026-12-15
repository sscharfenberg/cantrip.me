<?php

namespace Tests\Feature;

use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\CardNameNormalizer;
use App\Services\DeckList\DeckListParser;
use App\Services\DeckSites\DeckSiteReader;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The deck import loads a public deck from its address on a deck-building
 * site (`POST /decks/import/address`): the site's own export, replayed here
 * from the real answers in `tests/Fixtures/exports/<site>/address-*`, stored
 * as the deck list it amounts to and answered like an upload.
 */
class DeckAddressImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tmp');
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
    }

    private function load(string $address, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->postJson('/decks/import/address', ['address' => $address]);
    }

    private static function fixture(string $file): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/exports/'.$file));
    }

    /**
     * Each site's real answer for one public deck: the deck's address, the
     * export requested, the answer, the deck's name and format, how many
     * cards land in each zone and the list's first lines.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: ?string, 4: ?string, 5: array<string, int>, 6: string}>
     */
    public static function sites(): array
    {
        return [
            'Archidekt' => [
                'https://archidekt.com/decks/10355212/shrines', 'https://archidekt.com/api/decks/10355212/', 'archidekt/address-10355212.json',
                'Shrines!!!', 'commander', ['command' => 1, 'main' => 99],
                "Commander\n1 Go-Shintai of Life's Origin\nDeck\n1 Enlightened Tutor [Tutor]\n",
            ],
            'ManaBox' => [
                'https://manabox.app/decks/AaDTsTg_dBOJlG2DjzHZMA', 'https://cloud.manabox.app/decks/AaDTsTg_dBOJlG2DjzHZMA', 'manabox/address-AaDTsTg_dBOJlG2DjzHZMA.json',
                'Everyone Swings', 'commander', ['command' => 1, 'main' => 99],
                "Commander\n1 Alexios, Deimos of Kosmos\nDeck\n1 Abstergo Entertainment\n",
            ],
            'Scryfall' => [
                'https://scryfall.com/@someone/decks/15f569b0-65ef-4cef-a59f-1955476a6bbc', 'https://api.scryfall.com/decks/15f569b0-65ef-4cef-a59f-1955476a6bbc/export/json', 'scryfall/address-15f569b0-65ef-4cef-a59f-1955476a6bbc.json',
                'Summons & Rooms & Surveil, Oh My!', 'commander', ['command' => 1, 'main' => 99],
                "Commander\n1 Aminatou, Veil Piercer\nDeck\n1 Case of the Shifting Visage\n",
            ],
            'MTGGoldfish' => [
                'https://www.mtggoldfish.com/deck/8072824#paper', 'https://www.mtggoldfish.com/deck/download/8072824', 'mtggoldfish/address-8072824.txt',
                null, 'commander', ['main' => 100, 'side' => 10],
                "1 Assassin's Trophy\r\n1 Astral Cornucopia\r\n",
            ],
            'MTGTop8, Duel Commander' => [
                'https://www.mtgtop8.com/event?e=77777&d=920194&f=EDH', 'https://www.mtgtop8.com/mtgo?d=920194', 'mtgtop8/address-920194.txt',
                null, 'duel', ['main' => 99, 'command' => 1],
                "1 Abrupt Decay\r\n1 Abundant Countryside\r\n",
            ],
            'Deckbox' => [
                'https://deckbox.org/sets/2945535', 'https://deckbox.org/sets/2945535/export', 'deckbox/address-2945535.html',
                null, 'commander', ['main' => 100, 'side' => 1],
                "1 Ancient Den\n1 Battlefield Forge\n",
            ],
        ];
    }

    /**
     * @param  array<string, int>  $zones
     */
    #[Test]
    #[DataProvider('sites')]
    public function a_public_deck_loads_from_its_address_as_a_deck_list(string $address, string $endpoint, string $file, ?string $name, ?string $format, array $zones, string $opening): void
    {
        Http::fake([$endpoint => Http::response(self::fixture($file))]);

        $response = $this->load($address)->assertOk();

        $site = explode('/', $file)[0];
        $this->assertSame(
            ['kind' => 'list', 'source' => null, 'format' => $format, 'app' => null, 'hint' => null, 'site' => str_replace('-', '', $site), 'name' => $name],
            array_diff_key($response->json(), ['filename' => true]),
        );
        $list = (string) Storage::disk('tmp')->get($response->json('filename'));
        $this->assertStringStartsWith($opening, $list);
        $counted = [];
        foreach (DeckListParser::parse($list)['lines'] as $line) {
            $counted[$line['zone']] = ($counted[$line['zone']] ?? 0) + $line['quantity'];
        }
        $this->assertSame($zones, $counted);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $endpoint
            && $request->method() === 'GET'
            && $request->header('User-Agent') === [config('cantrip.deck_sites.user_agent')]
            && $request->header('Accept') === [str_ends_with($file, '.json') ? 'application/json' : '*/*']);
    }

    #[Test]
    public function the_loaded_deck_goes_on_through_the_list_imports_check(): void
    {
        Http::fake(['https://archidekt.com/api/decks/10355212/' => Http::response(self::fixture('archidekt/address-10355212.json'))]);
        $filename = $this->load('archidekt.com/decks/10355212')->assertOk()->json('filename');

        $this->actingAs($this->user)
            ->postJson('/api/decks/import-list/parse', ['format' => 'commander', 'filename' => $filename])
            ->assertOk()
            ->assertJsonPath('lines.0.name', "Go-Shintai of Life's Origin")
            ->assertJsonPath('sections.0.label', 'Commander');
    }

    #[Test]
    public function a_card_keeps_the_printing_and_finish_the_site_gave_it_and_the_deck_its_format(): void
    {
        $this->printing('9f868023-6035-403d-ba91-7a4840c6c392', 'dsc', 'Aminatou, Veil Piercer', '1');
        $deck = json_decode(self::fixture('scryfall/address-15f569b0-65ef-4cef-a59f-1955476a6bbc.json'), true);
        $deck['entries']['commanders'][0]['finish'] = 'foil';
        $deck['format'] = 'brawl';
        $deck['entries']['sideboard'] = [['count' => 2, 'finish' => 'etched', 'card_digest' => ['id' => (string) Str::uuid(), 'name' => 'Sol Ring', 'set' => 'c21', 'collector_number' => '263']]];
        Http::fake(['https://api.scryfall.com/*' => Http::response($deck)]);

        $response = $this->load('https://scryfall.com/@x/decks/15f569b0-65ef-4cef-a59f-1955476a6bbc')->assertOk();

        $this->assertSame('brawl', $response->json('format'));
        $list = (string) Storage::disk('tmp')->get($response->json('filename'));
        $this->assertStringStartsWith("Commander\n1 Aminatou, Veil Piercer (DSC) 1 *F*\nDeck\n", $list);
        $this->assertStringEndsWith("Sideboard\n2 Sol Ring *E*\n", $list);
    }

    #[Test]
    public function archidekt_places_cards_by_their_categories(): void
    {
        Http::fake(['https://archidekt.com/*' => Http::response([
            'name' => 'Lurrus',
            'private' => false,
            'categories' => [
                ['name' => 'Commander', 'includedInDeck' => true, 'isPremier' => true],
                ['name' => 'Tokens', 'includedInDeck' => true, 'isPremier' => false],
                ['name' => 'Ramp', 'includedInDeck' => true, 'isPremier' => false],
                ['name' => 'Sideboard', 'includedInDeck' => false, 'isPremier' => false],
                ['name' => 'Considering', 'includedInDeck' => false, 'isPremier' => false],
                ['name' => 'Token', 'includedInDeck' => false, 'isPremier' => false],
                ['name' => 'Wishlist', 'includedInDeck' => false, 'isPremier' => false],
                ['name' => 'Sideboard, Hate', 'includedInDeck' => true, 'isPremier' => false],
                ['name' => 'Maybe, Later', 'includedInDeck' => false, 'isPremier' => false],
                ['name' => 'Sideboard,', 'includedInDeck' => true, 'isPremier' => false],
            ],
            'cards' => [
                $this->archidektCard('Kenrith, the Returned King', ['Commander'], 'Etched'),
                $this->archidektCard('Lurrus of the Dream-Den', ['Companion'], 'Normal', companion: true),
                $this->archidektCard('Raise the Alarm', ['Tokens']),
                $this->archidektCard('Sol Ring', ['Ramp', 'Tokens'], 'Foil'),
                $this->archidektCard('Pyroblast', ['Sideboard']),
                $this->archidektCard('Llanowar Elves', ['Considering']),
                $this->archidektCard('Treasure', ['Token'], quantity: 3),
                $this->archidektCard('The One Ring', ['Wishlist'], quantity: 2),
                $this->archidektCard('Taken Out', ['Ramp'], deleted: true),
                $this->archidektCard('Red Elemental Blast', ['Sideboard, Hate']),
                $this->archidektCard('Shatter', ['Maybe, Later']),
                $this->archidektCard('Hydroblast', ['Sideboard,']),
            ],
        ])]);

        $response = $this->load('https://archidekt.com/decks/1')->assertOk();

        $list = (string) Storage::disk('tmp')->get($response->json('filename'));
        $this->assertSame(
            "Commander\n1 Kenrith, the Returned King *E*\nCompanion\n1 Lurrus of the Dream-Den\nDeck\n1 Raise the Alarm\n1 Sol Ring [Ramp] *F*\n1 Pyroblast [Sideboard{noDeck}]\n1 Llanowar Elves [Considering{noDeck}]\n3 Treasure [Token{noDeck}]\n2 The One Ring [Wishlist{noDeck}]\n1 Red Elemental Blast [Sideboard Hate]\n1 Shatter [Maybe Later{noDeck}]\n1 Hydroblast\n",
            $list,
        );
        $parsed = DeckListParser::parse($list);
        $read = array_filter($parsed['lines'], fn (array $line): bool => ($line['skip'] ?? null) === null);
        $this->assertSame(
            ['Kenrith, the Returned King' => 'command', 'Lurrus of the Dream-Den' => 'companion', 'Raise the Alarm' => 'main', 'Sol Ring' => 'main', 'Pyroblast' => 'side', 'Llanowar Elves' => 'maybe', 'Red Elemental Blast' => 'main', 'Hydroblast' => 'main'],
            array_column($read, 'zone', 'name'),
        );
        $this->assertSame('Sideboard Hate', array_column($read, 'category', 'name')['Red Elemental Blast']);
        $this->assertSame(['tokens' => 3, 'dropped' => 3], ['tokens' => $parsed['tokens'], 'dropped' => $parsed['dropped']]);
        $this->assertSame('Lurrus', $response->json('name'));
    }

    #[Test]
    public function manabox_places_cards_by_their_board(): void
    {
        $card = fn (string $name, int $board, int $variant = 0): array => ['name' => $name, 'quantity' => 1, 'boardCategory' => $board, 'variant' => $variant];
        Http::fake(['https://cloud.manabox.app/*' => Http::response(['name' => 'Boards', 'cards' => [
            $card('Atraxa, Praetors\' Voice', 2, 2),
            $card('Sol Ring', 0, 1),
            $card('Pyroblast', 1),
            $card('Llanowar Elves', 3),
        ]])]);

        $response = $this->load('https://manabox.app/decks/AaDTsTg_dBOJlG2DjzHZMA')->assertOk();

        $this->assertSame(
            "Commander\n1 Atraxa, Praetors' Voice *E*\nDeck\n1 Sol Ring *F*\nSideboard\n1 Pyroblast\nMaybeboard\n1 Llanowar Elves\n",
            Storage::disk('tmp')->get($response->json('filename')),
        );
    }

    #[Test]
    public function an_address_the_import_does_not_read_is_refused_before_any_request(): void
    {
        $this->load('https://example.org/decks/1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address' => __('decks.import.address.unknown_site', ['sites' => 'Archidekt, Deckbox, ManaBox, MTGGoldfish, MTGTop8, Scryfall'])]);
        $this->load('https://moxfield.com/decks/a1B2c3')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address' => __('decks.import.address.site_refuses_moxfield')]);
        $this->load('https://tappedout.net/mtg-decks/x/')
            ->assertJsonValidationErrors(['address' => __('decks.import.address.site_refuses', ['site' => 'TappedOut'])]);
        $this->load('https://archidekt.com/search/decks')
            ->assertJsonValidationErrors(['address' => __('decks.import.address.not_a_deck', ['site' => 'Archidekt'])]);
        $this->load('')->assertJsonValidationErrors('address');
        $this->load(str_repeat('a', 2049))->assertJsonValidationErrors('address');

        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('tmp')->allFiles());
    }

    /**
     * @return array<string, array{0: PsrResponse|string, 1: string}>
     */
    public static function failures(): array
    {
        return [
            'not found' => [new PsrResponse(404), 'not_public'],
            'forbidden' => [new PsrResponse(403, [], '{"detail":"private"}'), 'not_public'],
            'Cloudflare in the way' => [new PsrResponse(403, ['cf-mitigated' => 'challenge'], '<html>Just a moment…</html>'), 'no_answer'],
            'a server error' => [new PsrResponse(502), 'no_answer'],
            'a redirect, not followed' => [new PsrResponse(302, ['Location' => 'https://example.org/decks/1']), 'no_answer'],
            'no JSON' => [new PsrResponse(200, [], '<html>maintenance</html>'), 'unreadable'],
            'JSON without cards' => [new PsrResponse(200, [], '{"name":"Empty","cards":[]}'), 'unreadable'],
            'a private deck' => [new PsrResponse(200, [], '{"name":"Mine","private":true,"cards":[]}'), 'not_public'],
            'binary' => [new PsrResponse(200, [], "\x89PNG\0\0"), 'unreadable'],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_site_that_does_not_answer_with_a_public_deck_is_named_in_the_refusal(PsrResponse $answer, string $reason): void
    {
        Http::fake(['https://archidekt.com/*' => fn () => Create::promiseFor($answer)]);

        $this->load('https://archidekt.com/decks/1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address' => __("decks.import.address.{$reason}", ['site' => 'Archidekt'])]);
        Http::assertSentCount(1);
        $this->assertSame([], Storage::disk('tmp')->allFiles());
    }

    #[Test]
    public function a_site_out_of_reach_is_named_in_the_refusal(): void
    {
        Http::fake(['https://www.mtggoldfish.com/*' => fn () => throw new ConnectionException('timed out')]);

        $this->load('https://www.mtggoldfish.com/deck/1')
            ->assertJsonValidationErrors(['address' => __('decks.import.address.no_answer', ['site' => 'MTGGoldfish'])]);
    }

    #[Test]
    public function an_answer_larger_than_any_deck_is_not_read_to_its_end(): void
    {
        Http::fake(['https://www.mtggoldfish.com/*' => Http::response(str_repeat("1 Sol Ring\n", (int) ceil((DeckSiteReader::MAX_BYTES + 1) / 11)))]);

        $this->load('https://www.mtggoldfish.com/deck/1')
            ->assertJsonValidationErrors(['address' => __('decks.import.address.too_large', ['site' => 'MTGGoldfish'])]);
    }

    #[Test]
    public function a_deck_is_held_to_the_list_imports_limits(): void
    {
        Http::fake(['https://www.mtggoldfish.com/*' => Http::response(implode("\n", array_fill(0, 501, '1 Sol Ring')))]);

        $this->load('https://www.mtggoldfish.com/deck/1')->assertUnprocessable()->assertJsonValidationErrors('address');
        $this->assertSame([], Storage::disk('tmp')->allFiles());
    }

    #[Test]
    public function a_text_without_a_card_is_refused(): void
    {
        Http::fake(['https://deckbox.org/*' => Http::response("<html><head><title>1 Sol Ring</title></head><body>\n    <p><strong>Sideboard:</strong></p>\n</body></html>")]);

        $this->load('https://deckbox.org/sets/1')
            ->assertJsonValidationErrors(['address' => __('decks.import.address.unreadable', ['site' => 'Deckbox'])]);
    }

    #[Test]
    public function only_a_signed_in_user_loads_a_deck_and_each_only_so_often(): void
    {
        $this->postJson('/decks/import/address', ['address' => 'https://archidekt.com/decks/1'])->assertUnauthorized();

        Http::fake(['https://archidekt.com/*' => fn () => Http::response(self::fixture('archidekt/address-10355212.json'))]);
        for ($load = 0; $load < 10; $load++) {
            $this->load('https://archidekt.com/decks/1')->assertOk();
        }
        $this->load('https://archidekt.com/decks/1')->assertTooManyRequests();
        $this->load('https://archidekt.com/decks/1', User::factory()->create())->assertOk();
    }

    /**
     * @param  list<string>  $categories
     * @return array<string, mixed>
     */
    private function archidektCard(string $name, array $categories, string $modifier = 'Normal', bool $companion = false, bool $deleted = false, int $quantity = 1): array
    {
        return [
            'quantity' => $quantity,
            'categories' => $categories,
            'modifier' => $modifier,
            'companion' => $companion,
            'deletedAt' => $deleted ? '2026-12-01T00:00:00Z' : null,
            'card' => ['uid' => (string) Str::uuid(), 'collectorNumber' => '1', 'edition' => ['editioncode' => 'xyz'], 'oracleCard' => ['name' => $name]],
        ];
    }

    private function printing(string $id, string $code, string $name, string $number): DefaultCard
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'code' => $code,
            'name' => strtoupper($code),
            'released_at' => '2024-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/'.$code,
            'path' => $code,
        ]);
        $oracle = OracleCard::create([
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
            'id' => $id,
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
