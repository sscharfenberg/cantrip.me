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
use App\Services\DeckCollectionStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Coverage for {@see DeckCollectionStatusService}.
 *
 *  - effectiveMode returns the deck's stored `collection_mode`, with the
 *    user-level master switch overriding to A while it is off.
 *  - statusForDeck resolves each status, counts the card's own claims
 *    and treats another deck's deckbox as a hold.
 *  - statusForDeck issues a bounded number of queries per call (perf smoke).
 */
class DeckCollectionStatusServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeOracleCard(string $name): OracleCard
    {
        return OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => 'R',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
    }

    private function makeSet(): Set
    {
        return Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set '.Str::random(6),
            'code' => Str::lower(Str::random(3)),
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);
    }

    private function makeDefaultCard(OracleCard $oracle, ?Set $set = null): DefaultCard
    {
        $set ??= $this->makeSet();

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => $oracle->searchable_name,
            'collector_number' => (string) random_int(1, 999),
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }

    private function makeDeck(User $user): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => 'Test Deck',
            'format' => CardFormat::Legacy->value,
        ]);
    }

    private function makeDeckCard(Deck $deck, OracleCard $oracle, DefaultCard $default, int $quantity = 1): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => $default->id,
            'zone' => DeckZone::Main->value,
            'quantity' => $quantity,
        ]);
    }

    private function makeCardStack(User $user, DefaultCard $default, ?Container $container = null, int $amount = 1): CardStack
    {
        return CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $default->id,
            'container_id' => $container?->id,
            'amount' => $amount,
            'finish' => 1,
            'language' => 'en',
        ]);
    }

    // ── effectiveMode ──────────────────────────────────────────────────────

    #[Test]
    public function new_deck_defaults_to_mode_a(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);

        $this->assertSame('A', $deck->collection_mode);
        $this->assertSame('A', DeckCollectionStatusService::effectiveMode($user, $deck));
    }

    #[Test]
    public function effective_mode_reads_the_stored_column_value(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);

        $deck->update(['collection_mode' => 'B']);
        $this->assertSame('B', DeckCollectionStatusService::effectiveMode($user, $deck->fresh()));

        $deck->update(['collection_mode' => 'C']);
        $this->assertSame('C', DeckCollectionStatusService::effectiveMode($user, $deck->fresh()));
    }

    #[Test]
    public function master_switch_off_overrides_to_mode_a_regardless_of_column(): void
    {
        // The master switch is a global UI gate — when it's off, every
        // deck reports effective mode A, but the stored per-deck choice
        // is preserved so flipping the switch back on restores it.
        $user = User::factory()->create(['collection_integration_enabled' => false]);
        $deck = $this->makeDeck($user);
        $deck->update(['collection_mode' => 'C']);

        $this->assertSame('A', DeckCollectionStatusService::effectiveMode($user, $deck->fresh()));
        $this->assertSame('C', $deck->fresh()->collection_mode);
    }

    #[Test]
    public function mode_c_survives_cascade_delete_of_all_pivot_rows(): void
    {
        // Regression: deleting a claimed card stack from the collection
        // cascade-removes the pivot row. The stored `collection_mode`
        // column is the source of truth, so mode C survives even when
        // every pivot row is gone — the user explicitly opted in.
        $user = User::factory()->create();
        $oracle = $this->makeOracleCard('Sticky Card');
        $default = $this->makeDefaultCard($oracle);
        $stack = $this->makeCardStack($user, $default);
        $deck = $this->makeDeck($user);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default);
        $deckCard->cardStacks()->attach($stack->id);
        $deck->update(['collection_mode' => 'C']);

        $stack->delete(); // cascade removes the only pivot row.

        $this->assertSame('C', DeckCollectionStatusService::effectiveMode($user->fresh(), $deck->fresh()));
    }

    // ── statusForDeck ──────────────────────────────────────────────────────

    #[Test]
    public function status_for_deck_returns_each_unclaimed_and_claimed_state(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $otherDeck = $this->makeDeck($user);
        $set = $this->makeSet();

        // 1) claimed_for_this_deck
        $oracleA = $this->makeOracleCard('Card A');
        $defaultA = $this->makeDefaultCard($oracleA, $set);
        $stackA = $this->makeCardStack($user, $defaultA);
        $deckCardA = $this->makeDeckCard($deck, $oracleA, $defaultA);
        $deckCardA->cardStacks()->attach($stackA->id);

        // 2) available — owned, no pivot row at all
        $oracleB = $this->makeOracleCard('Card B');
        $defaultB = $this->makeDefaultCard($oracleB, $set);
        $this->makeCardStack($user, $defaultB);
        $deckCardB = $this->makeDeckCard($deck, $oracleB, $defaultB);

        // 3) claimed_by_other_deck
        $oracleC = $this->makeOracleCard('Card C');
        $defaultC = $this->makeDefaultCard($oracleC, $set);
        $stackC = $this->makeCardStack($user, $defaultC);
        $otherDeckCardC = $this->makeDeckCard($otherDeck, $oracleC, $defaultC);
        $otherDeckCardC->cardStacks()->attach($stackC->id);
        $deckCardC = $this->makeDeckCard($deck, $oracleC, $defaultC);

        // 4) wrong_printing — own a different printing of the same oracle card
        $oracleD = $this->makeOracleCard('Card D');
        $defaultD1 = $this->makeDefaultCard($oracleD, $set);
        $defaultD2 = $this->makeDefaultCard($oracleD, $set);
        $this->makeCardStack($user, $defaultD2);
        $deckCardD = $this->makeDeckCard($deck, $oracleD, $defaultD1);

        // 5) not_owned — no stacks of this oracle card at all
        $oracleE = $this->makeOracleCard('Card E');
        $defaultE = $this->makeDefaultCard($oracleE, $set);
        $deckCardE = $this->makeDeckCard($deck, $oracleE, $defaultE);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame('claimed_for_this_deck', $statuses[$deckCardA->id]['state']);
        $this->assertSame('available', $statuses[$deckCardB->id]['state']);
        $this->assertSame('claimed_by_other_deck', $statuses[$deckCardC->id]['state']);
        $this->assertSame('wrong_printing', $statuses[$deckCardD->id]['state']);
        $this->assertSame('not_owned', $statuses[$deckCardE->id]['state']);
    }

    #[Test]
    public function partial_coverage_leftover_row_resolves_to_not_owned_not_claimed_for_this_deck(): void
    {
        // Regression: deck wants 4×, user owns 3× of same printing, wizard
        // splits the deck card into a claimed 3-row + leftover 1-row. The
        // leftover row must NOT inherit `claimed_for_this_deck` from its
        // sibling — the resolver previously matched on deck_id only, so any
        // sibling row in the same deck would push the leftover to a green
        // check. Fix scoped the match to the exact deck_card_id.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Erratic Portal');
        $default = $this->makeDefaultCard($oracle);
        $stack = $this->makeCardStack($user, $default, amount: 3);

        $claimedRow = $this->makeDeckCard($deck, $oracle, $default, quantity: 3);
        $leftoverRow = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);
        $claimedRow->cardStacks()->attach($stack->id);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame('claimed_for_this_deck', $statuses[$claimedRow->id]['state']);
        $this->assertSame('not_owned', $statuses[$leftoverRow->id]['state']);
    }

    #[Test]
    public function partial_coverage_leftover_falls_back_to_wrong_printing_when_other_printings_exist(): void
    {
        // Same partial-coverage shape as above, plus a stack of a different
        // printing of the same oracle card. The leftover row should report
        // `wrong_printing` (a swap is actionable) rather than `not_owned`
        // (which would suggest the user has nothing).
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $set = $this->makeSet();
        $oracle = $this->makeOracleCard('Two-Print Card');
        $primary = $this->makeDefaultCard($oracle, $set);
        $alt = $this->makeDefaultCard($oracle, $set);
        $stack = $this->makeCardStack($user, $primary, amount: 3);
        $this->makeCardStack($user, $alt);

        $claimedRow = $this->makeDeckCard($deck, $oracle, $primary, quantity: 3);
        $leftoverRow = $this->makeDeckCard($deck, $oracle, $primary, quantity: 1);
        $claimedRow->cardStacks()->attach($stack->id);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame('claimed_for_this_deck', $statuses[$claimedRow->id]['state']);
        $this->assertSame('wrong_printing', $statuses[$leftoverRow->id]['state']);
    }

    #[Test]
    public function a_card_with_some_copies_claimed_is_partially_claimed_with_the_count(): void
    {
        // One of four copies claimed, three more free in the collection.
        // The claim decides — not the free copies, which would read green.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Brainstorm');
        $default = $this->makeDefaultCard($oracle);
        $claimed = $this->makeCardStack($user, $default, amount: 1);
        $this->makeCardStack($user, $default, amount: 3);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 4);
        $deckCard->cardStacks()->attach($claimed->id);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame(
            ['state' => 'partially_claimed', 'claimed' => 1, 'quantity' => 4, 'deck_name' => null],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function claims_that_together_cover_every_copy_are_claimed_for_this_deck(): void
    {
        // Two stacks of two, neither enough alone: it is their sum that
        // covers the 4-of. A stack bigger than the row reports the row's
        // quantity as claimed, never more.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $set = $this->makeSet();

        $split = $this->makeOracleCard('Split Claims');
        $splitPrinting = $this->makeDefaultCard($split, $set);
        $first = $this->makeCardStack($user, $splitPrinting, amount: 2);
        $second = $this->makeCardStack($user, $splitPrinting, amount: 2);
        $splitRow = $this->makeDeckCard($deck, $split, $splitPrinting, quantity: 4);
        $splitRow->cardStacks()->attach([$first->id, $second->id]);

        $oversized = $this->makeOracleCard('Oversized Claim');
        $oversizedPrinting = $this->makeDefaultCard($oversized, $set);
        $big = $this->makeCardStack($user, $oversizedPrinting, amount: 3);
        $oversizedRow = $this->makeDeckCard($deck, $oversized, $oversizedPrinting, quantity: 2);
        $oversizedRow->cardStacks()->attach($big->id);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame(
            ['state' => 'claimed_for_this_deck', 'claimed' => 4, 'quantity' => 4, 'deck_name' => null],
            $statuses[$splitRow->id]
        );
        $this->assertSame(
            ['state' => 'claimed_for_this_deck', 'claimed' => 2, 'quantity' => 2, 'deck_name' => null],
            $statuses[$oversizedRow->id]
        );
    }

    #[Test]
    public function a_claimed_stack_of_another_printing_counts_as_a_claim(): void
    {
        // "Switch printing" leaves a stack that was already another
        // printing claimed. It still backs the copy — the Unclaimed page
        // does not list it — so the badge must not ask for a printing swap.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $set = $this->makeSet();
        $oracle = $this->makeOracleCard('Reprinted Card');
        $wanted = $this->makeDefaultCard($oracle, $set);
        $other = $this->makeDefaultCard($oracle, $set);
        $stack = $this->makeCardStack($user, $other, amount: 1);
        $deckCard = $this->makeDeckCard($deck, $oracle, $wanted, quantity: 1);
        $deckCard->cardStacks()->attach($stack->id);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame('claimed_for_this_deck', $statuses[$deckCard->id]['state']);
        $this->assertSame(1, $statuses[$deckCard->id]['claimed']);
    }

    #[Test]
    public function a_copy_in_another_decks_deckbox_is_held_by_that_deck(): void
    {
        // No pivot row anywhere, but the only copy lies in the deckbox of
        // another deck: that deck holds it, as planned-deck availability
        // says too. The status names the deck — the one whose box it is,
        // not just any deck with a deckbox.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $elsewhere = $this->makeDeck($user);
        $elsewhere->update(['name' => 'Elsewhere', 'container_id' => $this->makeContainer($user, 'Elsewhere box')->id]);
        $holder = $this->makeDeck($user);
        $holderBox = $this->makeContainer($user, 'Holder box');
        $holder->update(['name' => 'Krenko Goblins', 'container_id' => $holderBox->id]);
        $oracle = $this->makeOracleCard('Goblin Bombardment');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $holderBox, amount: 2);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame(
            ['state' => 'in_other_deckbox', 'claimed' => 0, 'quantity' => 1, 'deck_name' => 'Krenko Goblins'],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function a_copy_in_this_decks_own_deckbox_stays_available(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $ownBox = $this->makeContainer($user, 'Own box');
        $deck->update(['container_id' => $ownBox->id]);
        $oracle = $this->makeOracleCard('Own Box Card');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $ownBox, amount: 1);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $statuses = DeckCollectionStatusService::statusForDeck($deck->fresh());

        $this->assertSame('available', $statuses[$deckCard->id]['state']);
    }

    #[Test]
    public function free_copies_and_explicit_claims_outrank_another_decks_deckbox(): void
    {
        // A free copy beside a boxed one is still available; a copy
        // claimed by another deck beside a boxed one names the claim.
        // A claim of this card beats the box it lies in.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $otherDeck = $this->makeDeck($user);
        $otherBox = $this->makeContainer($user, 'Other box');
        $otherDeck->update(['container_id' => $otherBox->id]);
        $set = $this->makeSet();

        $freeToo = $this->makeOracleCard('Free Too');
        $freeTooPrinting = $this->makeDefaultCard($freeToo, $set);
        $this->makeCardStack($user, $freeTooPrinting, $otherBox);
        $this->makeCardStack($user, $freeTooPrinting);
        $freeTooRow = $this->makeDeckCard($deck, $freeToo, $freeTooPrinting);

        $claimedToo = $this->makeOracleCard('Claimed Too');
        $claimedTooPrinting = $this->makeDefaultCard($claimedToo, $set);
        $this->makeCardStack($user, $claimedTooPrinting, $otherBox);
        $claimedElsewhere = $this->makeCardStack($user, $claimedTooPrinting);
        $this->makeDeckCard($otherDeck, $claimedToo, $claimedTooPrinting)->cardStacks()->attach($claimedElsewhere->id);
        $claimedTooRow = $this->makeDeckCard($deck, $claimedToo, $claimedTooPrinting);

        $boxedClaim = $this->makeOracleCard('Boxed Claim');
        $boxedClaimPrinting = $this->makeDefaultCard($boxedClaim, $set);
        $boxedStack = $this->makeCardStack($user, $boxedClaimPrinting, $otherBox);
        $boxedClaimRow = $this->makeDeckCard($deck, $boxedClaim, $boxedClaimPrinting);
        $boxedClaimRow->cardStacks()->attach($boxedStack->id);

        $statuses = DeckCollectionStatusService::statusForDeck($deck);

        $this->assertSame('available', $statuses[$freeTooRow->id]['state']);
        $this->assertSame('claimed_by_other_deck', $statuses[$claimedTooRow->id]['state']);
        $this->assertSame('claimed_for_this_deck', $statuses[$boxedClaimRow->id]['state']);
    }

    #[Test]
    public function deckboxes_of_other_decks_names_each_box_by_its_deck(): void
    {
        // The implicit hold every reader shares: another deck's box maps
        // to that deck, the excepted deck's own box is absent, and a box
        // two decks share names the first of them by name.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $ownBox = $this->makeContainer($user, 'Own');
        $deck->update(['container_id' => $ownBox->id]);
        $sharedBox = $this->makeContainer($user, 'Shared');
        $zed = $this->makeDeck($user);
        $zed->update(['name' => 'Zed', 'container_id' => $sharedBox->id]);
        $alpha = $this->makeDeck($user);
        $alpha->update(['name' => 'Alpha', 'container_id' => $sharedBox->id]);
        $this->makeDeck($user);

        $this->assertSame(
            [$sharedBox->id => ['deck_id' => $alpha->id, 'deck_name' => 'Alpha']],
            DeckCollectionStatusService::deckboxesOfOtherDecks($user->id, $deck->id)
        );
        $this->assertArrayHasKey($ownBox->id, DeckCollectionStatusService::deckboxesOfOtherDecks($user->id, null));
    }

    // ── implicitStatusForDeck ─────────────────────────────────────────────

    #[Test]
    public function implicit_status_returns_in_deckbox_count_when_all_copies_sit_in_the_decks_container(): void
    {
        $user = User::factory()->create();
        $deckbox = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $oracle = $this->makeOracleCard('Lightning Bolt');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $deckbox, amount: 4);
        $deck = $this->makeDeck($user);
        $deck->update(['container_id' => $deckbox->id]);
        $deckCard = $this->makeDeckCard($deck->fresh(), $oracle, $default, quantity: 4);

        $statuses = DeckCollectionStatusService::implicitStatusForDeck($deck->fresh());

        $this->assertSame(
            ['in_deckbox' => 4, 'elsewhere' => 0, 'missing' => 0],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function implicit_status_partitions_stacks_by_container(): void
    {
        $user = User::factory()->create();
        $deckbox = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $binder = Container::create([
            'user_id' => $user->id,
            'name' => 'Binder',
            'type' => 'binder',
            'sort_order' => 2,
        ]);
        $oracle = $this->makeOracleCard('Brainstorm');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $deckbox, amount: 2);
        $this->makeCardStack($user, $default, $binder, amount: 1);
        $deck = $this->makeDeck($user);
        $deck->update(['container_id' => $deckbox->id]);
        $deckCard = $this->makeDeckCard($deck->fresh(), $oracle, $default, quantity: 4);

        $statuses = DeckCollectionStatusService::implicitStatusForDeck($deck->fresh());

        // Owned 3 (2 here + 1 elsewhere), needed 4 → missing 1.
        $this->assertSame(
            ['in_deckbox' => 2, 'elsewhere' => 1, 'missing' => 1],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function implicit_status_treats_unsorted_stacks_as_elsewhere(): void
    {
        // The deck has a `container_id`; stacks with `container_id = null`
        // (unsorted) belong in `elsewhere`, not `in_deckbox`.
        $user = User::factory()->create();
        $deckbox = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $oracle = $this->makeOracleCard('Counterspell');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, container: null, amount: 2);
        $deck = $this->makeDeck($user);
        $deck->update(['container_id' => $deckbox->id]);
        $deckCard = $this->makeDeckCard($deck->fresh(), $oracle, $default, quantity: 2);

        $statuses = DeckCollectionStatusService::implicitStatusForDeck($deck->fresh());

        $this->assertSame(
            ['in_deckbox' => 0, 'elsewhere' => 2, 'missing' => 0],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function implicit_status_reports_missing_when_no_stacks_match_the_printing(): void
    {
        $user = User::factory()->create();
        $deckbox = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $oracle = $this->makeOracleCard('Mana Drain');
        $default = $this->makeDefaultCard($oracle);
        $deck = $this->makeDeck($user);
        $deck->update(['container_id' => $deckbox->id]);
        $deckCard = $this->makeDeckCard($deck->fresh(), $oracle, $default, quantity: 1);

        $statuses = DeckCollectionStatusService::implicitStatusForDeck($deck->fresh());

        $this->assertSame(
            ['in_deckbox' => 0, 'elsewhere' => 0, 'missing' => 1],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function implicit_status_does_not_count_wrong_printing_copies(): void
    {
        // The user owns a different printing of the same oracle card.
        // Mode B is per-printing — the alt-printing stack must not
        // contribute to either `in_deckbox` or `elsewhere`. (Mode C's
        // wrong_printing status is the actionable hint for this case.)
        $user = User::factory()->create();
        $deckbox = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $set = $this->makeSet();
        $oracle = $this->makeOracleCard('Brainstorm');
        $primary = $this->makeDefaultCard($oracle, $set);
        $alt = $this->makeDefaultCard($oracle, $set);
        $this->makeCardStack($user, $alt, $deckbox, amount: 3);
        $deck = $this->makeDeck($user);
        $deck->update(['container_id' => $deckbox->id]);
        $deckCard = $this->makeDeckCard($deck->fresh(), $oracle, $primary, quantity: 1);

        $statuses = DeckCollectionStatusService::implicitStatusForDeck($deck->fresh());

        $this->assertSame(
            ['in_deckbox' => 0, 'elsewhere' => 0, 'missing' => 1],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function implicit_status_counts_oversized_stacks_at_face_value(): void
    {
        // Deck wants 1× but the user has a 4-stack of the printing in
        // the deckbox. Counting at face value lets the tooltip phrase
        // "all 4 are in this deck's deckbox" — not "1 of 1 here, 3
        // somewhere unseen". Missing clamps to 0.
        $user = User::factory()->create();
        $deckbox = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $oracle = $this->makeOracleCard('Sol Ring');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $deckbox, amount: 4);
        $deck = $this->makeDeck($user);
        $deck->update(['container_id' => $deckbox->id]);
        $deckCard = $this->makeDeckCard($deck->fresh(), $oracle, $default, quantity: 1);

        $statuses = DeckCollectionStatusService::implicitStatusForDeck($deck->fresh());

        $this->assertSame(
            ['in_deckbox' => 4, 'elsewhere' => 0, 'missing' => 0],
            $statuses[$deckCard->id]
        );
    }

    #[Test]
    public function status_for_deck_uses_a_bounded_number_of_queries(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $set = $this->makeSet();

        // Seed 10 deck cards with mixed status to ensure scaling.
        for ($i = 0; $i < 10; $i++) {
            $oracle = $this->makeOracleCard("Card {$i}");
            $default = $this->makeDefaultCard($oracle, $set);
            $this->makeDeckCard($deck, $oracle, $default);
            if ($i % 2 === 0) {
                $this->makeCardStack($user, $default);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        DeckCollectionStatusService::statusForDeck($deck);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Three queries: deck_cards lookup, the other decks' deckboxes and
        // the joined stacks query. Asserting <= 4 to allow connection-level
        // chatter on some drivers.
        $this->assertLessThanOrEqual(4, count($queries));
    }

    // ── availabilityForDeck ───────────────────────────────────────────────

    private function makeContainer(User $user, string $name = 'Deckbox'): Container
    {
        return Container::create([
            'user_id' => $user->id,
            'name' => $name,
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
    }

    #[Test]
    public function availability_is_available_when_the_printing_covers_the_row(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Lightning Bolt');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, amount: 4);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 4);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'available', 'needed' => 4, 'exact' => 4, 'other' => 0, 'blocked' => 0],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_is_partial_when_the_printing_is_short_of_the_quantity(): void
    {
        // Two free copies against a 4-of. Owning *some* is not owning
        // enough — the row still needs buying, so it must not read green.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Brainstorm');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, amount: 2);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 4);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'partial', 'needed' => 4, 'exact' => 2, 'other' => 0, 'blocked' => 0],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_is_partial_when_only_another_printing_is_free(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $set = $this->makeSet();
        $oracle = $this->makeOracleCard('Counterspell');
        $chosen = $this->makeDefaultCard($oracle, $set);
        $alt = $this->makeDefaultCard($oracle, $set);
        $this->makeCardStack($user, $alt, amount: 3);
        $deckCard = $this->makeDeckCard($deck, $oracle, $chosen, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'partial', 'needed' => 1, 'exact' => 0, 'other' => 3, 'blocked' => 0],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_is_unavailable_when_nothing_is_owned(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Mana Drain');
        $default = $this->makeDefaultCard($oracle);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'unavailable', 'needed' => 1, 'exact' => 0, 'other' => 0, 'blocked' => 0],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_excludes_copies_claimed_by_another_deck(): void
    {
        // Explicit hold: the only copy carries a mode-C pivot row to a
        // deck_card of a different deck. `blocked` keeps the count so
        // the tooltip can say "you own it, another deck has it".
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $otherDeck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Sol Ring');
        $default = $this->makeDefaultCard($oracle);
        $stack = $this->makeCardStack($user, $default, amount: 1);
        $otherRow = $this->makeDeckCard($otherDeck, $oracle, $default, quantity: 1);
        $otherRow->cardStacks()->attach($stack->id);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'unavailable', 'needed' => 1, 'exact' => 0, 'other' => 0, 'blocked' => 1],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_excludes_copies_sitting_in_another_decks_deckbox(): void
    {
        // Implicit hold: no pivot row anywhere, but the container is
        // another deck's `container_id`, so the cards are physically
        // spoken for.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $otherDeck = $this->makeDeck($user);
        $otherBox = $this->makeContainer($user, 'Other deckbox');
        $otherDeck->update(['container_id' => $otherBox->id]);
        $oracle = $this->makeOracleCard('Swords to Plowshares');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $otherBox, amount: 2);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'unavailable', 'needed' => 1, 'exact' => 0, 'other' => 0, 'blocked' => 2],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_counts_this_decks_own_claims_and_deckbox_as_free(): void
    {
        // Copies this deck already holds — via its own pivot row or its
        // own deckbox — are the deck's to use. Only *other* decks block.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $ownBox = $this->makeContainer($user, 'This deck');
        $deck->update(['container_id' => $ownBox->id]);
        $set = $this->makeSet();

        $claimed = $this->makeOracleCard('Claimed Card');
        $claimedPrinting = $this->makeDefaultCard($claimed, $set);
        $claimedStack = $this->makeCardStack($user, $claimedPrinting, amount: 1);
        $claimedRow = $this->makeDeckCard($deck->fresh(), $claimed, $claimedPrinting, quantity: 1);
        $claimedRow->cardStacks()->attach($claimedStack->id);

        $boxed = $this->makeOracleCard('Boxed Card');
        $boxedPrinting = $this->makeDefaultCard($boxed, $set);
        $this->makeCardStack($user, $boxedPrinting, $ownBox, amount: 1);
        $boxedRow = $this->makeDeckCard($deck->fresh(), $boxed, $boxedPrinting, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck->fresh());

        $this->assertSame('available', $availability[$claimedRow->id]['state']);
        $this->assertSame('available', $availability[$boxedRow->id]['state']);
        $this->assertSame(0, $availability[$claimedRow->id]['blocked']);
        $this->assertSame(0, $availability[$boxedRow->id]['blocked']);
    }

    #[Test]
    public function availability_reports_blocked_copies_alongside_the_free_ones(): void
    {
        // Mixed pool: one free copy of the printing, three locked away in
        // another deck's deckbox, against a 4-of. State is partial, and
        // `blocked` carries the three so the tooltip can explain where
        // the missing copies went.
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $otherDeck = $this->makeDeck($user);
        $otherBox = $this->makeContainer($user, 'Other deckbox');
        $otherDeck->update(['container_id' => $otherBox->id]);
        $oracle = $this->makeOracleCard('Ponder');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, amount: 1);
        $this->makeCardStack($user, $default, $otherBox, amount: 3);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 4);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame(
            ['state' => 'partial', 'needed' => 4, 'exact' => 1, 'other' => 0, 'blocked' => 3],
            $availability[$deckCard->id]
        );
    }

    #[Test]
    public function availability_ignores_stacks_owned_by_another_user(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Black Lotus');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($stranger, $default, amount: 4);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame('unavailable', $availability[$deckCard->id]['state']);
        $this->assertSame(0, $availability[$deckCard->id]['blocked']);
    }

    #[Test]
    public function availability_ignores_a_container_that_belongs_to_another_users_deck(): void
    {
        // `decks.container_id` is looked up per user. A stranger's deck
        // pointing at a container id must never hold this user's cards.
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $box = $this->makeContainer($user, 'My binder');
        $strangerDeck = $this->makeDeck($stranger);
        $strangerDeck->update(['container_id' => $box->id]);
        $deck = $this->makeDeck($user);
        $oracle = $this->makeOracleCard('Demonic Tutor');
        $default = $this->makeDefaultCard($oracle);
        $this->makeCardStack($user, $default, $box, amount: 1);
        $deckCard = $this->makeDeckCard($deck, $oracle, $default, quantity: 1);

        $availability = DeckCollectionStatusService::availabilityForDeck($deck);

        $this->assertSame('available', $availability[$deckCard->id]['state']);
    }

    #[Test]
    public function availability_returns_an_empty_map_for_an_empty_deck(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);

        $this->assertSame([], DeckCollectionStatusService::availabilityForDeck($deck));
    }

    #[Test]
    public function availability_uses_a_bounded_number_of_queries(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck($user);
        $set = $this->makeSet();

        for ($i = 0; $i < 10; $i++) {
            $oracle = $this->makeOracleCard("Card {$i}");
            $default = $this->makeDefaultCard($oracle, $set);
            $this->makeDeckCard($deck, $oracle, $default);
            if ($i % 2 === 0) {
                $this->makeCardStack($user, $default);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        DeckCollectionStatusService::availabilityForDeck($deck);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Three queries: deck_cards, the other decks' container ids, and
        // the joined stacks read. Asserting <= 4 to allow connection-level
        // chatter on some drivers.
        $this->assertLessThanOrEqual(4, count($queries));
    }
}
