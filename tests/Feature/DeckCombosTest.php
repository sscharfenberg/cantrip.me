<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\CardLegality;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\CardStack;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\CommanderSpellbook\CommanderSpellbookClient;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The deck page's combo section (`GET /api/decks/{deck}/combos`): what goes
 * to Commander Spellbook, how its answer is read onto the deck, who may ask,
 * and what a failure or a repeat costs.
 */
class DeckCombosTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://backend.commanderspellbook.com/*';

    private User $owner;

    private Deck $deck;

    /** @var array<string, OracleCard> */
    private array $cards = [];

    /** @var array<string, DefaultCard> The printing each card is played in, or the newest. */
    private array $printings = [];

    private int $sets = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->owner = User::factory()->create();
        $this->deck = Deck::create(['user_id' => $this->owner->id, 'name' => 'Thrasios Tymna', 'format' => CardFormat::Commander->value]);

        $this->play('Thrasios, Triton Hero', DeckZone::Command, DeckCardRole::Commander);
        $this->play('Tymna the Weaver', DeckZone::Command, DeckCardRole::Partner);
        $this->play("Thassa's Oracle", DeckZone::Main);
        $this->play('Demonic Consultation', DeckZone::Main);
        $this->play('Island', DeckZone::Main, quantity: 2);
        $this->play('Sol Ring', DeckZone::Side);
        $this->play('Lightning Bolt', DeckZone::Maybe);

        $this->card('Isochron Scepter');
        $this->printing('Isochron Scepter', '2004-01-01');
        $this->printings['Isochron Scepter'] = $this->printing('Isochron Scepter', '2020-01-01');
        $this->card('Dockside Extortionist', legal: false);
        $this->printings['Dockside Extortionist'] = $this->printing('Dockside Extortionist', '2019-01-01');
    }

    #[Test]
    public function it_asks_for_the_cards_that_play_and_reads_the_answer_onto_the_deck(): void
    {
        Http::fake([self::API => Http::response($this->answer(
            included: [$this->variant('100-200', ['Demonic Consultation', "Thassa's Oracle"], popularity: 900, produces: ['Win the game'])],
            almostIncluded: [
                $this->variant('300', ["Thassa's Oracle", 'Isochron Scepter'], popularity: 10, requires: ['A spell with mana value 2 or less']),
                $this->variant('400', ['Thrasios, Triton Hero', 'Isochron Scepter'], popularity: 50),
                $this->variant('500', ["Thassa's Oracle", 'Dockside Extortionist'], popularity: 99),
                $this->variant('600', ["Thassa's Oracle", 'A Card Nobody Knows'], popularity: 99),
            ],
        ))]);

        $response = $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'https://backend.commanderspellbook.com/find-my-combos?')
                && str_contains($request->url(), 'limit=100')
                && str_contains($request->url(), 'offset=0')
                && str_starts_with($request->header('User-Agent')[0], 'cantrip.me/')
                && $request->data() === [
                    'commanders' => [
                        ['card' => 'Thrasios, Triton Hero', 'quantity' => 1],
                        ['card' => 'Tymna the Weaver', 'quantity' => 1],
                    ],
                    // Sorted by name; neither the sideboard's Sol Ring nor the maybeboard's Lightning Bolt.
                    'main' => [
                        ['card' => 'Demonic Consultation', 'quantity' => 1],
                        ['card' => 'Island', 'quantity' => 2],
                        ['card' => "Thassa's Oracle", 'quantity' => 1],
                    ],
                ];
        });

        $combos = $response->json('combos');
        $this->assertSame(['100-200', '400', '300'], array_column($combos, 'id'), 'held first, then by popularity; the banned and the unknown card dropped');
        $this->assertFalse($response->json('more'));

        $held = $combos[0];
        $this->assertSame('https://commanderspellbook.com/combo/100-200/', $held['url']);
        $this->assertSame(['Win the game'], $held['produces']);
        $this->assertSame([
            [
                'oracle_id' => $this->cards['Demonic Consultation']->id,
                'name' => 'Demonic Consultation',
                'in_deck' => true,
                'default_card_id' => $this->printings['Demonic Consultation']->id,
                'card_image_0' => '/images/'.$this->printings['Demonic Consultation']->id.'.webp',
                'card_image_1' => null,
            ],
            [
                'oracle_id' => $this->cards["Thassa's Oracle"]->id,
                'name' => "Thassa's Oracle",
                'in_deck' => true,
                'default_card_id' => $this->printings["Thassa's Oracle"]->id,
                'card_image_0' => '/images/'.$this->printings["Thassa's Oracle"]->id.'.webp',
                'card_image_1' => null,
            ],
        ], $held['cards']);

        $short = $combos[2];
        $this->assertSame(['A spell with mana value 2 or less'], $short['requirements']);
        $this->assertSame([true, false], array_column($short['cards'], 'in_deck'));
        $this->assertSame($this->printings['Isochron Scepter']->id, $short['cards'][1]['default_card_id'], 'the newest printing, as Quick Add adds it');
    }

    #[Test]
    public function a_card_is_found_by_its_name_when_commander_spellbook_names_no_oracle_id(): void
    {
        $variant = $this->variant('700', ["Thassa's Oracle", 'Isochron Scepter']);
        $variant['uses'][1]['card']['oracleId'] = null;
        Http::fake([self::API => Http::response($this->answer(almostIncluded: [$variant]))]);

        $cards = $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk()->json('combos.0.cards');

        $this->assertSame($this->cards['Isochron Scepter']->id, $cards[1]['oracle_id']);
        $this->assertFalse($cards[1]['in_deck']);
    }

    #[Test]
    public function a_card_found_by_its_name_is_never_a_token_of_that_name(): void
    {
        foreach (['00000000-0000-4000-8000-000000000000', 'ffffffff-ffff-4fff-bfff-ffffffffffff'] as $tokenId) {
            OracleCard::create([
                'id' => $tokenId,
                'name' => 'Isochron Scepter',
                'searchable_name' => 'isochron scepter',
                'collector_number' => '1',
                'layout' => 'token',
                'lang' => 'en',
                'cmc' => 0,
                'scryfall_uri' => 'https://example.com/token',
            ]);
        }
        $variant = $this->variant('700', ["Thassa's Oracle", 'Isochron Scepter']);
        $variant['uses'][1]['card']['oracleId'] = null;
        Http::fake([self::API => Http::response($this->answer(almostIncluded: [$variant]))]);

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")
            ->assertOk()
            ->assertJsonPath('combos.0.cards.1.oracle_id', $this->cards['Isochron Scepter']->id);
    }

    #[Test]
    public function the_lookup_has_a_limit_of_its_own_that_other_lookups_do_not_use_up(): void
    {
        Http::fake([self::API => Http::response($this->answer())]);
        $this->actingAs($this->owner);

        for ($i = 0; $i < 20; $i++) {
            $this->getJson('/api/cards/lookup?q=t%3Aartifact')->assertOk();
        }
        $this->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();

        for ($i = 1; $i < AppServiceProvider::DECK_COMBOS_PER_MINUTE; $i++) {
            $this->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        }
        $this->getJson("/api/decks/{$this->deck->id}/combos")->assertTooManyRequests();
    }

    #[Test]
    public function every_request_counts_against_one_limit_for_the_whole_app(): void
    {
        $page = fn (bool $next): array => [...$this->answer(), 'next' => $next ? 'https://backend.commanderspellbook.com/next' : null];
        Http::fake([self::API => Http::sequence()->push($page(true))->push($page(true))->push($page(false))->push($page(false))]);

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        $this->assertSame(3, RateLimiter::attempts(CommanderSpellbookClient::RATE_LIMITER_KEY), 'each page is a request');

        for ($i = 3; $i < CommanderSpellbookClient::REQUESTS_PER_MINUTE; $i++) {
            RateLimiter::hit(CommanderSpellbookClient::RATE_LIMITER_KEY, 60);
        }
        $this->play('Dramatic Reversal', DeckZone::Main);

        $this->actingAs(User::factory()->create())->getJson("/api/decks/{$this->deck->id}/combos")->assertNotFound();
        $this->deck->update(['visibility' => 'public']);
        $this->getJson("/api/decks/{$this->deck->id}/combos")->assertStatus(503);
        Http::assertSentCount(3);

        $this->travel(61)->seconds();
        $this->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        Http::assertSentCount(4);
    }

    #[Test]
    public function after_a_429_nothing_is_asked_until_commander_spellbook_said_to_ask_again(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push(['detail' => 'Request was throttled.'], 429, ['Retry-After' => '120'])
            ->push($this->answer()),
        ]);

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertStatus(503);
        $this->travel(119)->seconds();
        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertStatus(503);
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        Http::assertSentCount(2);
    }

    #[Test]
    public function the_pause_after_a_429_is_its_retry_after_held_to_bounds(): void
    {
        $answer = fn (array $headers): \Illuminate\Http\Client\Response => new \Illuminate\Http\Client\Response(new Response(429, $headers));
        $this->freezeTime();

        $this->assertSame(30, CommanderSpellbookClient::coolDownSeconds($answer(['Retry-After' => '30'])));
        $this->assertSame(90, CommanderSpellbookClient::coolDownSeconds($answer(['Retry-After' => now()->addSeconds(90)->toRfc7231String()])));
        $this->assertSame(CommanderSpellbookClient::COOL_DOWN_SECONDS, CommanderSpellbookClient::coolDownSeconds($answer([])));
        $this->assertSame(CommanderSpellbookClient::COOL_DOWN_SECONDS, CommanderSpellbookClient::coolDownSeconds($answer(['Retry-After' => 'soon'])));
        $this->assertSame(CommanderSpellbookClient::MAX_COOL_DOWN_SECONDS, CommanderSpellbookClient::coolDownSeconds($answer(['Retry-After' => '999999'])));
        $this->assertSame(1, CommanderSpellbookClient::coolDownSeconds($answer(['Retry-After' => now()->subMinute()->toRfc7231String()])));
    }

    #[Test]
    public function the_owner_is_offered_the_printing_their_collection_has_free_and_a_visitor_the_newest(): void
    {
        $this->owner->update(['collection_integration_enabled' => true]);
        $this->deck->update(['visibility' => 'public']);
        $older = DefaultCard::query()->where('oracle_id', $this->cards['Isochron Scepter']->id)->where('id', '!=', $this->printings['Isochron Scepter']->id)->firstOrFail();
        CardStack::create(['user_id' => $this->owner->id, 'default_card_id' => $older->id, 'amount' => 1, 'finish' => 1, 'language' => 'en']);
        Http::fake([self::API => Http::response($this->answer(almostIncluded: [$this->variant('300', ["Thassa's Oracle", 'Isochron Scepter'])]))]);

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")
            ->assertOk()
            ->assertJsonPath('combos.0.cards.1.default_card_id', $older->id);

        $this->actingAs(User::factory()->create())->getJson("/api/decks/{$this->deck->id}/combos")
            ->assertOk()
            ->assertJsonPath('combos.0.cards.1.default_card_id', $this->printings['Isochron Scepter']->id);
    }

    #[Test]
    public function anyone_who_may_see_the_deck_may_ask_and_nobody_else(): void
    {
        Http::fake([self::API => Http::response($this->answer())]);

        $this->getJson("/api/decks/{$this->deck->id}/combos")->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson("/api/decks/{$this->deck->id}/combos")->assertNotFound();
        Http::assertNothingSent();

        $this->deck->update(['visibility' => 'public']);
        auth()->logout();
        $this->getJson("/api/decks/{$this->deck->id}/combos")->assertOk()->assertJsonPath('combos', []);
    }

    #[Test]
    public function the_same_deck_list_is_asked_once(): void
    {
        Http::fake([self::API => Http::response($this->answer())]);

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        Http::assertSentCount(1);

        $this->play('Dramatic Reversal', DeckZone::Main);
        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        Http::assertSentCount(2);
    }

    #[Test]
    public function a_failure_answers_503_and_is_not_kept(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push(['detail' => 'Server error.'], 500)
            ->push(['unexpected' => true])
            ->push($this->answer()),
        ]);

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")
            ->assertStatus(503)
            ->assertJsonPath('message', __('decks.combos.unavailable'));
        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertStatus(503);
        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();
        Http::assertSentCount(3);
    }

    #[Test]
    public function no_connection_answers_503(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertStatus(503);
    }

    #[Test]
    public function pages_are_read_until_the_last_and_beyond_the_last_read_more_is_said(): void
    {
        $page = fn (string $id, bool $next): array => [
            ...$this->answer(included: [$this->variant($id, ['Demonic Consultation', "Thassa's Oracle"])]),
            // An address elsewhere is never followed: the next offset is the lookup's own.
            'next' => $next ? 'https://elsewhere.example/steal' : null,
        ];
        Http::fake([self::API => Http::sequence()
            ->push($page('1', true))
            ->push($page('2', true))
            ->push($page('3', true)),
        ]);

        $response = $this->actingAs($this->owner)->getJson("/api/decks/{$this->deck->id}/combos")->assertOk();

        $this->assertSame(['1', '2', '3'], array_column($response->json('combos'), 'id'));
        $this->assertTrue($response->json('more'));
        Http::assertSentCount(CommanderSpellbookClient::MAX_PAGES);
        foreach ([0, 100, 200] as $offset) {
            Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://backend.commanderspellbook.com/find-my-combos?')
                && str_contains($request->url(), "offset={$offset}"));
        }
    }

    #[Test]
    public function a_deck_without_cards_that_play_asks_nothing(): void
    {
        $deck = Deck::create(['user_id' => $this->owner->id, 'name' => 'Sideboard only', 'format' => CardFormat::Modern->value]);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $this->cards['Sol Ring']->id,
            'default_card_id' => $this->printings['Sol Ring']->id,
            'zone' => DeckZone::Side->value,
            'quantity' => 1,
        ]);
        Http::fake();

        $this->actingAs($this->owner)->getJson("/api/decks/{$deck->id}/combos")
            ->assertOk()
            ->assertExactJson(['combos' => [], 'more' => false]);
        Http::assertNothingSent();
    }

    /**
     * @param  list<array<string, mixed>>  $included
     * @param  list<array<string, mixed>>  $almostIncluded
     * @return array<string, mixed>
     */
    private function answer(array $included = [], array $almostIncluded = []): array
    {
        return [
            'count' => null,
            'next' => null,
            'previous' => null,
            'results' => [
                'identity' => 'WUBG',
                'included' => $included,
                'includedByChangingCommanders' => [],
                'almostIncluded' => $almostIncluded,
                'almostIncludedByAddingColors' => [],
                'almostIncludedByChangingCommanders' => [],
                'almostIncludedByAddingColorsAndChangingCommanders' => [],
            ],
        ];
    }

    /**
     * A combo as Commander Spellbook answers it, cut to the fields the lookup reads.
     *
     * @param  list<string>  $cards
     * @param  list<string>  $produces
     * @param  list<string>  $requires
     * @return array<string, mixed>
     */
    private function variant(string $id, array $cards, int $popularity = 0, array $produces = ['Infinite mana'], array $requires = []): array
    {
        return [
            'id' => $id,
            'uses' => array_map(fn (string $name): array => [
                'card' => ['name' => $name, 'oracleId' => $this->cards[$name]->id ?? null],
                'quantity' => 1,
            ], $cards),
            'requires' => array_map(fn (string $name): array => ['template' => ['name' => $name], 'quantity' => 1], $requires),
            'produces' => [
                ...array_map(fn (string $name): array => ['feature' => ['name' => $name, 'status' => 'S'], 'quantity' => 1], $produces),
                ['feature' => ['name' => 'Engine bookkeeping', 'status' => 'HU'], 'quantity' => 1],
            ],
            'popularity' => $popularity,
        ];
    }

    private function play(string $name, DeckZone $zone, ?DeckCardRole $role = null, int $quantity = 1): void
    {
        $card = $this->card($name);
        $this->printings[$name] = $this->printing($name, '2024-01-01');
        DeckCard::create([
            'deck_id' => $this->deck->id,
            'oracle_card_id' => $card->id,
            'default_card_id' => $this->printings[$name]->id,
            'zone' => $zone->value,
            'role' => $role?->value,
            'quantity' => $quantity,
        ]);
    }

    private function card(string $name, bool $legal = true): OracleCard
    {
        $card = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 2,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        if ($legal) {
            OracleCardLegality::create(['oracle_card_id' => $card->id, 'format' => CardFormat::Commander->value, 'legality' => CardLegality::Legal->value]);
        }

        return $this->cards[$name] = $card;
    }

    private function printing(string $name, string $releasedAt): DefaultCard
    {
        $this->sets++;
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => "Set {$this->sets}",
            'code' => "s{$this->sets}",
            'released_at' => $releasedAt,
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/sets/test',
        ]);
        $id = (string) Str::uuid();

        return DefaultCard::create([
            'id' => $id,
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $set->id,
            'oracle_id' => $this->cards[$name]->id,
            'card_image_0' => "/images/{$id}.webp",
        ]);
    }
}
