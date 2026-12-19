<?php

namespace Tests\Unit\Services\DeckHistory;

use App\Services\DeckHistory\DeckHistoryDiff;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The deck history's diff on its own: rows in, entries out, no database.
 */
class DeckHistoryDiffTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array{oracle: string, printing: string, zone: string, role: ?string, quantity: int, plan: string, category: ?string, claimed: int, claimedPlans: array<string, int>}
     */
    private static function row(string $card, int $quantity, array $overrides = []): array
    {
        return [
            'oracle' => $card,
            'printing' => "{$card}-1",
            'zone' => 'main',
            'role' => null,
            'quantity' => $quantity,
            'plan' => '1|en|0',
            'category' => null,
            'claimed' => 0,
            'claimedPlans' => [],
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return list<array{0: string, 1: ?string, 2: ?int, 3: array<string, mixed>}>
     */
    private static function diff(array $before, array $after): array
    {
        /** @psalm-suppress ArgumentTypeCoercion */
        return array_map(
            fn (array $change) => [$change['kind']->value, $change['oracle'], $change['quantity'], $change['details']],
            DeckHistoryDiff::between($before, $after),
        );
    }

    #[Test]
    public function identical_snapshots_say_nothing_however_the_rows_are_cut(): void
    {
        $this->assertSame([], self::diff(
            [self::row('bolt', 3)],
            [self::row('bolt', 1), self::row('bolt', 2)],
        ));
    }

    #[Test]
    public function a_move_and_an_addition_in_one_batch_are_told_apart(): void
    {
        $this->assertSame([
            ['zone', 'bolt', 1, ['from' => 'main', 'to' => 'side']],
            ['quantity', 'bolt', 2, ['zone' => 'side']],
        ], self::diff(
            [self::row('bolt', 2)],
            [self::row('bolt', 1), self::row('bolt', 3, ['zone' => 'side'])],
        ));
    }

    #[Test]
    public function a_copy_added_in_another_printing_is_no_printing_change(): void
    {
        $this->assertSame([['quantity', 'bolt', 1, ['zone' => 'main']]], self::diff(
            [self::row('bolt', 1)],
            [self::row('bolt', 1), self::row('bolt', 1, ['printing' => 'bolt-2', 'plan' => '2|de|1'])],
        ));
    }

    #[Test]
    public function a_move_to_another_zone_is_no_group_change(): void
    {
        $this->assertSame([['zone', 'bolt', 1, ['from' => 'main', 'to' => 'side']]], self::diff(
            [self::row('bolt', 1, ['category' => 'burn'])],
            [self::row('bolt', 1, ['zone' => 'side'])],
        ));
    }

    #[Test]
    public function a_group_change_names_the_zone_and_a_missing_group_as_null(): void
    {
        $this->assertSame([['group', 'bolt', 2, ['zone' => 'main', 'from' => 'burn', 'to' => null]]], self::diff(
            [self::row('bolt', 2, ['category' => 'burn'])],
            [self::row('bolt', 2)],
        ));
    }

    #[Test]
    public function a_new_commander_is_one_slot_entry_and_a_former_one_moving_into_the_deck_is_a_move(): void
    {
        $this->assertSame([
            ['role', 'atraxa', null, ['role' => 'commander', 'from' => 'krenko']],
            ['zone', 'krenko', 1, ['from' => 'command', 'to' => 'main']],
        ], self::diff(
            [self::row('krenko', 1, ['zone' => 'command', 'role' => 'commander'])],
            [self::row('krenko', 1), self::row('atraxa', 1, ['zone' => 'command', 'role' => 'commander'])],
        ));
    }

    #[Test]
    public function partners_trading_places_are_two_slot_entries_and_nothing_else(): void
    {
        $this->assertSame([
            ['role', 'tymna', null, ['role' => 'commander', 'from' => 'thrasios']],
            ['role', 'thrasios', null, ['role' => 'partner', 'from' => 'tymna']],
        ], self::diff(
            [self::row('thrasios', 1, ['zone' => 'command', 'role' => 'commander']), self::row('tymna', 1, ['zone' => 'command', 'role' => 'partner'])],
            [self::row('thrasios', 1, ['zone' => 'command', 'role' => 'partner']), self::row('tymna', 1, ['zone' => 'command', 'role' => 'commander'])],
        ));
    }

    #[Test]
    public function a_card_keeping_its_slot_tells_its_command_zone_copies_like_any_other(): void
    {
        $this->assertSame([['printing', 'krenko', 1, ['from' => 'krenko-1', 'to' => 'krenko-2']]], self::diff(
            [self::row('krenko', 1, ['zone' => 'command', 'role' => 'commander'])],
            [self::row('krenko', 1, ['zone' => 'command', 'role' => 'commander', 'printing' => 'krenko-2'])],
        ));
    }

    #[Test]
    public function claims_count_up_and_down(): void
    {
        $this->assertSame([['claims', 'bolt', -1, []]], self::diff(
            [self::row('bolt', 3, ['claimed' => 2])],
            [self::row('bolt', 3, ['claimed' => 1])],
        ));
    }

    #[Test]
    public function claims_count_only_the_rows_own_copies_and_only_when_the_stacks_change(): void
    {
        $this->assertSame([['quantity', 'bolt', 1, ['zone' => 'main']]], self::diff(
            [self::row('bolt', 2, ['claimed' => 5])],
            [self::row('bolt', 3, ['claimed' => 5])],
        ), 'a copy added under a bigger claimed stack is no claim');
        $this->assertSame([['claims', 'bolt', 2, []]], self::diff(
            [self::row('bolt', 2)],
            [self::row('bolt', 2, ['claimed' => 5])],
        ), 'a stack bigger than the row claims the row\'s copies');
    }

    #[Test]
    public function a_claimed_copy_is_told_by_its_stacks_values_the_rest_by_the_plan(): void
    {
        $this->assertSame([['plan', 'bolt', 1, ['from' => '2|de|0', 'to' => '1|en|0']]], self::diff(
            [self::row('bolt', 3, ['claimed' => 1, 'claimedPlans' => ['2|de|0' => 1]])],
            [self::row('bolt', 3, ['claimed' => 1, 'claimedPlans' => ['1|en|0' => 1]])],
        ), 'the claimed stack was edited, the plan was not');
        $this->assertSame([['claims', 'bolt', 1, []]], self::diff(
            [self::row('bolt', 2, ['plan' => '2|de|0'])],
            [self::row('bolt', 2, ['plan' => '2|de|0', 'claimed' => 1, 'claimedPlans' => ['2|de|0' => 1]])],
        ), 'a stack of the planned values claimed: nothing turned');
    }

    #[Test]
    public function each_lost_value_pairs_with_each_gained_one_as_far_as_both_go(): void
    {
        $this->assertSame([
            ['plan', 'bolt', 1, ['from' => '1|en|0', 'to' => '2|en|0']],
            ['plan', 'bolt', 1, ['from' => '1|en|0', 'to' => '1|de|0']],
            ['plan', 'bolt', 1, ['from' => '1|fr|0', 'to' => '1|de|0']],
        ], self::diff(
            [self::row('bolt', 2), self::row('bolt', 1, ['plan' => '1|fr|0'])],
            [self::row('bolt', 1, ['plan' => '2|en|0']), self::row('bolt', 2, ['plan' => '1|de|0'])],
        ));
    }
}
