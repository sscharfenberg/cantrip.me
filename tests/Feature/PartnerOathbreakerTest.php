<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckImportSource;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Services\CardNameNormalizer;
use App\Services\DeckCardWriter;
use App\Services\DeckCsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Oathbreaker's partner rule: an Oathbreaker with a partner ability may
 * share the command zone with a second planeswalker it pairs with, and each
 * Oathbreaker brings its own signature spell inside its own colours.
 *
 * Will Kenrith (blue) and Rowan Kenrith (red) are the fixture pair, so a
 * spell of the other Oathbreaker's colour lies inside the pair's identity
 * but outside its own Oathbreaker's — the case that tells "its own" from
 * "the pair's" apart.
 */
class PartnerOathbreakerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private OracleCard $will;

    private OracleCard $rowan;

    private OracleCard $brainstorm;

    private OracleCard $bolt;

    protected function setUp(): void
    {
        parent::setUp();

        // The name ranking every card search shares orders by CHAR_LENGTH,
        // which Postgres has and SQLite lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('CHAR_LENGTH', fn ($value): int => mb_strlen((string) $value), 1);

        $this->user = User::factory()->create();
        $this->will = $this->walker('Will Kenrith', 'U', 'Partner with Rowan Kenrith (When this enters, target player may put Rowan into their hand from their library.)');
        $this->rowan = $this->walker('Rowan Kenrith', 'R', 'Partner with Will Kenrith (When this enters, target player may put Will into their hand from their library.)');
        $this->brainstorm = $this->card('Brainstorm', 'Instant', 'Draw three cards.', 'U');
        $this->bolt = $this->card('Lightning Bolt', 'Instant', 'Deal 3 damage.', 'R');
    }

    #[Test]
    public function the_create_form_saves_two_oathbreakers_each_with_its_own_signature_spell(): void
    {
        $this->createDeck($this->pair())->assertSessionHasNoErrors();

        $deck = Deck::query()->sole();
        $this->assertSame([
            DeckCardRole::Commander->value => $this->will->id,
            DeckCardRole::Partner->value => $this->rowan->id,
            DeckCardRole::SignatureSpell->value => $this->brainstorm->id,
            DeckCardRole::PartnerSignatureSpell->value => $this->bolt->id,
        ], $this->commandZone($deck));
        // The deck's identity is both Oathbreakers'.
        $this->assertSame('UR', $deck->colors);
    }

    #[Test]
    public function each_signature_spell_must_fit_its_own_oathbreaker_not_the_pair(): void
    {
        $this->createDeck($this->pair(spell: $this->bolt, partnerSpell: $this->brainstorm))
            ->assertSessionHasErrors([
                'signature_spell_id' => __('validation.custom.command_zone.not_a_signature_spell'),
                'partner_signature_spell_id' => __('validation.custom.command_zone.not_a_signature_spell'),
            ]);
        $this->createDeck($this->pair(partnerSpell: $this->brainstorm))
            ->assertSessionHasErrors(['partner_signature_spell_id'])
            ->assertSessionDoesntHaveErrors(['signature_spell_id']);

        $this->assertSame(0, Deck::query()->count());
    }

    #[Test]
    public function a_partner_oathbreaker_must_be_a_planeswalker_that_pairs(): void
    {
        $chandra = $this->walker('Chandra, Torch of Defiance', 'R', '+1: Exile the top card.');
        $tymna = $this->card('Tymna the Weaver', 'Legendary Creature — Human Cleric', 'Partner', 'W', power: '2');
        $vraska = $this->walker('Vraska, Partnered', 'B', 'Partner (You can have two commanders if both have partner.)');
        $tibalt = $this->walker('Tibalt, Partnered', 'R', 'Partner (You can have two commanders if both have partner.)');

        $duress = $this->card('Duress', 'Sorcery', 'Target opponent reveals their hand.', 'B');

        $this->createDeck($this->pair(partner: $chandra))
            ->assertSessionHasErrors(['companion_id' => __('validation.custom.command_zone.does_not_pair')]);
        // "Partner with Rowan Kenrith" pairs with Rowan alone.
        $this->createDeck($this->pair(partner: $tibalt))->assertSessionHasErrors(['companion_id']);
        // A partner creature pairs by keyword, but is no Oathbreaker.
        $this->createDeck($this->pair(oathbreaker: $vraska, spell: $duress, partner: $tymna, partnerSpell: false))
            ->assertSessionHasErrors(['companion_id']);
        $this->assertSame(0, Deck::query()->count());

        // Plain Partner pairs two planeswalkers that both have it.
        $this->createDeck($this->pair(oathbreaker: $vraska, spell: $duress, partner: $tibalt))->assertSessionHasNoErrors();
        $this->assertSame([$vraska->id, $tibalt->id, $duress->id, $this->bolt->id], array_values($this->commandZone(Deck::query()->sole())));
    }

    #[Test]
    public function a_partner_needs_its_own_spell_and_a_partners_spell_needs_a_partner(): void
    {
        $this->createDeck($this->pair(partnerSpell: false))
            ->assertSessionHasErrors(['partner_signature_spell_id']);
        $this->createDeck($this->pair(partner: false))
            ->assertSessionHasErrors(['partner_signature_spell_id' => __('validation.custom.command_zone.no_partner')]);
        $counterspell = $this->card('Counterspell', 'Instant', 'Counter target spell.', null);
        $this->createDeck($this->pair(spell: $counterspell, partnerSpell: $counterspell))
            ->assertSessionHasErrors(['partner_signature_spell_id']);

        $this->assertSame(0, Deck::query()->count());
    }

    #[Test]
    public function the_edit_form_adds_a_partner_and_holds_a_changed_partner_spell_to_its_colours(): void
    {
        $deck = $this->deckWith([DeckCardRole::Commander->value => $this->will, DeckCardRole::SignatureSpell->value => $this->brainstorm]);

        $this->editDeck($deck, $this->pair())->assertSessionHasNoErrors();
        $this->assertSame([$this->will->id, $this->rowan->id, $this->brainstorm->id, $this->bolt->id], array_values($this->commandZone($deck)));
        $this->assertSame('UR', $deck->fresh()->colors);

        $opt = $this->card('Opt', 'Instant', 'Scry 1. Draw a card.', 'U');
        $this->editDeck($deck, $this->pair(partnerSpell: $opt))
            ->assertSessionHasErrors(['partner_signature_spell_id' => __('validation.custom.command_zone.not_a_signature_spell')]);

        // Changing only the partner's spell is a change of the command zone.
        $shock = $this->card('Shock', 'Instant', 'Deal 2 damage.', 'R');
        $this->editDeck($deck, $this->pair(partnerSpell: $shock))->assertSessionHasNoErrors();
        $this->assertSame($shock->id, $this->commandZone($deck)[DeckCardRole::PartnerSignatureSpell->value]);
    }

    #[Test]
    public function the_edit_form_saves_the_other_fields_of_a_deck_whose_unchanged_partner_spell_is_off_colour(): void
    {
        $opt = $this->card('Opt', 'Instant', 'Scry 1. Draw a card.', 'U');
        $deck = $this->deckWith($this->roles(partnerSpell: $opt));

        $this->editDeck($deck, ['deck_name' => 'Renamed', ...$this->pair(partnerSpell: $opt)])->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $deck->fresh()->name);
    }

    #[Test]
    public function the_deck_page_changes_its_command_zone_to_a_partner_pair(): void
    {
        $chandra = $this->walker('Chandra, Torch of Defiance', 'R', '+1: Exile the top card.');
        $deck = $this->deckWith([DeckCardRole::Commander->value => $chandra, DeckCardRole::SignatureSpell->value => $this->bolt]);

        $this->changeCommandZone($deck, $this->pair(partnerSpell: $this->brainstorm))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['partner_signature_spell_id']);
        $this->assertSame([$chandra->id, $this->bolt->id], array_values($this->commandZone($deck)));

        $this->changeCommandZone($deck, $this->pair())->assertNoContent();
        $this->assertSame(array_map(fn (OracleCard $card): string => $card->id, $this->roles()), $this->commandZone($deck));
        $this->assertSame('UR', $deck->fresh()->colors);
    }

    #[Test]
    public function the_deck_page_cannot_change_to_an_oathbreaker_without_its_signature_spell(): void
    {
        $chandra = $this->walker('Chandra, Torch of Defiance', 'R', '+1: Exile the top card.');
        $deck = $this->deckWith([DeckCardRole::Commander->value => $chandra, DeckCardRole::SignatureSpell->value => $this->bolt]);

        $this->changeCommandZone($deck, $this->pair(spell: false, partner: false, partnerSpell: false))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['signature_spell_id']);
        $this->assertSame([$chandra->id, $this->bolt->id], array_values($this->commandZone($deck)));
    }

    #[Test]
    public function the_deck_page_shows_each_oathbreaker_beside_its_spell_and_flags_neither_the_pair_nor_the_spells(): void
    {
        $deck = $this->deckWith($this->roles());

        $props = $this->deckPage($deck);

        $this->assertSame(
            [$this->will->id, $this->brainstorm->id, $this->rowan->id, $this->bolt->id],
            array_column($props['commanders'], 'oracle_card_id'),
        );
        // Four cards of sixty: the deck size is all there is to report.
        $this->assertSame(['deck_size_min'], array_column($props['violations'], 'type'));
    }

    #[Test]
    public function the_legality_panel_judges_each_signature_spell_by_its_own_oathbreaker(): void
    {
        // Both spells lie inside the pair's identity, each outside its own Oathbreaker's.
        $deck = $this->deckWith($this->roles(spell: $this->bolt, partnerSpell: $this->brainstorm));
        $deck->update(['colors' => 'UR']);
        $spellRows = $deck->deckCards()->whereIn('role', [DeckCardRole::SignatureSpell->value, DeckCardRole::PartnerSignatureSpell->value])->pluck('id')->sort()->values()->all();

        $violations = collect($this->deckPage($deck)['violations'])->keyBy('type');

        $this->assertSame(['color_identity', 'deck_size_min'], $violations->keys()->sort()->values()->all());
        $this->assertSame($spellRows, collect($violations['color_identity']['card_ids'])->sort()->values()->all());
    }

    #[Test]
    public function the_decks_identity_is_both_oathbreakers_and_never_a_spells(): void
    {
        $duress = $this->card('Duress', 'Sorcery', 'Target opponent reveals their hand.', 'B');
        $ritual = $this->card('Dark Ritual', 'Instant', 'Add {B}{B}{B}.', 'B');
        $deck = $this->deckWith($this->roles(partnerSpell: $duress));
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $ritual->id,
            'default_card_id' => $ritual->defaults()->value('id'),
            'zone' => DeckZone::Main->value,
            'quantity' => 1,
        ]);
        $rows = $deck->deckCards()->whereIn('oracle_card_id', [$duress->id, $ritual->id])->pluck('id')->sort()->values()->all();

        $violations = collect($this->deckPage($deck)['violations'])->keyBy('type');

        // With no stored colours the identity comes from the command zone:
        // Duress widens it to black for neither itself nor the Ritual.
        $this->assertNull($deck->fresh()->colors);
        $this->assertSame($rows, collect($violations['color_identity']['card_ids'])->sort()->values()->all());
    }

    #[Test]
    public function the_partner_step_lists_the_planeswalkers_that_pair(): void
    {
        $this->walker('Chandra, Torch of Defiance', 'R', '+1: Exile the top card.');
        $this->card('Tymna the Weaver', 'Legendary Creature — Human Cleric', 'Partner', 'W', power: '2');
        $vraska = $this->walker('Vraska, Partnered', 'B', 'Partner (You can have two commanders if both have partner.)');
        $tibalt = $this->walker('Tibalt, Partnered', 'R', 'Partner (You can have two commanders if both have partner.)');

        $this->assertSame([$this->rowan->id], $this->partnerStep($this->will));
        $this->assertSame([$tibalt->id], $this->partnerStep($vraska));
        $this->assertSame([], $this->partnerStep($this->walker('Nissa, Alone', 'G', '+1: Untap a land.')));
    }

    #[Test]
    public function the_list_import_prefills_both_oathbreakers_and_deals_their_spells_out_so_both_get_one(): void
    {
        $contortion = $this->card('Spatial Contortion', 'Instant', 'Target creature gets +3/-3.', null);

        // The colourless spell comes first and fits Rowan too; taking it for
        // him would leave Will without a spell.
        $zone = $this->actingAs($this->user)
            ->postJson('/api/decks/import-list/parse', [
                'format' => 'oathbreaker',
                'text' => "Commander\n1 Rowan Kenrith\n1 Spatial Contortion\n1 Lightning Bolt\n1 Will Kenrith",
            ])
            ->assertOk()
            ->assertJsonPath('lines', [])
            ->json('command_zone');

        $this->assertSame(
            [$this->rowan->id, $this->will->id, $this->bolt->id, $contortion->id],
            [$zone['commander']['id'], $zone['partner']['id'], $zone['signature_spell']['id'], $zone['partner_signature_spell']['id']],
        );
    }

    #[Test]
    public function the_list_import_creates_the_deck_with_all_four_command_zone_cards(): void
    {
        $this->actingAs($this->user)
            ->postJson('/decks/import-list', [
                'format' => 'oathbreaker',
                'deck_name' => 'Kenriths',
                ...$this->pair(),
                'command_zone_printings' => [$this->bolt->id => $this->bolt->defaults()->value('id')],
                'rows' => [],
            ])
            ->assertOk();

        $this->assertSame(
            [$this->will->id, $this->rowan->id, $this->brainstorm->id, $this->bolt->id],
            array_values($this->commandZone(Deck::query()->sole())),
        );
    }

    #[Test]
    public function the_csv_export_round_trips_the_partners_signature_spell(): void
    {
        Storage::fake('tmp');
        $source = $this->deckWith($this->roles());
        $csv = $this->actingAs($this->user)->get("/decks/{$source->id}/export")->assertOk()->streamedContent();
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, $csv);
        $target = Deck::create(['user_id' => $this->user->id, 'name' => 'Copy', 'format' => CardFormat::Oathbreaker->value]);

        $result = DeckCsvImportService::import($target, $filename, DeckImportSource::Cantrip);

        $this->assertSame(4, $result['commanders']);
        $this->assertSame($this->commandZone($source), $this->commandZone($target));
        $this->assertSame('UR', $target->fresh()->colors);
    }

    #[Test]
    public function a_csv_that_calls_every_command_zone_card_commander_gives_each_its_slot(): void
    {
        // Archidekt's "Commander" category: every command-zone card, in no order.
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Archidekt', 'format' => CardFormat::Oathbreaker->value]);

        $result = DeckCardWriter::write($deck, [
            $this->csvRow($this->bolt, 'commander'),
            $this->csvRow($this->will, 'commander'),
            $this->csvRow($this->brainstorm, 'commander'),
            $this->csvRow($this->rowan, 'commander'),
        ]);

        $this->assertSame(4, $result['commanders']);
        $this->assertSame(array_map(fn (OracleCard $card): string => $card->id, $this->roles()), $this->commandZone($deck));
    }

    #[Test]
    public function a_csv_deals_a_colourless_spell_listed_first_to_the_oathbreaker_the_other_spell_does_not_fit(): void
    {
        // Ghostfire fits both; taken by Will it would leave Rowan Brainstorm, which is blue.
        $ghostfire = $this->card('Ghostfire', 'Instant', 'Ghostfire deals 3 damage to any target.', null);
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Archidekt', 'format' => CardFormat::Oathbreaker->value]);

        DeckCardWriter::write($deck, [
            $this->csvRow($ghostfire, 'commander'),
            $this->csvRow($this->brainstorm, 'commander'),
            $this->csvRow($this->will, 'commander'),
            $this->csvRow($this->rowan, 'commander'),
        ]);

        $this->assertSame(
            array_map(fn (OracleCard $card): string => $card->id, $this->roles(partnerSpell: $ghostfire)),
            $this->commandZone($deck),
        );
    }

    #[Test]
    public function a_csv_gives_a_lone_oathbreaker_the_first_spell_inside_its_colours(): void
    {
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Archidekt', 'format' => CardFormat::Oathbreaker->value]);

        DeckCardWriter::write($deck, [
            $this->csvRow($this->will, 'commander'),
            $this->csvRow($this->bolt, 'commander'),
            $this->csvRow($this->brainstorm, 'commander'),
        ]);

        $this->assertSame(
            [DeckCardRole::Commander->value => $this->will->id, DeckCardRole::SignatureSpell->value => $this->brainstorm->id],
            $this->commandZone($deck),
        );
    }

    #[Test]
    public function a_csv_partners_signature_spell_without_a_partner_is_left_out(): void
    {
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Edited', 'format' => CardFormat::Oathbreaker->value]);

        DeckCardWriter::write($deck, [
            $this->csvRow($this->will, 'commander'),
            $this->csvRow($this->brainstorm, 'signature_spell'),
            $this->csvRow($this->bolt, 'partner_signature_spell'),
        ]);

        $this->assertSame(
            [DeckCardRole::Commander->value => $this->will->id, DeckCardRole::SignatureSpell->value => $this->brainstorm->id],
            $this->commandZone($deck),
        );
    }

    // ── fixtures ──────────────────────────────────────────────────────────

    /**
     * One CSV row as the import hands it to {@see DeckCardWriter}.
     *
     * @return array{oracle_card_id: string, default_card_id: string, role: string, is_partner: bool, zone: string, quantity: int, category: null, card_stack_ids: list<string>}
     */
    private function csvRow(OracleCard $card, string $role): array
    {
        return [
            'oracle_card_id' => $card->id,
            'default_card_id' => (string) $card->defaults()->value('id'),
            'role' => $role,
            'is_partner' => false,
            'zone' => DeckZone::Main->value,
            'quantity' => 1,
            'category' => null,
            'card_stack_ids' => [],
        ];
    }

    /**
     * The four command-zone fields: Will + Rowan with Brainstorm and Bolt
     * unless another card is named; `false` leaves a field out.
     *
     * @return array<string, string>
     */
    private function pair(
        ?OracleCard $oathbreaker = null,
        OracleCard|false|null $spell = null,
        OracleCard|false|null $partner = null,
        OracleCard|false|null $partnerSpell = null,
    ): array {
        $id = fn (OracleCard|false|null $card, OracleCard $default): ?string => $card === false ? null : ($card ?? $default)->id;

        return array_filter([
            'commander_id' => ($oathbreaker ?? $this->will)->id,
            'signature_spell_id' => $id($spell, $this->brainstorm),
            'companion_id' => $id($partner, $this->rowan),
            'partner_signature_spell_id' => $id($partnerSpell, $this->bolt),
        ]);
    }

    /**
     * Will + Rowan's command zone as role => card, the spells replaceable.
     *
     * @return array<string, OracleCard>
     */
    private function roles(?OracleCard $spell = null, ?OracleCard $partnerSpell = null): array
    {
        return [
            DeckCardRole::Commander->value => $this->will,
            DeckCardRole::Partner->value => $this->rowan,
            DeckCardRole::SignatureSpell->value => $spell ?? $this->brainstorm,
            DeckCardRole::PartnerSignatureSpell->value => $partnerSpell ?? $this->bolt,
        ];
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function createDeck(array $fields): TestResponse
    {
        return $this->actingAs($this->user)->post('/decks/add', [
            'format' => 'oathbreaker',
            'deck_name' => 'New deck',
            ...$fields,
        ]);
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function editDeck(Deck $deck, array $fields): TestResponse
    {
        return $this->actingAs($this->user)->patch("/decks/{$deck->id}", [
            'deck_name' => $deck->name,
            'deck_visibility' => 'private',
            ...$fields,
        ]);
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function changeCommandZone(Deck $deck, array $fields): TestResponse
    {
        return $this->actingAs($this->user)->patchJson("/api/decks/{$deck->id}/commander", $fields);
    }

    /**
     * @return list<string> The oracle ids the partner step offers beside `$oathbreaker`.
     */
    private function partnerStep(OracleCard $oathbreaker): array
    {
        return $this->actingAs($this->user)
            ->getJson('/api/oathbreaker?'.http_build_query([
                'format' => 'oathbreaker',
                'type' => 'planeswalker',
                'partner_of' => $oathbreaker->id,
                'exclude' => $oathbreaker->id,
            ]))
            ->assertOk()
            ->json('*.id');
    }

    /**
     * @return array<string, mixed> The deck page's props.
     */
    private function deckPage(Deck $deck): array
    {
        $props = [];
        $this->actingAs($this->user)
            ->get("/decks/{$deck->id}")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props): void {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    /**
     * @return array<string, string> The command zone as role => oracle id: commander, partner, then their spells.
     */
    private function commandZone(Deck $deck): array
    {
        $byRole = $deck->deckCards()
            ->where('zone', DeckZone::Command->value)
            ->pluck('oracle_card_id', 'role')
            ->all();
        $order = [DeckCardRole::Commander, DeckCardRole::Partner, DeckCardRole::SignatureSpell, DeckCardRole::PartnerSignatureSpell];

        return array_filter(array_merge(...array_map(fn (DeckCardRole $role): array => [$role->value => $byRole[$role->value] ?? null], $order)));
    }

    /**
     * An Oathbreaker deck holding the given command zone, written straight
     * to the table so no request rule stands in the way.
     *
     * @param  array<string, OracleCard>  $roles
     */
    private function deckWith(array $roles): Deck
    {
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Oathbreaker deck', 'format' => CardFormat::Oathbreaker->value]);
        foreach ($roles as $role => $card) {
            DeckCard::create([
                'deck_id' => $deck->id,
                'oracle_card_id' => $card->id,
                'default_card_id' => $card->defaults()->value('id'),
                'zone' => DeckZone::Command->value,
                'role' => $role,
                'quantity' => 1,
            ]);
        }

        return $deck;
    }

    private function walker(string $name, string $identity, string $oracleText): OracleCard
    {
        return $this->card($name, 'Legendary Planeswalker — '.Str::before($name, ' '), $oracleText, $identity, loyalty: '4');
    }

    private function card(
        string $name,
        string $typeLine,
        string $oracleText,
        ?string $identity,
        ?string $power = null,
        ?string $loyalty = null,
    ): OracleCard {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => CardNameNormalizer::normalize($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 2,
            'color_identity' => $identity,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'face_index' => 0,
            'name' => $name,
            'type_line' => $typeLine,
            'oracle_text' => $oracleText,
            'power' => $power,
            'toughness' => $power,
            'loyalty' => $loyalty,
        ]);
        OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => 'oathbreaker', 'legality' => 'legal']);
        $set = Set::firstOrCreate(['code' => 'bbd'], [
            'id' => (string) Str::uuid(),
            'name' => 'Battlebond',
            'set_type' => 'expansion',
            'released_at' => '2018-06-08',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/set/bbd.svg',
        ]);
        DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => (string) (DefaultCard::query()->count() + 1),
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);

        return $oracle;
    }
}
