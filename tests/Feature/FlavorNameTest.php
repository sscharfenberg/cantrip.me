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
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Services\CardNameNormalizer;
use App\Services\DeckService;
use App\Services\ImportPrintings;
use App\Services\Scryfall\DefaultCardsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A printing's flavor name — the name printed on it beside the card's own,
 * "Mermaid's Pendant" on Secret Lair's Wedding Ring — names the card and that
 * printing: in the deck list import, the file imports, every search box, and
 * the payloads behind the card preview and the details modal.
 *
 * The fixture is chosen so the printing a flavor name names is never the one
 * cantrip.me would otherwise pick: Wedding Ring's newest printing is CMM's,
 * and the user's free copy is of that one too.
 */
class FlavorNameTest extends TestCase
{
    use RefreshDatabase;

    private OracleCard $ring;

    private DefaultCard $pendant;

    private DefaultCard $newestRing;

    private DefaultCard $sonya;

    private DefaultCard $dracula;

    protected function setUp(): void
    {
        parent::setUp();

        // The name ranking every card search shares orders by CHAR_LENGTH,
        // which Postgres has and SQLite lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('CHAR_LENGTH', fn ($value): int => mb_strlen((string) $value), 1);

        $sld = $this->set('sld', '2023-01-01');
        $trc = $this->set('trc', '2023-06-01');
        $vow = $this->set('vow', '2021-11-19');
        $cmm = $this->set('cmm', '2024-08-02');

        $this->ring = $this->oracle('Wedding Ring', 'Artifact');
        $this->pendant = $this->printing($this->ring, $sld, '2802', "Mermaid's Pendant");
        $this->newestRing = $this->printing($this->ring, $cmm, '400');

        $loran = $this->oracle('Loran of the Third Path', 'Legendary Creature — Human Artificer');
        $this->sonya = $this->printing($loran, $trc, '424', 'Sonya Gomez, Learning Together');
        $this->printing($loran, $cmm, '12');

        $edgar = $this->oracle("Edgar, Charmed Groom // Edgar Markov's Coffin", 'Legendary Creature — Vampire Noble // Legendary Artifact', [
            'Edgar, Charmed Groom', "Edgar Markov's Coffin",
        ]);
        $this->dracula = $this->printing($edgar, $vow, '341', 'Dracula the Voyager // Casket of Native Earth');

        // A card named like another printing's flavor name.
        $guide = $this->oracle('Goblin Guide', 'Creature — Goblin Scout');
        $this->printing($guide, $cmm, '200');
        $this->printing($this->ring, $sld, '9000', 'Goblin Guide');
    }

    // ── the deck list import ─────────────────────────────────────────────

    #[Test]
    public function the_moxfield_export_names_two_printings_by_their_flavor_names(): void
    {
        $lines = array_values(array_filter(
            file(base_path('tests/Fixtures/exports/moxfield/deck-queen-marchesa.txt'), FILE_IGNORE_NEW_LINES),
            fn (string $line): bool => str_contains($line, "Mermaid's Pendant") || str_contains($line, 'Sonya Gomez'),
        ));
        $this->assertCount(2, $lines);

        $resolved = $this->parse($this->user(), implode("\n", $lines))->json('lines');

        $this->assertSame([$this->pendant->id, $this->sonya->id], array_column(array_column($resolved, 'card'), 'default_card_id'));
        $this->assertSame([['flavor_name'], ['flavor_name']], array_column($resolved, 'notices'));
        $this->assertSame(['Wedding Ring', 'Loran of the Third Path'], array_column(array_column($resolved, 'card'), 'name'));
        $this->assertSame(["Mermaid's Pendant", 'Sonya Gomez, Learning Together'], array_column(array_column($resolved, 'card'), 'flavor_name'));
    }

