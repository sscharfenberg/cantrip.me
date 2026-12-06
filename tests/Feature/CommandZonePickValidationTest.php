<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The server holds a command zone to what the format's picker can offer, on
 * every endpoint that saves one: the create form, the edit form, the deck
 * page's command-zone change and the deck list import. The picker's Rule 0
 * box lets the commander be any card, so a commander that is not legal is
 * saved (its legality panel says so); a partner that does not pair, a
 * non-planeswalker Oathbreaker or a signature spell outside its colours is
 * refused.
 */
class CommandZonePickValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    #[Test]
    public function the_create_form_refuses_a_partner_that_does_not_pair(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner');
        $pir = $this->legend('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend');
        $tymna = $this->legend('Tymna the Weaver', 'Partner');

        $this->createDeck(['commander_id' => $thrasios->id, 'companion_id' => $pir->id])
            ->assertSessionHasErrors(['companion_id' => __('validation.custom.command_zone.does_not_pair')]);
        $this->assertSame(0, Deck::query()->count());

        $this->createDeck(['commander_id' => $thrasios->id, 'companion_id' => $tymna->id])->assertSessionHasNoErrors();
        $this->assertSame([$thrasios->id, $tymna->id], $this->commandZone(Deck::query()->sole()));
    }

    #[Test]
    public function a_commander_without_a_pairing_keyword_takes_no_partner(): void
    {
        $krenko = $this->legend('Krenko, Mob Boss', 'Create goblins.');
        $tymna = $this->legend('Tymna the Weaver', 'Partner');

        $this->createDeck(['commander_id' => $krenko->id, 'companion_id' => $tymna->id])
            ->assertSessionHasErrors(['companion_id']);
    }

    #[Test]
    public function a_rule_zero_commander_is_saved(): void
    {
        $bolt = $this->card('Lightning Bolt', 'Instant', 'Deal 3 damage.', legalities: ['commander' => 'not_legal']);

        $this->createDeck(['commander_id' => $bolt->id])->assertSessionHasNoErrors();
        $this->assertSame([$bolt->id], $this->commandZone(Deck::query()->sole()));
    }

    #[Test]
    public function a_partner_restricted_in_duel_is_refused_there(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner', legalities: ['duel' => 'legal']);
        $tymna = $this->legend('Tymna the Weaver', 'Partner', legalities: ['duel' => 'restricted']);

        $this->createDeck(['format' => 'duel', 'commander_id' => $thrasios->id, 'companion_id' => $tymna->id])
            ->assertSessionHasErrors(['companion_id']);
    }

    #[Test]
    public function oathbreaker_takes_a_planeswalker_and_a_spell_inside_its_colours(): void
    {
        $chandra = $this->card('Chandra, Torch of Defiance', 'Legendary Planeswalker — Chandra', '+1: Exile the top card.', identity: 'R', loyalty: '4');
        $krenko = $this->legend('Krenko, Mob Boss', 'Create goblins.');
        $bolt = $this->card('Lightning Bolt', 'Instant', 'Deal 3 damage.', identity: 'R');
        $counterspell = $this->card('Counterspell', 'Instant', 'Counter target spell.', identity: 'U');
        $ring = $this->card('Sol Ring', 'Artifact', '{T}: Add {C}{C}.', identity: null);

        $this->createDeck(['format' => 'oathbreaker', 'commander_id' => $krenko->id, 'signature_spell_id' => $bolt->id])
            ->assertSessionHasErrors(['commander_id' => __('validation.custom.command_zone.not_a_planeswalker')]);
        $this->createDeck(['format' => 'oathbreaker', 'commander_id' => $chandra->id, 'signature_spell_id' => $counterspell->id])
            ->assertSessionHasErrors(['signature_spell_id' => __('validation.custom.command_zone.not_a_signature_spell')]);
        $this->createDeck(['format' => 'oathbreaker', 'commander_id' => $chandra->id, 'signature_spell_id' => $ring->id])
            ->assertSessionHasErrors(['signature_spell_id']);
        $this->createDeck(['format' => 'oathbreaker', 'commander_id' => $chandra->id, 'signature_spell_id' => $bolt->id, 'companion_id' => $krenko->id])
            ->assertSessionHasErrors(['companion_id']);
        // A partner Oathbreaker is a planeswalker: a partner creature pairs
        // by keyword, but is no Oathbreaker.
        $rowan = $this->card('Rowan, Partnered', 'Legendary Planeswalker — Rowan', 'Partner', identity: 'R', loyalty: '3');
        $tymna = $this->legend('Tymna the Weaver', 'Partner', legalities: ['oathbreaker' => 'legal']);
        $this->createDeck(['format' => 'oathbreaker', 'commander_id' => $rowan->id, 'signature_spell_id' => $bolt->id, 'companion_id' => $tymna->id])
            ->assertSessionHasErrors(['companion_id' => __('validation.custom.command_zone.does_not_pair')]);
        $this->assertSame(0, Deck::query()->count());

        $this->createDeck(['format' => 'oathbreaker', 'commander_id' => $chandra->id, 'signature_spell_id' => $bolt->id])->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_deck_page_refuses_to_change_to_a_pair_that_does_not_pair(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner');
        $pir = $this->legend('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend');
        $deck = $this->deckLedBy($thrasios);

        $this->actingAs($this->user)
            ->patchJson("/api/decks/{$deck->id}/commander", ['commander_id' => $thrasios->id, 'companion_id' => $pir->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companion_id' => __('validation.custom.command_zone.does_not_pair')]);
        $this->assertSame([$thrasios->id], $this->commandZone($deck));
    }

    #[Test]
    public function the_edit_form_refuses_a_partner_that_does_not_pair(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner');
        $pir = $this->legend('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend');
        $deck = $this->deckLedBy($thrasios);

        $this->actingAs($this->user)
            ->patch("/decks/{$deck->id}", [
                'deck_name' => 'Renamed',
                'deck_visibility' => 'private',
                'commander_id' => $thrasios->id,
                'companion_id' => $pir->id,
            ])
            ->assertSessionHasErrors(['companion_id']);
        $this->assertSame('Thrasios deck', $deck->fresh()->name);
    }

    #[Test]
    public function a_doctors_companion_leads_with_its_doctor_as_the_partner(): void
    {
        $rose = $this->legend('Rose Tyler', "Doctor's companion (You can have two commanders if the other is the Doctor.)");
        $doctor = $this->card('The Tenth Doctor', 'Legendary Creature — Time Lord Doctor', 'Allons-y!', power: '3');

        $this->createDeck(['commander_id' => $rose->id, 'companion_id' => $doctor->id])->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_partner_step_after_a_doctors_companion_lists_the_doctors(): void
    {
        $rose = $this->legend('Rose Tyler', "Doctor's companion (You can have two commanders if the other is the Doctor.)");
        $doctor = $this->card('The Tenth Doctor', 'Legendary Creature — Time Lord Doctor', 'Allons-y!', power: '3');
        $this->legend('Thrasios, Triton Hero', 'Partner');
        $this->card('Davros, Dalek Creator', 'Legendary Creature — Kaled Scientist', 'Menace', power: '3');
        // The name ranking every card search shares orders by CHAR_LENGTH,
        // which SQLite lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('CHAR_LENGTH', fn ($value): int => mb_strlen((string) $value), 1);

        $this->actingAs($this->user)
            ->getJson('/api/commander?'.http_build_query(['format' => 'commander', 'time_lord_doctor' => 1, 'exclude' => $rose->id]))
            ->assertOk()
            ->assertJsonPath('*.id', [$doctor->id]);
    }

    #[Test]
    public function a_deck_saved_with_a_pair_that_does_not_pair_still_saves_its_other_fields(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner');
        $pir = $this->legend('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend');
        $deck = $this->withPartner($this->deckLedBy($thrasios), $pir);

        $this->actingAs($this->user)
            ->patch("/decks/{$deck->id}", [
                'deck_name' => 'Renamed',
                'deck_visibility' => 'private',
                'commander_id' => $thrasios->id,
                'companion_id' => $pir->id,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $deck->fresh()->name);
        $this->assertSame([$thrasios->id, $pir->id], $this->commandZone($deck));
    }

    #[Test]
    public function the_deck_page_flags_a_pair_that_does_not_pair_and_only_that(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner');
        $pir = $this->legend('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend');
        $tymna = $this->legend('Tymna the Weaver', 'Partner');
        $unpaired = $this->withPartner($this->deckLedBy($thrasios), $pir);
        $paired = $this->withPartner($this->deckLedBy($thrasios), $tymna);

        $rows = $unpaired->deckCards()->where('zone', DeckZone::Command->value)->get();
        $this->assertSame(
            [['type' => 'partner_does_not_pair', 'card_ids' => [
                $rows->firstWhere('role', DeckCardRole::Commander)->id,
                $rows->firstWhere('role', DeckCardRole::Partner)->id,
            ]]],
            array_values(array_filter($this->violations($unpaired), fn (array $v): bool => $v['type'] === 'partner_does_not_pair')),
        );
        $this->assertSame([], array_values(array_filter($this->violations($paired), fn (array $v): bool => $v['type'] === 'partner_does_not_pair')));
    }

    #[Test]
    public function a_partner_banned_as_commander_is_reported_as_banned_not_as_unpaired(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner', ['duel' => 'legal']);
        $vial = $this->legend('Vial Smasher the Fierce', 'Partner', ['duel' => 'legal']);
        $deck = $this->withPartner($this->deckLedBy($thrasios), $vial);
        $deck->update(['format' => CardFormat::Duel->value]);

        $types = array_column($this->violations($deck), 'type');

        $this->assertContains('commander_banned', $types);
        $this->assertNotContains('partner_does_not_pair', $types);
    }

    #[Test]
    public function the_deck_list_import_refuses_a_partner_that_does_not_pair(): void
    {
        $thrasios = $this->legend('Thrasios, Triton Hero', 'Partner');
        $pir = $this->legend('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend');

        $this->actingAs($this->user)
            ->postJson('/decks/import-list', [
                'format' => 'commander',
                'deck_name' => 'Imported',
                'commander_id' => $thrasios->id,
                'companion_id' => $pir->id,
                'rows' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companion_id']);
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function createDeck(array $fields): TestResponse
    {
        return $this->actingAs($this->user)->post('/decks/add', [
            'format' => 'commander',
            'deck_name' => 'New deck',
            ...$fields,
        ]);
    }

    /**
     * @return list<string> The command zone's oracle ids, commander first.
     */
    private function commandZone(Deck $deck): array
    {
        return $deck->deckCards()
            ->where('zone', DeckZone::Command->value)
            ->get()
            ->sortBy(fn (DeckCard $row): int => $row->role === DeckCardRole::Commander ? 0 : 1)
            ->pluck('oracle_card_id')
            ->values()
            ->all();
    }

    private function withPartner(Deck $deck, OracleCard $partner): Deck
    {
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $partner->id,
            'default_card_id' => $partner->defaults()->value('id'),
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Partner->value,
            'quantity' => 1,
        ]);

        return $deck;
    }

    /**
     * @return list<array<string, mixed>> The deck page's legality violations.
     */
    private function violations(Deck $deck): array
    {
        $violations = [];
        $this->actingAs($this->user)
            ->get("/decks/{$deck->id}")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$violations): void {
                $violations = $page->toArray()['props']['violations'];
            });

        return $violations;
    }

    private function deckLedBy(OracleCard $commander): Deck
    {
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Thrasios deck', 'format' => CardFormat::Commander->value]);
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $commander->id,
            'default_card_id' => $commander->defaults()->value('id'),
            'zone' => DeckZone::Command->value,
            'role' => DeckCardRole::Commander->value,
            'quantity' => 1,
        ]);

        return $deck;
    }

    /**
     * @param  array<string, string>  $legalities
     */
    private function legend(string $name, string $oracleText, array $legalities = ['commander' => 'legal']): OracleCard
    {
        return $this->card($name, 'Legendary Creature — Human', $oracleText, legalities: $legalities, power: '2');
    }

    /**
     * @param  array<string, string>  $legalities  format => legality
     */
    private function card(
        string $name,
        string $typeLine,
        string $oracleText,
        ?string $identity = 'W',
        array $legalities = ['commander' => 'legal', 'oathbreaker' => 'legal'],
        ?string $power = null,
        ?string $loyalty = null,
    ): OracleCard {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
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
        foreach ($legalities as $format => $legality) {
            OracleCardLegality::create(['oracle_card_id' => $oracle->id, 'format' => $format, 'legality' => $legality]);
        }
        $set = Set::firstOrCreate(['code' => 'tst'], [
            'id' => (string) Str::uuid(),
            'name' => 'Test',
            'set_type' => 'expansion',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/set/tst.svg',
        ]);
        DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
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
