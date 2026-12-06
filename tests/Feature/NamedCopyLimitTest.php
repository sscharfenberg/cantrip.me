<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\CardLegality;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Models\Set;
use App\Models\User;
use App\Services\DeckValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A card that names its own limit — "A deck can have up to seven cards named
 * Seven Dwarves." — is held to that limit instead of the format's, in a
 * singleton format too. A card restricted in the format sets a limit of one
 * the same way, except in Duel Commander, where restricted means banned as
 * commander.
 */
class NamedCopyLimitTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_limit_is_read_from_the_oracle_text(): void
    {
        $this->assertSame(7, $this->card('Seven Dwarves', 'A deck can have up to seven cards named Seven Dwarves.')->namedCopyLimit());
        $this->assertSame(9, $this->card('Nazgûl', 'Deathtouch'."\n".'A deck can have up to nine cards named Nazgûl.')->namedCopyLimit());
        $this->assertNull($this->card('Relentless Rats', 'A deck can have any number of cards named Relentless Rats.')->namedCopyLimit());
        $this->assertNull($this->card('Grizzly Bears', '')->namedCopyLimit());
    }

    #[Test]
    public function a_commander_deck_may_add_copies_up_to_the_named_limit(): void
    {
        $user = User::factory()->create();
        $dwarves = $this->card('Seven Dwarves', 'A deck can have up to seven cards named Seven Dwarves.');
        $deck = Deck::create(['user_id' => $user->id, 'name' => 'Dwarves', 'format' => CardFormat::Commander->value]);
        $row = DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $dwarves->id,
            'default_card_id' => $this->printing($dwarves)->id,
            'zone' => DeckZone::Main->value,
            'quantity' => 6,
        ]);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$row->id}/quantity", ['delta' => 1])
            ->assertOk();
        $this->assertNull($this->copyLimitViolation($deck));

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$row->id}/quantity", ['delta' => 1])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'exceeds_max_copies']);

        $row->update(['quantity' => 8]);
        $this->assertSame([$row->id], $this->copyLimitViolation($deck)['card_ids'] ?? null);
    }

    #[Test]
    public function the_deck_page_holds_a_restricted_card_to_one_copy(): void
    {
        $user = User::factory()->create();
        $card = $this->card('Ancestral Recall', 'Target player draws three cards.');
        $printing = $this->printing($card);
        foreach ([CardFormat::Vintage, CardFormat::Duel] as $format) {
            OracleCardLegality::create(['oracle_card_id' => $card->id, 'format' => $format->value, 'legality' => CardLegality::Restricted->value]);
        }
        $limitOn = function (CardFormat $format) use ($user, $card, $printing): mixed {
            $deck = Deck::create(['user_id' => $user->id, 'name' => $format->value, 'format' => $format->value]);
            DeckCard::create([
                'deck_id' => $deck->id,
                'oracle_card_id' => $card->id,
                'default_card_id' => $printing->id,
                'zone' => DeckZone::Main->value,
                'quantity' => 1,
            ]);
            $limit = null;
            $this->actingAs($user)->get("/decks/{$deck->id}")->assertOk()
                ->assertInertia(function (AssertableInertia $page) use (&$limit): void {
                    $limit = $page->toArray()['props']['cards'][0]['copy_limit'];
                });

            return $limit;
        };

        $this->assertSame(1, $limitOn(CardFormat::Vintage));
        $this->assertNull($limitOn(CardFormat::Duel));
        $this->assertNull($limitOn(CardFormat::Legacy));
    }

    /**
     * @return array{type: 'copy_limit', card_ids: array<int, string>}|null
     */
    private function copyLimitViolation(Deck $deck): ?array
    {
        $deck = $deck->fresh();
        $deck->load(['commanders.oracleCard', 'companion', 'deckCards.oracleCard.legalities', 'deckCards.oracleCard.faces']);

        return collect(DeckValidator::validate($deck))->firstWhere('type', 'copy_limit');
    }

    private function card(string $name, string $oracleText): OracleCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 3,
            'color_identity' => 'R',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'face_index' => 0,
            'name' => $name,
            'type_line' => 'Creature — Dwarf',
            'oracle_text' => $oracleText,
        ]);

        return $oracle;
    }

    private function printing(OracleCard $oracle): DefaultCard
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set',
            'code' => 'tst',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/sets/test',
        ]);

        return DefaultCard::create([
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
    }
}