    #[Test]
    public function a_flavor_name_alone_names_the_printing_that_carries_it(): void
    {
        $user = $this->user();
        // Quick Add's preference — the free copy — would pick CMM's printing.
        CardStack::create(['user_id' => $user->id, 'default_card_id' => $this->newestRing->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);

        $line = $this->parse($user, "1 Mermaid's Pendant")->json('lines.0');

        $this->assertSame('resolved', $line['status']);
        $this->assertSame($this->ring->id, $line['card']['oracle_card_id']);
        $this->assertSame($this->pendant->id, $line['card']['default_card_id']);
        $this->assertSame(['flavor_name'], $line['notices']);
    }

    #[Test]
    public function a_wrong_number_still_finds_the_printing_by_its_flavor_name(): void
    {
        $line = $this->parse($this->user(), "1 Mermaid's Pendant (SLD) 1")->json('lines.0');

        $this->assertSame($this->pendant->id, $line['card']['default_card_id']);
        $this->assertSame(['printing_not_found', 'flavor_name'], $line['notices']);
    }

    #[Test]
    public function a_double_faced_flavor_name_is_found_whole_and_by_its_front_face(): void
    {
        // Pasted apart: in one paste, the whole name would bring the printing
        // along for its front face.
        $user = $this->user();

        $this->assertSame($this->dracula->id, $this->parse($user, '1 Dracula the Voyager')->json('lines.0.card.default_card_id'));
        $this->assertSame($this->dracula->id, $this->parse($user, '1 Dracula the Voyager // Casket of Native Earth')->json('lines.0.card.default_card_id'));
    }

    #[Test]
    public function a_card_that_has_the_name_itself_wins_over_a_flavor_name(): void
    {
        $line = $this->parse($this->user(), '1 Goblin Guide')->json('lines.0');

        $this->assertSame('Goblin Guide', $line['card']['name']);
        $this->assertSame([], $line['notices']);
    }

    #[Test]
    public function the_cards_own_name_on_a_flavor_printing_needs_no_notice(): void
    {
        $line = $this->parse($this->user(), '1 Wedding Ring (SLD) 2802')->json('lines.0');

        $this->assertSame($this->pendant->id, $line['card']['default_card_id']);
        $this->assertSame([], $line['notices']);
    }

    #[Test]
    public function the_review_search_offers_the_printing_a_flavor_name_found(): void
    {
        $user = $this->user();

        $this->printing($this->ring, Set::query()->where('code', 'sld')->sole(), '9100', 'Wedding Ring of the Sea');

        $this->assertSame($this->pendant->id, $this->search($user, 'mermaid pendant')[0]['card']['default_card_id']);
        // Its own name explains the match: the usual printing, the newest.
        $this->assertSame($this->newestRing->id, $this->search($user, 'wedding ring')[0]['card']['default_card_id']);
    }

    // ── the file imports ─────────────────────────────────────────────────

    #[Test]
    public function an_import_row_finds_its_printing_by_the_flavor_name(): void
    {
        $bolt = $this->oracle('Lightning Bolt', 'Instant');
        $this->printing($bolt, Set::query()->where('code', 'sld')->sole(), '1');

        $this->assertSame([$this->pendant->id, $this->pendant->id, $this->pendant->id], ImportPrintings::resolve([
            $this->row('sld', '2802', "Mermaid's Pendant"),
            // The number names another card: the set's printing of that name.
            $this->row('sld', '1', "Mermaid's Pendant"),
            $this->row('sld', '', "Mermaid's Pendant"),
        ]));
    }

    #[Test]
    public function in_a_set_a_card_that_has_the_name_itself_wins_over_a_flavor_name(): void
    {
        // Numbered after the printing whose flavor name it is, which the
        // lowest number would otherwise pick.
        $guide = $this->printing(OracleCard::query()->where('name', 'Goblin Guide')->sole(), Set::query()->where('code', 'sld')->sole(), '9500');

        $flavored = DefaultCard::query()->where('collector_number', '9000')->sole();

        $this->assertSame([$guide->id, $flavored->id], ImportPrintings::resolve([
            $this->row('sld', '', 'Goblin Guide'),
            // Set and number name the printing whose flavor name it is.
            $this->row('sld', '9000', 'Goblin Guide'),
        ]));
    }

    // ── the search boxes ─────────────────────────────────────────────────

    #[Test]
    public function every_search_box_finds_a_card_by_a_printings_flavor_name(): void
    {
        $user = $this->user();
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Artifacts', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $this->actingAs($user);

        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode("mermaid's"))
            ->assertOk()->assertJsonPath('*.name', ['Wedding Ring']);
        $this->getJson("/api/decks/{$deck->id}/card-search/oracle?q=".urlencode('pendant'))
            ->assertOk()->assertJsonPath('0.name', 'Wedding Ring');
        $this->getJson('/api/cards/lookup?q='.urlencode('mermaids pendant'))
            ->assertOk()->assertJsonPath('cards.*.name', ['Wedding Ring']);
        $this->getJson('/api/commander?format=commander&rule0=1&q='.urlencode('sonya gomez'))
            ->assertOk()->assertJsonPath('*.name', ['Loran of the Third Path']);
        $this->getJson('/api/decks/import-list/search?format=legacy&q='.urlencode('pendant'))
            ->assertOk()->assertJsonPath('*.card.name', ['Wedding Ring']);
    }

