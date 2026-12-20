<?php

namespace Tests\Feature\PublicApi;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\DeckState;
use App\Enums\Finish;
use App\Http\Controllers\Api\PublicStatsController;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The statistics API (`GET /api/v1/stats/account`, `GET /api/v1/stats/site`, docs/api.md): the
 * numbers the decks and collection pages show for the token's own account, and those the welcome
 * page shows for everyone — uncollapsed, worth in the token owner's currency.
 */
class PublicStatsApiTest extends TestCase
{
    use MakesApiTokens;
    use RefreshDatabase;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['currency' => 'usd']);
        $this->other = User::factory()->create(['currency' => 'eur']);

        $binder = $this->container($this->user, 'binder');
        $this->stack($this->user, $binder, 'Sol Ring', 'cmd', amount: 2, priceUsd: 3.5, priceEur: 3.0);
        $this->stack($this->user, $binder, 'Forest', 'one', amount: 20, priceUsd: 0.1, priceEur: 0.1);
        $this->stack($this->other, $this->container($this->other, 'box'), 'Black Lotus', 'lea', amount: 1, priceUsd: 20000, priceEur: 18000);

        $private = $this->deck($this->user, CardFormat::Modern, ContainerVisibility::Private, DeckState::Built, 'UR');
        $this->deckCard($private, 'Lightning Bolt', 'Instant', 4);
        $this->deckCard($private, 'Snapcaster Mage', 'Creature — Human Wizard', 2);
        $this->deck($this->user, CardFormat::Commander, ContainerVisibility::Public, DeckState::Planned, 'WUBG');
        $this->deck($this->other, CardFormat::Legacy, ContainerVisibility::Public, DeckState::Archived, 'B');

        $this->withToken($this->apiToken($this->user));
    }

    #[Test]
    public function an_account_reads_its_own_statistics(): void
    {
        $this->getJson('/api/v1/stats/account')
            ->assertOk()
            ->assertExactJson(['data' => [
                'currency' => 'usd',
                'decks' => [
                    'total' => 2,
                    'worth' => ['total' => 0, 'average' => 0, 'median' => 0],
                    'formats' => ['commander' => 1, 'modern' => 1],
                    'states' => ['planned' => 1, 'built' => 1, 'archived' => 0],
                    'colors' => ['W' => 1, 'U' => 2, 'B' => 1, 'R' => 1, 'G' => 1],
                    'card_types' => ['Instant' => 4, 'Creature' => 2, 'Artifact' => 0, 'Battle' => 0, 'Enchantment' => 0, 'Land' => 0, 'Planeswalker' => 0, 'Sorcery' => 0],
                ],
                'collection' => [
                    'cards' => 22,
                    'unique_cards' => 2,
                    'containers' => 1,
                    'worth' => 9.0,
                    'container_types' => ['binder' => 1],
                    'rarities' => ['common' => 22, 'uncommon' => 0, 'rare' => 0, 'mythic' => 0],
                    'top_sets' => [
                        ['code' => 'one', 'name' => 'Test Set ONE', 'cards' => 20],
                        ['code' => 'cmd', 'name' => 'Test Set CMD', 'cards' => 2],
                    ],
                    'most_valuable_card' => ['name' => 'Sol Ring', 'price' => 3.5, 'printings_owned' => 1],
                    'most_owned_card' => ['name' => 'Sol Ring', 'copies' => 2, 'printings_owned' => 1],
                ],
            ]]);
    }

    /** Every deck and collection together, as the welcome page counts them, in the owner's currency. */
    #[Test]
    public function the_site_statistics_count_every_account(): void
    {
        $this->getJson('/api/v1/stats/site')
            ->assertOk()
            ->assertJsonPath('data.currency', 'usd')
            ->assertJsonPath('data.decks.total', 3)
            ->assertJsonPath('data.decks.formats', ['commander' => 1, 'legacy' => 1, 'modern' => 1])
            ->assertJsonPath('data.decks.states', ['planned' => 1, 'built' => 1, 'archived' => 1])
            ->assertJsonMissingPath('data.decks.card_types')
            ->assertJsonPath('data.collection.cards', 23)
            ->assertJsonPath('data.collection.containers', 2)
            ->assertJsonPath('data.collection.worth', 20009)
            ->assertJsonPath('data.collection.most_valuable_card', ['name' => 'Black Lotus', 'price' => 20000, 'printings_owned' => 1]);

        $this->withToken($this->apiToken($this->other))->getJson('/api/v1/stats/site')
            ->assertJsonPath('data.currency', 'eur')
            ->assertJsonPath('data.collection.worth', 18008);
    }

    /**
     * The site's figures are kept for everyone of a currency, so no account's claims shape them:
     * every deck is priced by its plan, whoever asks first. The account's own figure prices its
     * claimed copies by their stacks, as its decks page does — here a proxy, worth nothing.
     */
    #[Test]
    public function the_site_statistics_count_nobodys_claims(): void
    {
        $deck = $this->deck($this->user, CardFormat::Modern, ContainerVisibility::Private, DeckState::Built, 'R');
        $printing = $this->printing('Lightning Bolt', 'lea', priceUsd: 2.5, priceEur: 2.0);
        $row = DeckCard::create(['deck_id' => $deck->id, 'oracle_card_id' => $printing->oracle_id, 'default_card_id' => $printing->id, 'zone' => 'main', 'quantity' => 1]);
        $proxy = CardStack::create([
            'user_id' => $this->user->id,
            'default_card_id' => $printing->id,
            'amount' => 1,
            'finish' => Finish::Nonfoil->value,
            'language' => 'en',
            'proxy' => true,
        ]);
        $row->cardStacks()->attach($proxy->id);

        $this->getJson('/api/v1/stats/account')->assertJsonPath('data.decks.worth.total', 0);
        $this->getJson('/api/v1/stats/site')->assertJsonPath('data.decks.worth.total', 2.5);
    }

    /** Kept a while per currency, as the welcome page keeps its own. */
    #[Test]
    public function the_site_statistics_are_kept_a_while(): void
    {
        $this->getJson('/api/v1/stats/site')->assertJsonPath('data.decks.total', 3);
        $this->deck($this->other, CardFormat::Pauper, ContainerVisibility::Private, DeckState::Built, null);

        $this->getJson('/api/v1/stats/site')->assertJsonPath('data.decks.total', 3);
        $this->travel(PublicStatsController::SITE_CACHE_SECONDS + 1)->seconds();
        $this->getJson('/api/v1/stats/site')->assertJsonPath('data.decks.total', 4);
    }

    /** Every format with its own count: none is folded into an "other" slice, as the pages' donuts fold them. */
    #[Test]
    public function no_format_is_folded_into_other(): void
    {
        $formats = array_slice(CardFormat::cases(), 0, 12);
        foreach ($formats as $format) {
            $this->deck($this->user, $format, ContainerVisibility::Private, DeckState::Planned, null);
        }

        $answer = $this->getJson('/api/v1/stats/account')->assertOk()->json('data.decks.formats');

        $this->assertArrayNotHasKey('other', $answer);
        $this->assertGreaterThanOrEqual(12, count($answer));
        $this->assertSame(array_sum($answer), $this->getJson('/api/v1/stats/account')->json('data.decks.total'));
    }

    /** Never a deck's name or id, private or public — nor anything another account owns. */
    #[Test]
    public function the_account_statistics_name_no_deck_and_nobody_else(): void
    {
        $body = (string) $this->getJson('/api/v1/stats/account')->getContent();

        foreach (Deck::query()->pluck('id') as $id) {
            $this->assertStringNotContainsString((string) $id, $body);
        }
        $this->assertStringNotContainsString('Black Lotus', $body);
        $this->assertStringNotContainsString($this->user->id, $body);
    }

    /**
     * docs/api.md documents every field the API sends, and no other.
     */
    #[Test]
    public function the_documentation_lists_every_field_sent(): void
    {
        $docs = (string) file_get_contents(base_path('docs/api.md'));
        $documented = function (string $heading) use ($docs): array {
            $section = Str::of($docs)->after("### {$heading}")->before("\n#")->toString();
            preg_match_all('/^\| `([a-z_.]+)` \|/m', $section, $matches);

            return $matches[1];
        };
        $data = $this->getJson('/api/v1/stats/account')->assertOk()->json('data');

        $this->assertSame(array_keys($data), $documented('Statistics fields'));
        $this->assertSame(array_keys($data['decks']), $documented('Deck statistics'));
        $this->assertSame(array_keys($data['collection']), $documented('Collection statistics'));
    }

    private function container(User $user, string $type): Container
    {
        return Container::create(['user_id' => $user->id, 'name' => ucfirst($type), 'type' => $type, 'visibility' => ContainerVisibility::Private->value, 'sort_order' => 1]);
    }

    private function deck(User $user, CardFormat $format, ContainerVisibility $visibility, DeckState $state, ?string $colors): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => 'Deck '.Str::random(6),
            'format' => $format->value,
            'visibility' => $visibility->value,
            'state' => $state->value,
            'colors' => $colors,
        ]);
    }

    private function deckCard(Deck $deck, string $name, string $typeLine, int $quantity): void
    {
        $printing = $this->printing($name, 'tst', typeLine: $typeLine);
        DeckCard::create(['deck_id' => $deck->id, 'oracle_card_id' => $printing->oracle_id, 'default_card_id' => $printing->id, 'zone' => 'main', 'quantity' => $quantity]);
    }

    private function stack(User $user, Container $container, string $name, string $setCode, int $amount, float $priceUsd, float $priceEur): void
    {
        $printing = $this->printing($name, $setCode, priceUsd: $priceUsd, priceEur: $priceEur);
        CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'container_id' => $container->id,
            'amount' => $amount,
            'finish' => Finish::Nonfoil->value,
            'language' => 'en',
        ]);
    }

    private function printing(string $name, string $setCode, string $typeLine = 'Artifact', ?float $priceUsd = null, ?float $priceEur = null): DefaultCard
    {
        $oracle = OracleCard::create([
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
        OracleCardFace::create(['oracle_card_id' => $oracle->id, 'face_index' => 0, 'name' => $name, 'type_line' => $typeLine]);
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
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => Finish::Nonfoil->value,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
            'price_usd' => $priceUsd,
            'price_eur' => $priceEur,
        ]);
    }
}
