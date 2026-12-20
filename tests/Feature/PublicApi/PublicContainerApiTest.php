<?php

namespace Tests\Feature\PublicApi;

use App\Enums\CardCondition;
use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\Finish;
use App\Http\Controllers\Api\PublicContainerController;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public container API (`GET /api/v1/containers/{id}`, docs/api.md): a public container and
 * its cards, a page at a time, the same for every token, and nothing about its owner, their decks
 * or what the cards are worth. Every request sends a token of an account that is not the
 * container's owner unless a test says otherwise.
 */
class PublicContainerApiTest extends TestCase
{
    use MakesApiTokens;
    use RefreshDatabase;

    private User $owner;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'binderowner', 'email' => 'owner@example.com']);
        $this->container = Container::create([
            'user_id' => $this->owner->id,
            'name' => 'Trade binder',
            'description' => 'Everything here is for trade.',
            'type' => 'binder',
            'visibility' => ContainerVisibility::Public->value,
            'sort_order' => 1,
        ]);
        $this->travel(5)->minutes();

        $this->withToken($this->apiToken());
    }

    private function url(?Container $container = null, string $query = ''): string
    {
        return '/api/v1/containers/'.($container ?? $this->container)->id.$query;
    }

    #[Test]
    public function a_token_reads_a_public_container_and_its_cards(): void
    {
        $forest = $this->stack('Forest', 'one', '276', amount: 30);
        $sol = $this->stack('Sol Ring', 'cmd', '263', finish: Finish::Foil, language: 'de', condition: CardCondition::LightPlayed);
        $bolt = $this->stack('Lightning Bolt', 'lea', '161', proxy: true);

        $this->getJson($this->url())
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'data' => [
                    'id' => $this->container->id,
                    'name' => 'Trade binder',
                    'type' => 'binder',
                    'custom_type' => null,
                    'description' => 'Everything here is for trade.',
                    'url' => url('/containers/'.$this->container->id),
                    'updated_at' => $bolt->fresh()?->updated_at?->toIso8601ZuluString(),
                    'card_count' => 32,
                    'cards' => [
                        $this->card($forest, 'Forest', 'one', '276', quantity: 30),
                        $this->card($bolt, 'Lightning Bolt', 'lea', '161', proxy: true),
                        $this->card($sol, 'Sol Ring', 'cmd', '263', finish: 'foil', language: 'de', condition: 'light_played'),
                    ],
                ],
                'meta' => ['page' => 1, 'per_page' => PublicContainerController::PER_PAGE, 'total' => 3, 'last_page' => 1],
            ]);
    }

    /** Pages hold `per_page` card stacks in a fixed order; a page past the last is empty, not an error. */
    #[Test]
    public function the_cards_come_a_page_at_a_time(): void
    {
        foreach (['Ancestral Recall', 'Black Lotus', 'Counterspell', 'Dark Ritual', 'Elvish Mystic'] as $i => $name) {
            $this->stack($name, 'lea', (string) ($i + 1));
        }

        $this->getJson($this->url(query: '?per_page=2&page=2'))
            ->assertOk()
            ->assertJsonPath('data.cards.*.name', ['Counterspell', 'Dark Ritual'])
            ->assertJsonPath('data.card_count', 5)
            ->assertJsonPath('meta', ['page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3]);
        $this->getJson($this->url(query: '?per_page=2&page=3'))->assertJsonPath('data.cards.*.name', ['Elvish Mystic']);
        $this->getJson($this->url(query: '?per_page=2&page=4'))->assertOk()->assertJsonPath('data.cards', []);
    }

    #[Test]
    public function a_page_or_page_size_out_of_range_answers_422_with_its_reason(): void
    {
        foreach (['0', '-1', '1.5', 'two', '01', '1234567'] as $page) {
            $this->getJson($this->url(query: '?page='.$page))
                ->assertStatus(422)
                ->assertExactJson(['message' => PublicContainerController::BAD_PAGE]);
        }
        $this->getJson($this->url(query: '?page[]=1'))->assertStatus(422);
        foreach (['0', (string) (PublicContainerController::MAX_PER_PAGE + 1), 'all'] as $perPage) {
            $this->getJson($this->url(query: '?per_page='.$perPage))
                ->assertStatus(422)
                ->assertExactJson(['message' => PublicContainerController::BAD_PER_PAGE]);
        }
        $this->getJson($this->url(query: '?per_page='.PublicContainerController::MAX_PER_PAGE))->assertOk();
        // An empty value is no value: the default.
        $this->getJson($this->url(query: '?page=&per_page='))->assertOk()->assertJsonPath('meta.per_page', PublicContainerController::PER_PAGE);
    }

    /** A private container, a deleted one, an unknown id and a malformed one look alike — to the owner's token too. */
    #[Test]
    public function only_a_public_container_answers(): void
    {
        $private = Container::create(['user_id' => $this->owner->id, 'name' => 'Secret', 'type' => 'box', 'visibility' => ContainerVisibility::Private->value, 'sort_order' => 2]);
        $deleted = Container::create(['user_id' => $this->owner->id, 'name' => 'Gone', 'type' => 'box', 'visibility' => ContainerVisibility::Public->value, 'sort_order' => 3]);
        $deletedId = $deleted->id;
        $deleted->delete();

        foreach ([$this->apiToken(), $this->apiToken($this->owner)] as $token) {
            foreach ([$private->id, $deletedId, (string) Str::uuid()] as $id) {
                $this->withToken($token)->getJson('/api/v1/containers/'.$id)
                    ->assertNotFound()
                    ->assertExactJson(['message' => PublicContainerController::NOT_FOUND]);
            }
        }

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->getJson('/api/v1/containers/not-a-uuid')->assertNotFound()->assertExactJson(['message' => PublicContainerController::NOT_FOUND]);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"containers"'))));
    }

    /** Nothing about the owner, the decks the cards are claimed for, or what anything is worth. */
    #[Test]
    public function it_tells_nothing_about_the_owner_their_decks_or_prices(): void
    {
        $stack = $this->stack('Sol Ring', 'cmd', '263');
        $deck = Deck::create(['user_id' => $this->owner->id, 'name' => 'Secret deck', 'format' => CardFormat::Legacy->value, 'visibility' => ContainerVisibility::Private->value]);
        $row = DeckCard::create(['deck_id' => $deck->id, 'oracle_card_id' => $stack->defaultCard?->oracle_id, 'default_card_id' => $stack->default_card_id, 'zone' => 'main', 'quantity' => 1]);
        $row->cardStacks()->attach($stack->id);
        DefaultCard::query()->whereKey($stack->default_card_id)->update(['price_eur' => 99.5, 'price_usd' => 120.25]);

        $body = (string) $this->getJson($this->url())->assertOk()->getContent();

        foreach ([$this->owner->id, 'binderowner', 'owner@example.com', $deck->id, 'Secret deck', '99.5', '120.25', 'price', 'claim'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    /**
     * docs/api.md documents every field the API sends, and no other: a field added to the
     * resource without its row there fails here.
     */
    #[Test]
    public function the_documentation_lists_every_field_sent(): void
    {
        $this->stack('Sol Ring', 'cmd', '263');
        $docs = (string) file_get_contents(base_path('docs/api.md'));
        $documented = function (string $heading) use ($docs): array {
            $section = Str::of($docs)->after("### {$heading}")->before("\n#")->toString();
            preg_match_all('/^\| `([a-z_]+)` \|/m', $section, $matches);

            return $matches[1];
        };
        $answer = $this->getJson($this->url())->assertOk()->json();

        $this->assertSame(array_keys($answer['data']), $documented('Container fields'));
        $this->assertSame(array_keys($answer['data']['cards'][0]), $documented('Container card fields'));
        $this->assertSame(array_keys($answer['meta']), $documented('Page fields'));
    }

    /**
     * @return array<string, mixed>
     */
    private function card(CardStack $stack, string $name, string $set, string $number, int $quantity = 1, string $finish = 'nonfoil', string $language = 'en', ?string $condition = null, bool $proxy = false): array
    {
        return [
            'name' => $name,
            'quantity' => $quantity,
            'scryfall_oracle_id' => $stack->defaultCard?->oracle_id,
            'scryfall_card_id' => $stack->default_card_id,
            'set' => $set,
            'collector_number' => $number,
            'finish' => $finish,
            'language' => $language,
            'condition' => $condition,
            'proxy' => $proxy,
        ];
    }

    private function stack(
        string $name,
        string $setCode,
        string $collectorNumber,
        int $amount = 1,
        Finish $finish = Finish::Nonfoil,
        string $language = 'en',
        ?CardCondition $condition = null,
        bool $proxy = false,
    ): CardStack {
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
        $set = Set::firstOrCreate(['code' => $setCode], [
            'id' => (string) Str::uuid(),
            'name' => 'Test Set '.strtoupper($setCode),
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set/'.$setCode,
            'path' => $setCode,
        ]);
        $printing = DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => $collectorNumber,
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => Finish::Nonfoil->value | Finish::Foil->value,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);

        return CardStack::create([
            'user_id' => $this->owner->id,
            'default_card_id' => $printing->id,
            'container_id' => $this->container->id,
            'amount' => $amount,
            'finish' => $finish->value,
            'language' => $language,
            'condition' => $condition?->value,
            'proxy' => $proxy,
        ]);
    }
}
