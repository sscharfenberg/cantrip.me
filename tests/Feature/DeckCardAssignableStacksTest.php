<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckZone;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Coverage for `GET /api/decks/{deck}/cards/{deckCard}/assignable-stacks`,
 * the list behind the "Assign physical copy" picker: each stack says who
 * holds it — a claim, or another deck's deckbox — so the picker can grey
 * it out.
 */
class DeckCardAssignableStacksTest extends TestCase
{
    use RefreshDatabase;

    private function makePrinting(): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Lightning Bolt',
            'searchable_name' => 'lightning bolt',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => 'R',
            'scryfall_uri' => 'https://example.com/lightning-bolt',
        ]);
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set',
            'code' => 'tst',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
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

    private function makeDeck(User $user, string $name, ?Container $deckbox = null): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => $name,
            'format' => CardFormat::Legacy->value,
            'collection_mode' => 'C',
            'container_id' => $deckbox?->id,
        ]);
    }

    private function makeDeckCard(Deck $deck, DefaultCard $printing): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $printing->oracle_id,
            'default_card_id' => $printing->id,
            'zone' => DeckZone::Main->value,
            'quantity' => 1,
        ]);
    }

    private function makeContainer(User $user, string $name): Container
    {
        return Container::create(['user_id' => $user->id, 'name' => $name, 'type' => 'deckbox', 'sort_order' => 1]);
    }

    private function makeStack(User $user, DefaultCard $printing, ?Container $container = null): CardStack
    {
        return CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'container_id' => $container?->id,
            'amount' => 1,
            'finish' => 1,
            'language' => 'en',
        ]);
    }

    #[Test]
    public function a_stack_in_another_decks_deckbox_names_that_deck(): void
    {
        // Four stacks of the printing: one in another deck's deckbox, one
        // in this deck's own deckbox, one in a container no deck uses and
        // one unsorted. Only the first is held — the rest are this deck's
        // to pick.
        $user = User::factory()->create();
        $printing = $this->makePrinting();
        $ownBox = $this->makeContainer($user, 'Own box');
        $otherBox = $this->makeContainer($user, 'Other box');
        $binder = $this->makeContainer($user, 'Binder');
        $deck = $this->makeDeck($user, 'This deck', $ownBox);
        $other = $this->makeDeck($user, 'Burn', $otherBox);
        $deckCard = $this->makeDeckCard($deck, $printing);
        $inOtherBox = $this->makeStack($user, $printing, $otherBox);
        $inOwnBox = $this->makeStack($user, $printing, $ownBox);
        $inBinder = $this->makeStack($user, $printing, $binder);
        $unsorted = $this->makeStack($user, $printing);

        $stacks = collect($this->actingAs($user)
            ->getJson("/api/decks/{$deck->id}/cards/{$deckCard->id}/assignable-stacks")
            ->assertOk()
            ->json())
            ->keyBy('id');

        $this->assertSame(['deck_id' => $other->id, 'deck_name' => 'Burn'], $stacks[$inOtherBox->id]['in_deckbox_of']);
        $this->assertNull($stacks[$inOwnBox->id]['in_deckbox_of']);
        $this->assertNull($stacks[$inBinder->id]['in_deckbox_of']);
        $this->assertNull($stacks[$unsorted->id]['in_deckbox_of']);
        $this->assertNull($stacks[$inOtherBox->id]['claim'], 'A deckbox is a hold of its own, not a claim.');
    }

    #[Test]
    public function a_claimed_stack_keeps_its_claim_beside_the_deckbox(): void
    {
        // The two holds are reported side by side: a stack another deck
        // claims while it lies in a third deck's deckbox carries both.
        $user = User::factory()->create();
        $printing = $this->makePrinting();
        $otherBox = $this->makeContainer($user, 'Other box');
        $deck = $this->makeDeck($user, 'This deck');
        $boxOwner = $this->makeDeck($user, 'Box owner', $otherBox);
        $claimer = $this->makeDeck($user, 'Claimer');
        $deckCard = $this->makeDeckCard($deck, $printing);
        $stack = $this->makeStack($user, $printing, $otherBox);
        $this->makeDeckCard($claimer, $printing)->cardStacks()->attach($stack->id);

        $row = $this->actingAs($user)
            ->getJson("/api/decks/{$deck->id}/cards/{$deckCard->id}/assignable-stacks")
            ->assertOk()
            ->json('0');

        $this->assertSame(['deck_id' => $claimer->id, 'deck_name' => 'Claimer', 'is_this_deck_card' => false], $row['claim']);
        $this->assertSame(['deck_id' => $boxOwner->id, 'deck_name' => 'Box owner'], $row['in_deckbox_of']);
    }

    #[Test]
    public function a_stack_shared_with_another_deck_is_assigned_here_and_names_the_other(): void
    {
        // One stack is shared with a deck sorting before this one, the
        // other with a deck sorting after: whichever claim comes first,
        // both are found.
        $user = User::factory()->create();
        $printing = $this->makePrinting();
        $deck = $this->makeDeck($user, 'Mid');
        $before = $this->makeDeck($user, 'Alpha');
        $after = $this->makeDeck($user, 'Zeta');
        $deckCard = $this->makeDeckCard($deck, $printing);
        $sharedBefore = $this->makeStack($user, $printing);
        $sharedAfter = $this->makeStack($user, $printing);
        $this->makeDeckCard($before, $printing)->cardStacks()->attach($sharedBefore->id);
        $this->makeDeckCard($after, $printing)->cardStacks()->attach($sharedAfter->id);
        $deckCard->cardStacks()->attach([$sharedBefore->id, $sharedAfter->id]);

        $stacks = collect($this->actingAs($user)
            ->getJson("/api/decks/{$deck->id}/cards/{$deckCard->id}/assignable-stacks")
            ->assertOk()
            ->json())
            ->keyBy('id');

        $this->assertTrue($stacks[$sharedBefore->id]['currently_assigned']);
        $this->assertTrue($stacks[$sharedAfter->id]['currently_assigned']);
        $this->assertSame('Alpha', $stacks[$sharedBefore->id]['claim']['deck_name']);
        $this->assertSame('Zeta', $stacks[$sharedAfter->id]['claim']['deck_name']);
    }
}
