<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckCardService;
use App\Services\DeckValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A deck's colour identity is its commander's and partner's. The companion
 * and an Oathbreaker signature spell have to fit inside it: they never widen
 * the deck's `colors`, and the validator flags one left outside.
 */
class DeckColorIdentityFromCommandersTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function recalculating_the_colors_leaves_the_companion_out(): void
    {
        [$deck] = $this->deckWithCompanion(commanderIdentity: 'W', companionIdentity: 'WB');

        DeckCardService::recalculateColors($deck);

        $this->assertSame('W', $deck->fresh()->colors);
    }

    #[Test]
    public function a_companion_outside_the_commanders_identity_is_flagged(): void
    {
        [$deck, $companion] = $this->deckWithCompanion(commanderIdentity: 'W', companionIdentity: 'WB');

        $violation = collect($this->validate($deck))->firstWhere('type', 'color_identity');

        $this->assertNotNull($violation);
        $this->assertSame([$companion->id], $violation['card_ids']);
    }

    #[Test]
    public function a_companion_inside_the_commanders_identity_is_not_flagged(): void
    {
        [$deck] = $this->deckWithCompanion(commanderIdentity: 'WB', companionIdentity: 'W');

        $this->assertNull(collect($this->validate($deck))->firstWhere('type', 'color_identity'));
    }

    #[Test]
    public function a_signature_spell_neither_widens_the_colors_nor_escapes_the_check(): void
    {
        $deck = Deck::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Oathbreaker Deck',
            'format' => CardFormat::Oathbreaker->value,
        ]);
        $this->row($deck, $this->oracle('Test Oathbreaker', 'U'), DeckZone::Command, DeckCardRole::Commander);
        $spell = $this->row($deck, $this->oracle('Test Signature Spell', 'UR'), DeckZone::Command, DeckCardRole::SignatureSpell);

        DeckCardService::recalculateColors($deck);

        $this->assertSame('U', $deck->fresh()->colors);
        $violation = collect($this->validate($deck))->firstWhere('type', 'color_identity');
        $this->assertSame([$spell->id], $violation['card_ids'] ?? null);
    }

    #[Test]
    public function the_migration_takes_the_companions_colors_out_of_existing_decks(): void
    {
        [$widened] = $this->deckWithCompanion(commanderIdentity: 'W', companionIdentity: 'WB');
        $widened->update(['colors' => 'WB']);
        [$right] = $this->deckWithCompanion(commanderIdentity: 'WB', companionIdentity: 'W');

        $migration = require database_path('migrations/2026_12_06_075551_recalculate_colors_from_the_command_zone.php');
        $migration->up();

        $this->assertSame('W', $widened->fresh()->colors);
        $this->assertSame('WB', $right->fresh()->colors);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validate(Deck $deck): array
    {
        $deck = $deck->fresh();
        $deck->load(['commanders.oracleCard', 'companion.oracleCard', 'deckCards.oracleCard.legalities', 'deckCards.oracleCard.faces']);

        return DeckValidator::validate($deck);
    }

    /**
     * A Commander deck whose `colors` are its commander's identity, with a
     * companion row of `$companionIdentity`.
     *
     * @return array{0: Deck, 1: DeckCard}
     */
    private function deckWithCompanion(string $commanderIdentity, string $companionIdentity): array
    {
        $deck = Deck::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Companion Deck',
            'format' => CardFormat::Commander->value,
            'colors' => $commanderIdentity,
        ]);
        $this->row($deck, $this->oracle('Test Commander', $commanderIdentity), DeckZone::Command, DeckCardRole::Commander);
        $companion = $this->row($deck, $this->oracle('Test Companion', $companionIdentity), DeckZone::Companion, DeckCardRole::Companion);

        return [$deck, $companion];
    }

    private function row(Deck $deck, OracleCard $oracle, DeckZone $zone, DeckCardRole $role): DeckCard
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set '.Str::random(6),
            'code' => Str::lower(Str::random(3)),
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/sets/test',
        ]);
        $printing = DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);

        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => $printing->id,
            'zone' => $zone->value,
            'role' => $role->value,
            'quantity' => 1,
        ]);
    }

    private function oracle(string $name, string $identity): OracleCard
    {
        return OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 3,
            'color_identity' => $identity,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
    }
}
