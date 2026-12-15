<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The bracket picker in the deck header: the owner sets a Commander deck's
 * bracket or clears it, and the deck page ships the picker's hint.
 */
class DeckBracketTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_owner_sets_the_bracket(): void
    {
        [$user, $deck] = $this->deck();

        $this->actingAs($user)
            ->patch(route('decks.bracket.set', $deck), ['bracket' => 3])
            ->assertRedirect(route('decks.show', $deck))
            ->assertSessionHas('message', 'Deck "Test Deck" ist jetzt Bracket 3 (Clash).');

        $this->assertSame(3, $deck->fresh()->bracket);
    }

    #[Test]
    public function the_owner_clears_the_bracket(): void
    {
        [$user, $deck] = $this->deck();
        $deck->update(['bracket' => 4]);

        $this->actingAs($user)
            ->patch(route('decks.bracket.set', $deck), ['bracket' => null])
            ->assertRedirect(route('decks.show', $deck));

        $this->assertNull($deck->fresh()->bracket);
    }

    #[Test]
    public function it_refuses_a_bracket_outside_one_to_five_or_a_missing_value(): void
    {
        [$user, $deck] = $this->deck();
        $deck->update(['bracket' => 2]);

        foreach ([['bracket' => 6], ['bracket' => 0], ['bracket' => 'high'], []] as $payload) {
            $this->actingAs($user)
                ->patch(route('decks.bracket.set', $deck), $payload)
                ->assertSessionHasErrors('bracket');
        }

        $this->assertSame(2, $deck->fresh()->bracket);
    }

    #[Test]
    public function a_format_without_brackets_takes_none_but_can_still_clear_one(): void
    {
        [$user, $deck] = $this->deck(CardFormat::Legacy);
        $deck->update(['bracket' => 3]);

        $this->actingAs($user)
            ->patch(route('decks.bracket.set', $deck), ['bracket' => 2])
            ->assertSessionHasErrors('bracket');
        $this->assertSame(3, $deck->fresh()->bracket);

        $this->actingAs($user)
            ->patch(route('decks.bracket.set', $deck), ['bracket' => null])
            ->assertRedirect(route('decks.show', $deck));
        $this->assertNull($deck->fresh()->bracket);
    }

    #[Test]
    public function nobody_else_sets_it(): void
    {
        [, $private] = $this->deck();
        [, $public] = $this->deck();
        $public->update(['visibility' => ContainerVisibility::Public]);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->patch(route('decks.bracket.set', $private), ['bracket' => 3])
            ->assertNotFound();
        $this->actingAs($stranger)
            ->patch(route('decks.bracket.set', $public), ['bracket' => 3])
            ->assertForbidden();
        $this->assertNull($private->fresh()->bracket);
        $this->assertNull($public->fresh()->bracket);

        auth()->logout();
        $this->patch(route('decks.bracket.set', $public), ['bracket' => 3])
            ->assertRedirect(route('login'));
    }

    #[Test]
    public function the_deck_page_ships_the_hint_to_the_owner_only(): void
    {
        [$user, $deck] = $this->deck();
        $deck->update(['visibility' => ContainerVisibility::Public]);
        $this->addCard($deck, 'Mana Vault', gameChanger: true);

        $this->actingAs($user)
            ->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deck.suggested_bracket.minimum', 4)
                ->where('deck.suggested_bracket.reason', 'fast_mana')
                ->where('cards.0.is_fast_mana', true)
            );

        $this->actingAs(User::factory()->create())
            ->get(route('decks.show', $deck))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('deck.suggested_bracket', null));
    }

    /**
     * @return array{0: User, 1: Deck}
     */
    private function deck(CardFormat $format = CardFormat::Commander): array
    {
        $user = User::factory()->create();
        $deck = Deck::create([
            'user_id' => $user->id,
            'name' => 'Test Deck',
            'format' => $format->value,
        ]);

        return [$user, $deck];
    }

    private function addCard(Deck $deck, string $name, bool $gameChanger): void
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
            'game_changer' => $gameChanger,
        ]);
        $set = Set::firstOrCreate(['code' => 'tst'], [
            'id' => (string) Str::uuid(),
            'name' => 'Test Set',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);
        $printing = DefaultCard::create([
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
        DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => $printing->id,
            'zone' => DeckZone::Main->value,
            'quantity' => 1,
        ]);
    }
}