    /**
     * Quick Add would add the newest printing or the one free in the
     * collection, and the lookup pictures the first: none of them the one
     * the flavor name found.
     */
    #[Test]
    public function the_boxes_that_show_one_printing_show_the_one_the_flavor_name_found(): void
    {
        $user = $this->user();
        $edgar = OracleCard::query()->where('name', 'like', 'Edgar%')->sole();
        $doubleFeature = $this->printing($edgar, $this->set('dbl', '2022-01-28'), '503');
        $regular = $this->printing($edgar, Set::query()->where('code', 'vow')->sole(), '236');
        // An older printing carrying the flavor name too, and a free copy of
        // neither the newest printing nor one carrying it.
        $this->printing($this->ring, $this->set('p30', '2021-01-01'), '7', "Mermaid's Pendant");
        $free = $this->printing($this->ring, $this->set('c19', '2019-08-23'), '60');
        CardStack::create(['user_id' => $user->id, 'default_card_id' => $free->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Artifacts', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $this->actingAs($user);

        // The flavor name comes along, so the row can say why the card is there.
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('dracula the voyager'))
            ->assertOk()
            ->assertJsonPath('0.default_card_id', $this->dracula->id)
            ->assertJsonPath('0.flavor_name', 'Dracula the Voyager // Casket of Native Earth');
        // The newest of the printings carrying it, over the free copy.
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode("mermaid's pendant"))
            ->assertOk()
            ->assertJsonPath('0.default_card_id', $this->pendant->id)
            ->assertJsonPath('0.flavor_name', "Mermaid's Pendant");
        $this->getJson("/api/decks/{$deck->id}/card-search/oracle?q=".urlencode('dracula'))
            ->assertOk()->assertJsonPath('0.printing.id', $this->dracula->id);
        $this->getJson('/api/cards/lookup?q='.urlencode('dracula'))
            ->assertOk()->assertJsonPath('cards.0.printing_id', $this->dracula->id);
        // Its first printing stored first, so the query meets it first.
        $ornithopter = $this->oracle('Ornithopter', 'Artifact Creature — Thopter');
        $this->printing($ornithopter, Set::query()->where('code', 'c19')->sole(), '61');
        $birdMachine = $this->printing($ornithopter, Set::query()->where('code', 'sld')->sole(), '9400', 'Bird Machine');
        $this->getJson('/api/cards/lookup?q='.urlencode('bird machine'))
            ->assertOk()->assertJsonPath('cards.0.printing_id', $birdMachine->id);

        // The card's own name: the usual printing, and no flavor name.
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('wedding ring'))
            ->assertOk()
            ->assertJsonPath('0.default_card_id', $free->id)
            ->assertJsonPath('0.flavor_name', null);
        $this->getJson('/api/cards/lookup?q='.urlencode('edgar charmed'))
            ->assertOk()->assertJsonPath('cards.0.printing_id', $regular->id);

