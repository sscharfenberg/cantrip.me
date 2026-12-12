<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Models\CardStack;
use App\Models\Deck;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Services\CardSearchFilters;
use App\Services\CardSearchParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The card tokens of the search boxes (`t:`, `o:`, `mv`, `r:`, `c:`, `id:`
 * and their negations), first as SQL on a fixture of six cards, then through
 * each box's endpoint. Accent folding and the trigram indexes are Postgres
 * matters, tested in `tests/Postgres/FoldedSearchTest`.
 */
class CardSearchTokensTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, DefaultCard> The newest printing of each fixture card, by name. */
    private array $printings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->card('Goblin Guide', 'Creature — Goblin Scout', 1, 'R', [['R', "Haste\nWhenever Goblin Guide attacks, defending player reveals the top card of their library."]], ['rare', 'uncommon']);
        $this->card('Counterspell', 'Instant', 2, 'U', [['U', 'Counter target spell.']], ['common', 'uncommon']);
        $this->card('Sol Ring', 'Artifact', 1, null, [[null, '{T}: Add {C}{C}.']], ['uncommon']);
        $this->card('Niv-Mizzet, Parun', 'Legendary Creature — Dragon Wizard', 6, 'UR', [['UR', "Flying\nWhenever you draw a card, Niv-Mizzet, Parun deals 1 damage to any target."]], ['rare']);
        $this->card('Delver of Secrets // Insectile Aberration', 'Creature — Human Wizard // Creature — Human Insect', 1, 'U', [['U', 'At the beginning of your upkeep, look at the top card of your library.'], ['U', 'Flying']], ['common']);
        $this->card('Boros Charm', 'Instant', 2, 'RW', [['RW', 'Choose one — Boros Charm deals 4 damage to target player or planeswalker; or permanents you control gain indestructible until end of turn; or target creature gains double strike until end of turn.']], ['uncommon']);
    }

    // ── the SQL behind each token ────────────────────────────────────────

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function queries(): array
    {
        return [
            'type' => ['t:creature', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide', 'Niv-Mizzet, Parun']],
            'two types combine' => ['t:legendary t:creature', ['Niv-Mizzet, Parun']],
            'either face\'s type' => ['t:insect', ['Delver of Secrets // Insectile Aberration']],
            'not a type' => ['-t:creature', ['Boros Charm', 'Counterspell', 'Sol Ring']],
            'rules text' => ['o:flying', ['Delver of Secrets // Insectile Aberration', 'Niv-Mizzet, Parun']],
            'quoted rules text' => ['o:"draw a card"', ['Niv-Mizzet, Parun']],
            'rules text, any case' => ['o:HASTE', ['Goblin Guide']],
            'wildcards are literal' => ['o:"%"', []],
            'not in the rules text, on any face' => ['-o:damage -o:flying', ['Counterspell', 'Goblin Guide', 'Sol Ring']],
            'mana value' => ['mv=1', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide', 'Sol Ring']],
            'mana value at most' => ['mv<=2 -mv:1', ['Boros Charm', 'Counterspell']],
            'mana value above' => ['cmc>2', ['Niv-Mizzet, Parun']],
            'mana value is not' => ['mv!=1', ['Boros Charm', 'Counterspell', 'Niv-Mizzet, Parun']],
            'any printing at a rarity' => ['r:uncommon', ['Boros Charm', 'Counterspell', 'Goblin Guide', 'Sol Ring']],
            'any printing above common' => ['r>c t:instant', ['Boros Charm', 'Counterspell']],
            'a printing not at a rarity' => ['-r:common', ['Boros Charm', 'Counterspell', 'Goblin Guide', 'Niv-Mizzet, Parun', 'Sol Ring']],
            'a printing at none of the rarities' => ['r!=common r!=uncommon', ['Goblin Guide', 'Niv-Mizzet, Parun']],
            'a printing with another collector number' => ['-cn:1', ['Counterspell', 'Goblin Guide']],
            'colour' => ['c:r', ['Boros Charm', 'Goblin Guide', 'Niv-Mizzet, Parun']],
            'exact colours' => ['c=r', ['Goblin Guide']],
            'at most these colours' => ['c<=ur', ['Counterspell', 'Delver of Secrets // Insectile Aberration', 'Goblin Guide', 'Niv-Mizzet, Parun', 'Sol Ring']],
            'fewer colours' => ['c<ur', ['Counterspell', 'Delver of Secrets // Insectile Aberration', 'Goblin Guide', 'Sol Ring']],
            'more colours' => ['c>r', ['Boros Charm', 'Niv-Mizzet, Parun']],
            'not exactly' => ['c!=u -c:c', ['Boros Charm', 'Goblin Guide', 'Niv-Mizzet, Parun']],
            'colourless' => ['c:c', ['Sol Ring']],
            'coloured' => ['c!=c t:artifact', []],
            'more than colourless' => ['c>c mv=1', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide']],
            'at least colourless' => ['c>=c t:instant', ['Boros Charm', 'Counterspell']],
            'at most colourless' => ['c<=c', ['Sol Ring']],
            'fewer than colourless' => ['c<c', []],
            'multicoloured' => ['c:m', ['Boros Charm', 'Niv-Mizzet, Parun']],
            'fewer than multicoloured' => ['c<m t:creature', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide']],
            'not exactly multicoloured' => ['c!=m t:creature', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide']],
            'identity of fewer than two colours' => ['id<m t:creature', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide']],
            'not multicoloured' => ['-c:m mv=1', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide', 'Sol Ring']],
            'identity fits' => ['id:izzet', ['Counterspell', 'Delver of Secrets // Insectile Aberration', 'Goblin Guide', 'Niv-Mizzet, Parun', 'Sol Ring']],
            'identity exactly' => ['id=rw', ['Boros Charm']],
            'colourless identity' => ['id:c', ['Sol Ring']],
            'not of an identity' => ['-id:u', ['Boros Charm', 'Goblin Guide', 'Niv-Mizzet, Parun']],
        ];
    }

    #[Test]
    #[DataProvider('queries')]
    public function the_tokens_find_the_cards_they_describe(string $query, array $expected): void
    {
        $oracles = OracleCard::query();
        CardSearchFilters::apply($oracles, CardSearchParser::parse($query)['filters'], 'oracle_cards.id');

        $this->assertSame($expected, $oracles->orderBy('name')->pluck('name')->all());
    }

    /**
     * Valki is black, Tibalt red: neither face is multicoloured, the card
     * is — its colours are those of all its faces together.
     */
    #[Test]
    public function a_card_takes_the_colours_of_all_its_faces(): void
    {
        $this->card('Valki, God of Lies // Tibalt, Cosmic Impostor', 'Legendary Creature — God // Legendary Planeswalker — Tibalt', 2, 'BR', [['B', 'When Valki enters, each opponent reveals their hand.'], ['R', 'As Tibalt enters, you get an emblem.']], ['mythic']);
        $find = function (string $query): array {
            $oracles = OracleCard::query();
            CardSearchFilters::apply($oracles, CardSearchParser::parse($query)['filters'], 'oracle_cards.id');

            return $oracles->orderBy('name')->pluck('name')->all();
        };

        $this->assertSame(['Valki, God of Lies // Tibalt, Cosmic Impostor'], $find('c=br'));
        $this->assertSame(['Boros Charm', 'Niv-Mizzet, Parun', 'Valki, God of Lies // Tibalt, Cosmic Impostor'], $find('c:m'));
        $this->assertSame([], $find('c<=b mv=2'));
    }

    /**
     * Fire // Ice keeps its colours on the card, its halves have none: they
     * come from the halves' costs. A devoid card has a coloured cost and
     * no colour, double-faced or not.
     */
    #[Test]
    public function a_split_card_takes_its_colours_from_its_halves_costs(): void
    {
        $this->card('Fire // Ice', 'Instant // Instant', 4, 'UR', [[null, 'Fire deals 2 damage divided as you choose.', '{1}{R}'], [null, 'Tap target permanent.', '{1}{U}']], ['uncommon'], 'split');
        $this->card('Inverter of Truth', 'Creature — Eldrazi', 4, 'B', [[null, 'Devoid', '{2}{B}{B}']], ['mythic']);
        $this->card('Drowner of Truth // Drowned Jungle', 'Creature — Eldrazi // Land', 6, 'GU', [[null, 'Devoid', '{5}{G/U}'], [null, '{T}: Add {G} or {U}.', '']], ['uncommon'], 'modal_dfc');
        $find = function (string $query): array {
            $oracles = OracleCard::query();
            CardSearchFilters::apply($oracles, CardSearchParser::parse($query)['filters'], 'oracle_cards.id');

            return $oracles->orderBy('name')->pluck('name')->all();
        };

        $this->assertSame(['Fire // Ice', 'Niv-Mizzet, Parun'], $find('c=ur'));
        $this->assertSame(['Fire // Ice'], $find('c:m mv=4'));
        $this->assertSame(['Drowner of Truth // Drowned Jungle', 'Inverter of Truth', 'Sol Ring'], $find('c:c'));
    }

    #[Test]
    public function a_printing_is_held_to_the_printing_tokens_itself(): void
    {
        $setOf = fn (string $name, string $rarity): string => $this->printingAt($name, $rarity)->set->code;
        $printings = DB::table('default_cards');
        CardSearchFilters::apply($printings, CardSearchParser::parse('r:uncommon t:creature')['filters'], 'default_cards.oracle_id', 'default_cards');
        $applied = DB::table('default_cards');
        CardSearchFilters::applyPrinting($applied, CardSearchParser::parse('-r:rare o:haste')['filters'], 'default_cards');
        $outsideTheSet = DB::table('default_cards');
        CardSearchFilters::applyPrinting($outsideTheSet, CardSearchParser::parse('-set:'.$setOf('Counterspell', 'common').' -cn:2')['filters'], 'default_cards');

        $this->assertSame([['Goblin Guide', 'uncommon']], $printings->get(['name', 'rarity'])->map(fn ($row) => [$row->name, $row->rarity])->all());
        $this->assertSame(6, $applied->count(), 'applyPrinting applies only the printing tokens: 8 printings, 2 of them rare');
        $this->assertSame(5, $outsideTheSet->count(), '8 printings, one in the set, two numbered 2');
    }

    #[Test]
    public function a_card_is_kept_by_a_printing_outside_a_negated_set(): void
    {
        $oracles = OracleCard::query();
        CardSearchFilters::apply($oracles, CardSearchParser::parse('-set:'.$this->printings['Sol Ring']->set->code.' mv=1')['filters'], 'oracle_cards.id');
        $counterspell = OracleCard::query();
        CardSearchFilters::apply($counterspell, CardSearchParser::parse('-set:'.$this->printings['Counterspell']->set->code.' t:instant')['filters'], 'oracle_cards.id');

        $this->assertSame(['Delver of Secrets // Insectile Aberration', 'Goblin Guide'], $oracles->orderBy('name')->pluck('name')->all(), 'Sol Ring has no printing elsewhere');
        $this->assertSame(['Boros Charm', 'Counterspell'], $counterspell->orderBy('name')->pluck('name')->all(), 'Counterspell has one elsewhere');
    }

    // ── every search box ─────────────────────────────────────────────────

    #[Test]
    public function the_deck_searches_take_tokens_alone(): void
    {
        $user = User::factory()->create();
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Izzet', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $this->actingAs($user);

        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('t:creature mv<=1'))
            ->assertOk()
            ->assertJsonPath('*.name', ['Delver of Secrets // Insectile Aberration', 'Goblin Guide']);
        $this->getJson("/api/decks/{$deck->id}/card-search/oracle?q=".urlencode('o:flying'))
            ->assertOk()
            ->assertJsonPath('*.name', ['Delver of Secrets // Insectile Aberration', 'Niv-Mizzet, Parun']);
        $this->getJson("/api/decks/{$deck->id}/card-search/printings?q=".urlencode('t:goblin r:uncommon'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Goblin Guide')
            ->assertJsonPath('0.printing.id', $this->printingAt('Goblin Guide', 'uncommon')->id);
        $this->getJson("/api/decks/{$deck->id}/card-search/printings?q=".urlencode('o:counter -r:common'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.printing.id', $this->printingAt('Counterspell', 'uncommon')->id);
    }

    /**
     * Goblin Guide's rare printing is the newest and the user's free copy;
     * its uncommon one the first. A box that picks a card shows or adds one
     * of the printings the tokens let through, whichever it would prefer.
     */
    #[Test]
    public function the_card_boxes_show_and_add_a_printing_the_tokens_let_through(): void
    {
        $user = User::factory()->create(['collection_integration_enabled' => true]);
        $rare = $this->printingAt('Goblin Guide', 'rare');
        $uncommon = $this->printingAt('Goblin Guide', 'uncommon');
        CardStack::create(['user_id' => $user->id, 'default_card_id' => $rare->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Burn', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $this->actingAs($user);

        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('t:goblin'))
            ->assertJsonPath('0.default_card_id', $rare->id);
        $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode('t:goblin r:uncommon'))
            ->assertJsonPath('0.default_card_id', $uncommon->id);
        $this->getJson("/api/decks/{$deck->id}/card-search/oracle?q=".urlencode('t:goblin -set:'.$rare->set->code))
            ->assertJsonPath('0.printing.id', $uncommon->id);
        $this->getJson('/api/cards/lookup?q='.urlencode('t:goblin'))
            ->assertJsonPath('cards.0.printing_id', $uncommon->id);
        $this->getJson('/api/cards/lookup?q='.urlencode('t:goblin r:rare'))
            ->assertJsonPath('cards.0.printing_id', $rare->id);
    }

    #[Test]
    public function one_printing_has_to_match_every_printing_token(): void
    {
        $user = User::factory()->create();
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Burn', 'format' => CardFormat::Legacy->value, 'state' => DeckState::Planned->value, 'collection_mode' => 'A']);
        $rareSet = $this->printingAt('Goblin Guide', 'rare')->set->code;
        $this->actingAs($user);

        foreach (["set:{$rareSet} r:uncommon" => [], "set:{$rareSet} r:rare" => ['Goblin Guide'], "set:{$rareSet} cn:2" => []] as $query => $expected) {
            $this->getJson('/api/cards/lookup?q='.urlencode($query))->assertJsonPath('cards.*.name', $expected);
            $this->getJson("/api/decks/{$deck->id}/oracle-cards?q=".urlencode($query))->assertJsonPath('*.name', $expected);
        }
    }

    #[Test]
    public function the_collection_table_holds_each_stack_to_its_own_printing(): void
    {
        $user = User::factory()->create();
        foreach (['rare', 'uncommon'] as $rarity) {
            CardStack::create(['user_id' => $user->id, 'default_card_id' => $this->printingAt('Goblin Guide', $rarity)->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);
        }
        CardStack::create(['user_id' => $user->id, 'default_card_id' => $this->printings['Counterspell']->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);

        $this->actingAs($user)->get('/collection?search='.urlencode('r:rare'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.total', 1)
                ->where('table.rows.0.name', 'Goblin Guide')
            );
        $this->actingAs($user)->get('/collection?search='.urlencode('-c:r'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.total', 1)
                ->where('table.rows.0.name', 'Counterspell')
            );
    }

    #[Test]
    public function the_guest_lookup_and_the_printing_searches_take_tokens(): void
    {
        $this->getJson('/api/cards/lookup?q='.urlencode('id:c'))
            ->assertOk()
            ->assertJsonPath('cards.*.name', ['Sol Ring']);

        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/card-image?q='.urlencode('c:m r:rare'))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('results.0.name', 'Niv-Mizzet, Parun');
        $this->actingAs($user)->getJson('/api/card-image?q='.urlencode('counterspell -r:common -set:'.$this->printingAt('Counterspell', 'common')->set->code))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('results.0.id', $this->printingAt('Counterspell', 'uncommon')->id);
    }

    #[Test]
    public function the_command_zone_picker_takes_tokens(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/commander?format=commander&rule0=1&q='.urlencode('t:legendary c:u'))
            ->assertOk()
            ->assertJsonPath('*.name', ['Niv-Mizzet, Parun']);
    }

    #[Test]
    public function the_list_import_line_search_takes_tokens(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/decks/import-list/search?format=legacy&q='.urlencode('t:instant c:w'))
            ->assertOk()
            ->assertJsonPath('*.card.name', ['Boros Charm']);
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    /**
     * @param  list<array{0: string|null, 1: string, 2?: string}>  $faces  colours, rules text and mana cost of each face
     * @param  list<string>  $rarities  one printing at each, the first the newest
     */
    private function card(string $name, string $typeLine, float $manaValue, ?string $identity, array $faces, array $rarities, ?string $layout = null): void
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => Str::lower($name),
            'collector_number' => '1',
            'layout' => $layout ?? (count($faces) > 1 ? 'transform' : 'normal'),
            'lang' => 'en',
            'cmc' => $manaValue,
            'color_identity' => $identity,
            'type_line' => $typeLine,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        $faceTypes = explode(' // ', $typeLine);
        foreach ($faces as $i => $face) {
            [$colors, $text] = $face;
            OracleCardFace::create([
                'id' => (string) Str::uuid(),
                'oracle_card_id' => $oracle->id,
                'face_index' => $i,
                'name' => explode(' // ', $name)[$i] ?? $name,
                'type_line' => $faceTypes[$i] ?? $typeLine,
                'oracle_text' => $text,
                'colors' => $colors,
                'mana_cost' => $face[2] ?? null,
            ]);
        }
        foreach (CardFormat::cases() as $format) {
            OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => $format->value, 'legality' => 'legal']);
        }
        foreach ($rarities as $i => $rarity) {
            $set = Set::create([
                'id' => (string) Str::uuid(),
                'name' => 'Set '.Str::random(6),
                'code' => Str::lower(Str::random(4)),
                'released_at' => now()->subYears($i)->toDateString(),
                'card_count' => 1,
                'set_type' => 'expansion',
                'scryfall_uri' => 'https://example.com/set',
                'path' => 'tst',
            ]);
            $printing = DefaultCard::create([
                'id' => (string) Str::uuid(),
                'name' => $name,
                'searchable_name' => Str::lower($name),
                'collector_number' => (string) ($i + 1),
                'layout' => 'normal',
                'lang' => 'en',
                'finishes' => 1,
                'games' => 1,
                'rarity' => $rarity,
                'set_id' => $set->id,
                'oracle_id' => $oracle->id,
                'card_image_0' => 'image.jpg',
            ]);
            $this->printings[$name] ??= $printing;
        }
    }

    private function printingAt(string $name, string $rarity): DefaultCard
    {
        return DefaultCard::query()->where('name', $name)->where('rarity', $rarity)->sole();
    }
}
