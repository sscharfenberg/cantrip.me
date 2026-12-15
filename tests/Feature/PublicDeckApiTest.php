<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\DeckCardRole;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public deck API (`GET /api/v1/decks/{id}`, docs/api.md): a public
 * deck as JSON for other sites, the same for every caller, and nothing about
 * its owner or their collection.
 */
class PublicDeckApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Deck $deck;

    private DeckCard $commander;

    private DeckCard $solRing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'deckowner', 'email' => 'owner@example.com']);
        $this->deck = Deck::create([
            'user_id' => $this->owner->id,
            'name' => 'Counters everywhere',
            'description' => 'Proliferate.',
            'format' => CardFormat::Commander->value,
            'visibility' => ContainerVisibility::Public->value,
            'state' => DeckState::Built->value,
            'colors' => 'WUBG',
            'bracket' => 3,
        ]);
        $ramp = DeckCategory::create(['deck_id' => $this->deck->id, 'name' => 'Ramp']);
        // The cards change after the deck itself: the last change is theirs.
        $this->travel(5)->minutes();

        $this->commander = $this->row("Atraxa, Praetors' Voice", 'cmr', '347', zone: DeckZone::Command, role: DeckCardRole::Commander);
        $this->solRing = $this->row('Sol Ring', 'cmd', '263', category: $ramp, finish: Finish::Foil);
        $this->row('Forest', 'one', '276', quantity: 30);
        $this->row('Pyroblast', 'ice', '213', zone: DeckZone::Side, proxy: true);
        $this->row('Doubling Season', 'rav', '155', zone: DeckZone::Maybe);
    }

    #[Test]
    public function a_guest_reads_a_public_deck(): void
    {
        $this->getJson('/api/v1/decks/'.$this->deck->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['data' => [
                'id' => $this->deck->id,
                'name' => 'Counters everywhere',
                'format' => 'commander',
                'description' => 'Proliferate.',
                'colors' => ['W', 'U', 'B', 'G'],
                'bracket' => 3,
                'url' => url('/decks/'.$this->deck->id),
                'updated_at' => $this->solRing->fresh()->updated_at->toIso8601ZuluString(),
                'command_zone' => [
                    'commander' => $this->card($this->commander, "Atraxa, Praetors' Voice", 'cmr', '347'),
                    'partner' => null,
                    'signature_spell' => null,
                    'partner_signature_spell' => null,
                    'companion' => null,
                ],
                'main' => [
                    $this->card(DeckCard::query()->where('quantity', 30)->sole(), 'Forest', 'one', '276', quantity: 30),
                    $this->card($this->solRing, 'Sol Ring', 'cmd', '263', finish: 'foil', category: 'Ramp'),
                ],
                'sideboard' => [$this->card(DeckCard::query()->where('zone', 'side')->sole(), 'Pyroblast', 'ice', '213', proxy: true)],
                'maybeboard' => [$this->card(DeckCard::query()->where('zone', 'maybe')->sole(), 'Doubling Season', 'rav', '155')],
            ]]);
    }

    /**
     * Each command-zone slot by its role, a companion in its own: partners
     * and signature spells, an Oathbreaker's four cards.
     */
    #[Test]
    public function the_command_zone_is_named_by_role(): void
    {
        $this->deck->update(['format' => CardFormat::Oathbreaker->value]);
        $this->commander->update(['role' => DeckCardRole::Commander->value]);
        $partner = $this->row('Rowan Kenrith', 'bbd', '2', zone: DeckZone::Command, role: DeckCardRole::Partner);
        $spell = $this->row('Brainstorm', 'ice', '61', zone: DeckZone::Command, role: DeckCardRole::SignatureSpell);
        $partnerSpell = $this->row('Lightning Bolt', 'lea', '161', zone: DeckZone::Command, role: DeckCardRole::PartnerSignatureSpell);
        $companion = $this->row('Lurrus of the Dream-Den', 'iko', '226', zone: DeckZone::Companion, role: DeckCardRole::Companion);

        $this->getJson('/api/v1/decks/'.$this->deck->id)
            ->assertOk()
            ->assertJsonPath('data.format', 'oathbreaker')
            ->assertJsonPath('data.command_zone.commander.scryfall_card_id', $this->commander->default_card_id)
            ->assertJsonPath('data.command_zone.partner.scryfall_card_id', $partner->default_card_id)
            ->assertJsonPath('data.command_zone.signature_spell.scryfall_card_id', $spell->default_card_id)
            ->assertJsonPath('data.command_zone.partner_signature_spell.scryfall_card_id', $partnerSpell->default_card_id)
            ->assertJsonPath('data.command_zone.companion.scryfall_card_id', $companion->default_card_id)
            // No command-zone card is listed in a zone as well.
            ->assertJsonPath('data.main.*.name', ['Forest', 'Sol Ring']);
    }

    #[Test]
    public function only_a_public_deck_answers_whoever_asks(): void
    {
        $private = Deck::create(['user_id' => $this->owner->id, 'name' => 'Secret', 'format' => CardFormat::Legacy->value, 'visibility' => ContainerVisibility::Private->value]);

        foreach ([$private->id, (string) Str::uuid(), 'not-a-uuid', '1 OR 1=1'] as $id) {
            $this->getJson('/api/v1/decks/'.rawurlencode($id))->assertNotFound()->assertJsonStructure(['message']);
        }
        // A malformed id never reaches the database, where Postgres would
        // refuse it as a uuid and answer 500.
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->getJson('/api/v1/decks/not-a-uuid')->assertNotFound();
        $this->assertSame(0, $queries);
        // The owner too: the API knows no session, so no private deck.
        $this->actingAs($this->owner)->getJson('/api/v1/decks/'.$private->id)->assertNotFound();
        // A deck made private answers 404 from that moment.
        $this->deck->update(['visibility' => ContainerVisibility::Private->value]);
        $this->getJson('/api/v1/decks/'.$this->deck->id)->assertNotFound();
    }

    /**
     * Claims, a deckbox, a stack of another finish: the owner's collection
     * is all around this deck, and none of it reaches the answer — nor the
     * owner, whoever asks, the owner signed in included.
     */
    #[Test]
    public function nothing_about_the_owner_or_their_collection_is_sent(): void
    {
        $deckbox = Container::create(['user_id' => $this->owner->id, 'name' => 'Atraxa box', 'type' => 'deckbox', 'visibility' => ContainerVisibility::Private->value, 'sort_order' => 1]);
        $this->deck->update(['container_id' => $deckbox->id, 'collection_mode' => 'C']);
        $stack = CardStack::create(['user_id' => $this->owner->id, 'default_card_id' => $this->solRing->default_card_id, 'container_id' => $deckbox->id, 'amount' => 1, 'finish' => Finish::Nonfoil->value, 'language' => 'de', 'proxy' => true]);
        DB::table('deck_card_card_stack')->insert(['deck_card_id' => $this->solRing->id, 'card_stack_id' => $stack->id]);

        foreach ([null, $this->owner] as $caller) {
            $request = $caller === null ? $this : $this->actingAs($caller);
            $response = $request->getJson('/api/v1/decks/'.$this->deck->id)->assertOk();
            $body = (string) $response->getContent();

            foreach ([$this->owner->id, 'deckowner', 'owner@example.com', $deckbox->id, 'Atraxa box', $stack->id, '"de"', 'collection', 'claim', 'worth', 'price', 'user', 'owner', 'container', 'state'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, "The answer gives away {$secret}.");
            }
            // The plan's finish and proxy flag, not the claimed copy's.
            $response->assertJsonPath('data.main.1.finish', 'foil')->assertJsonPath('data.main.1.proxy', false);
            $this->assertSame(
                ['id', 'name', 'format', 'description', 'colors', 'bracket', 'url', 'updated_at', 'command_zone', 'main', 'sideboard', 'maybeboard'],
                array_keys($response->json('data')),
            );
        }
    }

    #[Test]
    public function a_page_on_another_site_may_read_it(): void
    {
        $response = $this->getJson('/api/v1/decks/'.$this->deck->id, ['Origin' => 'https://example.org'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeaderMissing('Access-Control-Allow-Credentials')
            ->assertHeaderMissing('Set-Cookie');
        // Whether or not the request names an origin: a cache shared by
        // several sites must not keep an answer without the header.
        $this->getJson('/api/v1/decks/'.$this->deck->id)->assertHeader('Access-Control-Allow-Origin', '*');
        // The global dev-server switch sets a cookie wherever it is asked to;
        // not here.
        config(['cantrip.dev_server.url' => 'https://workstation.example:5173']);
        $this->getJson('/api/v1/decks/'.$this->deck->id.'?dev-server=on')->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->assertStringContainsString('ETag', (string) $response->headers->get('Access-Control-Expose-Headers'));

        // A refusal too, so the page learns why.
        $this->getJson('/api/v1/decks/'.Str::uuid(), ['Origin' => 'https://example.org'])
            ->assertNotFound()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function an_unchanged_deck_answers_304_to_its_etag(): void
    {
        $first = $this->getJson('/api/v1/decks/'.$this->deck->id)->assertOk();
        $etag = (string) $first->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{64}"$/', $etag);
        $this->assertStringContainsString('no-cache', (string) $first->headers->get('Cache-Control'));

        $this->getJson('/api/v1/decks/'.$this->deck->id, ['If-None-Match' => $etag])->assertStatus(304)->assertContent('');
        // As nginx hands it back once it has compressed the answer.
        $this->getJson('/api/v1/decks/'.$this->deck->id, ['If-None-Match' => 'W/'.$etag])->assertStatus(304);

        // A removed card is a change, though no timestamp shows it.
        DeckCard::query()->where('zone', DeckZone::Maybe->value)->delete();
        $changed = $this->getJson('/api/v1/decks/'.$this->deck->id, ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
    }

    #[Test]
    public function it_answers_json_whatever_the_caller_asks_for(): void
    {
        $this->get('/api/v1/decks/'.$this->deck->id, ['Accept' => 'text/html'])->assertOk()->assertJsonPath('data.name', 'Counters everywhere');
        $this->get('/api/v1/decks/'.Str::uuid(), ['Accept' => 'text/html'])->assertNotFound()->assertJsonStructure(['message']);
        $this->get('/api/v1/nothing-here', ['Accept' => 'text/html'])->assertNotFound()->assertJsonStructure(['message']);
        $this->post('/api/v1/decks/'.$this->deck->id, [], ['Accept' => 'text/html'])->assertStatus(405)->assertJsonStructure(['message']);
        $this->delete('/api/v1/decks/'.$this->deck->id)->assertStatus(405);
        $this->call('HEAD', '/api/v1/decks/'.$this->deck->id)->assertOk();
    }

    /**
     * An error answers its reason and nothing else, the same on a server
     * that debugs (staging) as on production: a 404 is an answer, not a
     * fault to trace, and its reason never tells a private deck from a
     * missing one.
     */
    #[Test]
    public function an_error_answers_its_reason_without_debug_details(): void
    {
        config(['app.debug' => true]);
        $private = Deck::create(['user_id' => $this->owner->id, 'name' => 'Secret', 'format' => CardFormat::Legacy->value, 'visibility' => ContainerVisibility::Private->value]);

        foreach ([$private->id, (string) Str::uuid(), 'not-a-uuid'] as $id) {
            $this->getJson('/api/v1/decks/'.$id)->assertNotFound()->assertExactJson(['message' => 'No public deck with this id.']);
        }
        $this->getJson('/api/v1/nothing-here')->assertNotFound()->assertExactJson(['message' => 'The route api/v1/nothing-here could not be found.']);
        $refused = $this->postJson('/api/v1/decks/'.$this->deck->id)->assertStatus(405)->assertHeader('Allow');
        $this->assertSame(['message'], array_keys($refused->json()));
        $this->assertStringContainsString('GET, HEAD', $refused->json('message'));
        // Written like a deck's answer: slashes as they are.
        $this->assertStringContainsString('route api/v1/decks/', (string) $refused->getContent());
        // Outside the public API, a debugging server still traces.
        $this->getJson('/api/decks/'.$this->deck->id.'/nothing-here')->assertNotFound()->assertJsonStructure(['message', 'exception', 'trace']);
    }

    #[Test]
    public function the_rate_limit_answers_429_past_the_limit(): void
    {
        for ($i = 0; $i < AppServiceProvider::PUBLIC_API_PER_MINUTE; $i++) {
            $this->getJson('/api/v1/decks/'.$this->deck->id)->assertOk();
        }

        $refused = $this->getJson('/api/v1/decks/'.$this->deck->id)
            ->assertStatus(429)
            ->assertJsonStructure(['message'])
            ->assertHeader('Retry-After')
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Cache-Control', 'no-store, private');
        // A page on another site may read when to ask again.
        $this->assertStringContainsString('Retry-After', (string) $refused->headers->get('Access-Control-Expose-Headers'));
        // Per address: another one is not held up.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/api/v1/decks/'.$this->deck->id)->assertOk();
    }

    /**
     * docs/api.md documents every field the API sends, and no other: a
     * field added to the resource without its row there fails here.
     */
    #[Test]
    public function the_documentation_lists_every_field_sent(): void
    {
        $docs = (string) file_get_contents(base_path('docs/api.md'));
        $documented = function (string $heading) use ($docs): array {
            $section = Str::of($docs)->after("### {$heading}")->before("\n#")->toString();
            preg_match_all('/^\| `([a-z_]+)` \|/m', $section, $matches);

            return $matches[1];
        };
        $data = $this->getJson('/api/v1/decks/'.$this->deck->id)->assertOk()->json('data');

        $this->assertSame(array_keys($data), $documented('Deck fields'));
        $this->assertSame(array_keys($data['main'][0]), $documented('Card fields'));
    }

    /**
     * @return array{name: string, quantity: int, scryfall_oracle_id: string, scryfall_card_id: string, set: string, collector_number: string, finish: string, proxy: bool, category: string|null}
     */
    private function card(DeckCard $row, string $name, string $set, string $number, int $quantity = 1, string $finish = 'nonfoil', bool $proxy = false, ?string $category = null): array
    {
        return [
            'name' => $name,
            'quantity' => $quantity,
            'scryfall_oracle_id' => $row->oracle_card_id,
            'scryfall_card_id' => $row->default_card_id,
            'set' => $set,
            'collector_number' => $number,
            'finish' => $finish,
            'proxy' => $proxy,
            'category' => $category,
        ];
    }

    private function row(
        string $name,
        string $setCode,
        string $collectorNumber,
        DeckZone $zone = DeckZone::Main,
        ?DeckCardRole $role = null,
        int $quantity = 1,
        ?DeckCategory $category = null,
        Finish $finish = Finish::Nonfoil,
        bool $proxy = false,
    ): DeckCard {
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

        return DeckCard::create([
            'deck_id' => $this->deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'role' => $role?->value,
            'quantity' => $quantity,
            'category_id' => $category?->id,
            'finish' => $finish->value,
            'proxy' => $proxy,
        ]);
    }
}