        // Printing tokens that let no printing carrying it through: the usual
        // printing among those they let through, the free copy first.
        // Nor a flavor name the printing added does not carry.
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('dracula set:dbl'))
            ->assertOk()
            ->assertJsonPath('0.default_card_id', $doubleFeature->id)
            ->assertJsonPath('0.flavor_name', null);
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode("mermaid's pendant -set:sld -set:p30"))
            ->assertOk()
            ->assertJsonPath('0.default_card_id', $free->id)
            ->assertJsonPath('0.flavor_name', null);
    }

    /**
     * Sea Mermaid only holds the word, and is shorter, which would rank it
     * first; Wedding Ring's printing opens with it.
     */
    #[Test]
    public function a_flavor_name_the_query_opens_ranks_the_card_like_its_own_name(): void
    {
        $this->printing($this->oracle('Sea Mermaid', 'Creature — Merfolk'), Set::query()->where('code', 'cmm')->sole(), '300');
        $user = $this->user();
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Artifacts', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $this->actingAs($user);

        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('mermaid'))
            ->assertOk()->assertJsonPath('*.name', ['Wedding Ring', 'Sea Mermaid']);
        $this->getJson('/api/cards/lookup?q='.urlencode('mermaid'))
            ->assertOk()->assertJsonPath('cards.*.name', ['Wedding Ring', 'Sea Mermaid']);

        // A flavor name that is the whole query ranks like the card's own
        // name being it: ahead of a shorter card whose name only opens with
        // the query.
        $cmm = Set::query()->where('code', 'cmm')->sole();
        $this->printing($this->oracle('Moon Ring Bearer', 'Creature — Human'), $cmm, '310');
        $this->printing($this->oracle('Extraordinarily Long Card Name', 'Artifact'), $cmm, '320', 'Moon Ring');

        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('moon ring'))
            ->assertOk()->assertJsonPath('*.name', ['Extraordinarily Long Card Name', 'Moon Ring Bearer']);
        $this->getJson('/api/cards/lookup?q='.urlencode('moon ring'))
            ->assertOk()->assertJsonPath('cards.*.name', ['Extraordinarily Long Card Name', 'Moon Ring Bearer']);
    }

    #[Test]
    public function the_boxes_that_list_printings_put_the_one_the_flavor_name_found_first(): void
    {
        $user = $this->user();
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Artifacts', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        // Created last, so they would come last in an unranked list.
        $sld = Set::query()->where('code', 'sld')->sole();
        $mermaidQueen = $this->printing($this->ring, $sld, '9200', 'Mermaid Queen');
        $queenOfHearts = $this->printing($this->ring, $sld, '9300', 'Queen of Hearts');
        $this->actingAs($user);

        // A flavor name the query opens ranks like a name it opens; then a
        // printing whose flavor name holds the query at all, before the
        // card's other printings.
        $this->getJson("/api/decks/{$deck->id}/card-search/printings?q=".urlencode('queen'))
            ->assertOk()
            ->assertJsonCount(5)
            ->assertJsonPath('0.printing.id', $queenOfHearts->id)
            ->assertJsonPath('1.printing.id', $mermaidQueen->id);
        $this->getJson('/api/card-image?q='.urlencode('queen'))
            ->assertOk()
            ->assertJsonPath('results.0.id', $queenOfHearts->id)
            ->assertJsonPath('results.1.id', $mermaidQueen->id);
    }

    #[Test]
    public function the_collection_table_finds_the_stack_of_the_printing_by_its_flavor_name(): void
    {
        $user = $this->user();
        $pendantStack = CardStack::create(['user_id' => $user->id, 'default_card_id' => $this->pendant->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);
        CardStack::create(['user_id' => $user->id, 'default_card_id' => $this->newestRing->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);

        $this->actingAs($user)->get('/collection?search='.urlencode('pendant'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.total', 1)
                ->where('table.rows.0.id', $pendantStack->id)
                ->where('table.rows.0.flavor_name', "Mermaid's Pendant")
            );

        $box = Container::create(['user_id' => $user->id, 'name' => 'Binder', 'type' => 'binder', 'sort_order' => 1]);
        CardStack::query()->update(['container_id' => $box->id]);
        $this->actingAs($user)->get("/containers/{$box->id}?search=".urlencode('pendant'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.total', 1)
                ->where('table.rows.0.id', $pendantStack->id)
                ->where('table.rows.0.flavor_name', "Mermaid's Pendant")
            );
    }

    // ── the card data import ─────────────────────────────────────────────

    #[Test]
    public function the_card_import_keeps_each_printings_flavor_name(): void
    {
        Http::preventStrayRequests();
        $setId = Set::query()->where('code', 'sld')->sole()->id;
        $card = fn (string $number, array $fields): array => [
            'id' => (string) Str::uuid(),
            'name' => 'Blightsteel Colossus',
            'collector_number' => $number,
            'lang' => 'en',
            'layout' => 'normal',
            'finishes' => ['nonfoil'],
            'games' => ['paper'],
            'prices' => [],
            'digital' => false,
            'rarity' => 'mythic',
            'set_id' => $setId,
            'set' => 'sld',
            'image_uris' => [],
            ...$fields,
        ];
        $printings = [
            $card('1', ['flavor_name' => "Mermaid's Pendant"]),
            // A reversible card names each face; one without names it by the card's.
            $card('2', ['layout' => 'reversible_card', 'card_faces' => [
                ['name' => 'Kardur, Doomscourge', 'flavor_name' => 'Chucky'],
                ['name' => 'Kardur, Doomscourge'],
            ]]),
            $card('3', ['card_faces' => [['name' => 'Wedding Ring'], ['name' => 'Wedding Ring']]]),
            $card('4', ['flavor_name' => '  ']),
        ];
        DefaultCard::query()->delete();

        $file = tempnam(sys_get_temp_dir(), 'bulk');
        file_put_contents($file, implode("\n", array_map(fn (array $row): string => json_encode($row), $printings))."\n");
        try {
            (new ReflectionMethod(DefaultCardsService::class, 'traverseJson'))->invoke(new DefaultCardsService, $file);
        } finally {
            unlink($file);
        }

        $this->assertSame([
            '1' => ["Mermaid's Pendant", 'mermaids pendant'],
            '2' => ['Chucky // Kardur, Doomscourge', 'chucky kardur doomscourge'],
            '3' => [null, null],
            '4' => [null, null],
        ], DefaultCard::query()->orderBy('collector_number')->get()
            ->mapWithKeys(fn (DefaultCard $printing): array => [$printing->collector_number => [$printing->flavor_name, $printing->searchable_flavor_name]])
            ->all());
    }

    // ── the command zone ─────────────────────────────────────────────────

    #[Test]
    public function the_command_zone_pickers_offer_the_printing_a_flavor_name_found(): void
    {
        $ajani = $this->oracle('Ajani, Mentor of Heroes', 'Legendary Planeswalker — Ajani');
        $ajani->faces()->update(['loyalty' => '4']);
        $kitten = $this->printing($ajani, Set::query()->where('code', 'sld')->sole(), '9600', 'Kitten Mentor');
        $this->printing($ajani, Set::query()->where('code', 'cmm')->sole(), '600');
        // A second printing of the set carrying it, stored after the first: a
        // tie of release dates goes to the greater id, as Quick Add breaks it.
        $twin = $this->printing(
            OracleCard::query()->findOrFail($this->sonya->oracle_id),
            Set::query()->where('code', 'trc')->sole(),
            '229',
            'Sonya Gomez, Learning Together',
            'ffffffff-ffff-4fff-bfff-ffffffffffff',
        );
        $user = $this->user();
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Artifacts', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $this->actingAs($user);

        $this->getJson('/api/commander?format=commander&rule0=1&q='.urlencode('sonya gomez'))
            ->assertOk()
            ->assertJsonPath('0.printing_id', $twin->id)
            ->assertJsonPath('0.flavor_name', 'Sonya Gomez, Learning Together');
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('sonya gomez'))
            ->assertOk()->assertJsonPath('0.default_card_id', $twin->id);
        $this->getJson('/api/oathbreaker?format=oathbreaker&type=planeswalker&rule0=1&q='.urlencode('kitten mentor'))
            ->assertOk()
            ->assertJsonPath('0.printing_id', $kitten->id)
            ->assertJsonPath('0.flavor_name', 'Kitten Mentor');
        // Its own name: no printing of its own, the newest as always.
        $this->getJson('/api/commander?format=commander&rule0=1&q='.urlencode('loran'))
            ->assertOk()
            ->assertJsonPath('0.printing_id', null)
            ->assertJsonPath('0.flavor_name', null);
    }

    #[Test]
    public function a_command_zone_card_takes_the_printing_it_was_picked_with(): void
    {
        $user = $this->user();
        $loran = $this->sonya->oracle_id;
        $edgar = $this->dracula->oracle_id;
        // Newer than the printing whose flavor name it is.
        $this->printing(OracleCard::query()->findOrFail($edgar), $this->set('dbl', '2022-01-28'), '503');
        $commanderRow = fn (Deck $deck): DeckCard => $deck->deckCards()->where('role', 'commander')->sole();

        // The create form.
        $this->actingAs($user)->post('/decks/add', [
            'format' => CardFormat::Commander->value,
            'deck_name' => 'Artificers',
            'commander_id' => $loran,
            'command_zone_printings' => [$loran => $this->sonya->id],
        ])->assertRedirect();
        $deck = Deck::query()->where('name', 'Artificers')->sole();
        $this->assertSame($this->sonya->id, $commanderRow($deck)->default_card_id);

        // The deck page's "Change commander".
        $this->actingAs($user)->patchJson("/api/decks/{$deck->id}/commander", [
            'commander_id' => $edgar,
            'command_zone_printings' => [$edgar => $this->dracula->id],
        ])->assertNoContent();
        $this->assertSame($this->dracula->id, $commanderRow($deck)->default_card_id);

        // The edit form.
        $this->actingAs($user)->patch("/decks/{$deck->id}", [
            'deck_name' => 'Artificers',
            'deck_visibility' => 'private',
            'commander_id' => $loran,
            'command_zone_printings' => [$loran => $this->sonya->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->sonya->id, $commanderRow($deck)->default_card_id);

        // A card that stays keeps its row, and so its printing.
        $newestLoran = DefaultCard::query()->where('oracle_id', $loran)->where('collector_number', '12')->value('id');
        $this->actingAs($user)->patchJson("/api/decks/{$deck->id}/commander", [
            'commander_id' => $loran,
            'command_zone_printings' => [$loran => $newestLoran],
        ])->assertNoContent();
        $this->assertSame($this->sonya->id, $commanderRow($deck)->default_card_id);

        // A printing of another card, or of a card the command zone does not hold.
        $this->actingAs($user)->patchJson("/api/decks/{$deck->id}/commander", [
            'commander_id' => $edgar,
            'command_zone_printings' => [$edgar => $this->pendant->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(["command_zone_printings.{$edgar}"]);
        $this->actingAs($user)->patchJson("/api/decks/{$deck->id}/commander", [
            'commander_id' => $edgar,
            'command_zone_printings' => [$this->ring->id => $this->pendant->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(["command_zone_printings.{$this->ring->id}"]);

        // Called without the request's check: a printing of another card is
        // not taken.
        DeckService::setCommandZone($deck, $edgar, null, null, printings: [$edgar => $this->pendant->id]);
        $this->assertNotSame($this->pendant->id, $commanderRow($deck)->default_card_id);
    }

    // ── what the previews show ───────────────────────────────────────────

    #[Test]
    public function the_details_modal_the_deck_page_and_its_printing_switch_carry_the_flavor_name(): void
    {
        $user = $this->user();
        $this->actingAs($user)->getJson("/cards/{$this->pendant->id}/preview")
            ->assertOk()
            ->assertJsonPath('flavor_name', "Mermaid's Pendant");
        $this->actingAs($user)->getJson("/cards/{$this->newestRing->id}/preview")
            ->assertOk()
            ->assertJsonPath('flavor_name', null);

        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Artifacts', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Built->value, 'collection_mode' => 'A']);
        $deckCard = DeckCard::create(['deck_id' => $deck->id, 'oracle_card_id' => $this->ring->id, 'default_card_id' => $this->pendant->id, 'zone' => DeckZone::Main->value, 'quantity' => 1]);

        $this->actingAs($user)->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('cards.0.default_card.flavor_name', "Mermaid's Pendant"));

        $printings = collect($this->actingAs($user)->getJson("/api/decks/{$deck->id}/cards/{$deckCard->id}/printings")->assertOk()->json())
            ->pluck('flavor_name', 'id');
        $this->assertSame("Mermaid's Pendant", $printings[$this->pendant->id]);
        $this->assertNull($printings[$this->newestRing->id]);
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    private function user(): User
    {
        return User::factory()->create(['collection_integration_enabled' => true]);
    }

    private function set(string $code, string $releasedAt): Set
    {
        return Set::create([
            'id' => (string) Str::uuid(),
            'code' => $code,
            'name' => 'Set '.strtoupper($code),
            'released_at' => $releasedAt,
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set/'.$code,
            'path' => $code,
        ]);
    }

    /**
     * @param  list<string>  $faceNames  one per face, front first; the card's name when empty
     */
    private function oracle(string $name, string $typeLine, array $faceNames = []): OracleCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => CardNameNormalizer::normalize($name),
            'collector_number' => '1',
            'layout' => $faceNames === [] ? 'normal' : 'transform',
            'lang' => 'en',
            'cmc' => 2,
            'color_identity' => '',
            'type_line' => $typeLine,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        $types = explode(' // ', $typeLine);
        foreach ($faceNames === [] ? [$name] : $faceNames as $index => $faceName) {
            OracleCardFace::create([
                'id' => (string) Str::uuid(),
                'oracle_card_id' => $oracle->id,
                'face_index' => $index,
                'name' => $faceName,
                'type_line' => $types[$index] ?? $typeLine,
            ]);
        }
        foreach (CardFormat::cases() as $format) {
            OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => $format->value, 'legality' => 'legal']);
        }

        return $oracle;
    }

    private function printing(OracleCard $oracle, Set $set, string $number, ?string $flavorName = null, ?string $id = null): DefaultCard
    {
        return DefaultCard::create([
            'id' => $id ?? (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'flavor_name' => $flavorName,
            'searchable_flavor_name' => $flavorName === null ? null : CardNameNormalizer::normalize($flavorName),
            'collector_number' => $number,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
            'card_image_0' => "/img/{$set->code}-{$number}.jpg",
        ]);
    }

    private function parse(User $user, string $text): TestResponse
    {
        return $this->actingAs($user)
            ->postJson('/api/decks/import-list/parse', ['format' => CardFormat::Legacy->value, 'text' => $text])
            ->assertOk();
    }

    /** The review page's replacement search. */
    private function search(User $user, string $query): array
    {
        return $this->actingAs($user)
            ->getJson('/api/decks/import-list/search?format=legacy&q='.rawurlencode($query))
            ->assertOk()
            ->json();
    }

    /**
     * @return array{scryfall_id: null, set_code: string, collector_number: string, name: string}
     */
    private function row(string $set, string $number, string $name): array
    {
        return ['scryfall_id' => null, 'set_code' => $set, 'collector_number' => $number, 'name' => $name];
    }
}
