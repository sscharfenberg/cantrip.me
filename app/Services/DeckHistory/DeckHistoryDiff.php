<?php

namespace App\Services\DeckHistory;

use App\Enums\DeckCardEventKind;
use App\Enums\DeckCardRole;

/**
 * What changed between two snapshots of a deck's cards ({@see DeckHistoryService::snapshot()}),
 * card by card — the deck history's entries before names are put to them.
 *
 * Compares each card's copies, never its rows, so any way the rows were cut and joined in
 * between leaves no trace: a move that merges two rows is one move, a split is nothing, a printing
 * switch is a printing change. Per card, in this order:
 * - Zones: copies one zone lost and another gained are a move; what is left over was added or
 *   removed. A card that took or left a command-zone slot is told by the slot's entry, so its
 *   copies added to or removed from the command zone or the companion slot are not told twice.
 * - Printings, plans (finish, language, proxy: a claimed copy's those of its card stack) and
 *   groups: copies of one value that turned into another. Groups compare within each zone, so a move to another zone is no group change.
 * - Claims: the change in copies claimed from the collection, each row's claims counted up to its
 *   own copies — and only where the stacks claimed changed, so that copies added to or removed
 *   from a row a bigger stack is claimed for are not told as claimed or freed as well.
 *
 * A pure function of its input.
 */
final class DeckHistoryDiff
{
    /** The order zones are read in — moves pair the earliest loss with the earliest gain. */
    private const ZONES = ['main', 'side', 'maybe', 'command', 'companion'];

    /** Zones a command-zone slot's own entry already speaks for. */
    private const SLOT_ZONES = ['command', 'companion'];

    /**
     * @param  list<array{oracle: string, printing: string, zone: string, role: ?string, quantity: int, plan: string, category: ?string, claimed: int, claimedPlans?: array<string, int>}>  $before
     * @param  list<array{oracle: string, printing: string, zone: string, role: ?string, quantity: int, plan: string, category: ?string, claimed: int, claimedPlans?: array<string, int>}>  $after
     * @return list<array{kind: DeckCardEventKind, oracle: ?string, quantity: ?int, details: array<string, mixed>}>
     */
    public static function between(array $before, array $after): array
    {
        $changes = [];

        $slotCards = [];
        $holdersBefore = self::holders($before);
        $holdersAfter = self::holders($after);
        foreach (DeckCardRole::cases() as $role) {
            $from = $holdersBefore[$role->value] ?? null;
            $to = $holdersAfter[$role->value] ?? null;
            if ($from === $to) {
                continue;
            }
            $changes[] = self::change(DeckCardEventKind::Role, $to, null, ['role' => $role->value, 'from' => $from]);
            foreach ([$from, $to] as $card) {
                if ($card !== null) {
                    $slotCards[$card] = true;
                }
            }
        }

        $byCardBefore = self::byCard($before);
        $byCardAfter = self::byCard($after);
        foreach (array_keys($byCardBefore + $byCardAfter) as $card) {
            $card = (string) $card;
            $was = $byCardBefore[$card] ?? [];
            $is = $byCardAfter[$card] ?? [];
            array_push($changes, ...self::zoneChanges($card, $was, $is, isset($slotCards[$card])));

            foreach (self::turned(self::sum($was, 'printing'), self::sum($is, 'printing')) as [$from, $to, $count]) {
                $changes[] = self::change(DeckCardEventKind::Printing, $card, $count, ['from' => $from, 'to' => $to]);
            }
            foreach (self::turned(self::plans($was), self::plans($is)) as [$from, $to, $count]) {
                $changes[] = self::change(DeckCardEventKind::Plan, $card, $count, ['from' => $from, 'to' => $to]);
            }
            foreach (self::ZONES as $zone) {
                $groupsWere = self::sum(self::inZone($was, $zone), 'category');
                $groupsAre = self::sum(self::inZone($is, $zone), 'category');
                foreach (self::turned($groupsWere, $groupsAre) as [$from, $to, $count]) {
                    $changes[] = self::change(DeckCardEventKind::Group, $card, $count, [
                        'zone' => $zone,
                        'from' => $from === '' ? null : $from,
                        'to' => $to === '' ? null : $to,
                    ]);
                }
            }

            $claimed = self::claimedCopies($is) - self::claimedCopies($was);
            if ($claimed !== 0 && array_sum(array_column($is, 'claimed')) !== array_sum(array_column($was, 'claimed'))) {
                $changes[] = self::change(DeckCardEventKind::Claims, $card, $claimed, []);
            }
        }

        return $changes;
    }

    /**
     * Moves between zones, then what was added and removed.
     *
     * @param  list<array<string, mixed>>  $was
     * @param  list<array<string, mixed>>  $is
     * @return list<array{kind: DeckCardEventKind, oracle: ?string, quantity: ?int, details: array<string, mixed>}>
     */
    private static function zoneChanges(string $card, array $was, array $is, bool $changedSlot): array
    {
        $zonesWere = self::sum($was, 'zone');
        $zonesAre = self::sum($is, 'zone');
        $lost = [];
        $gained = [];
        foreach (self::ZONES as $zone) {
            $difference = ($zonesAre[$zone] ?? 0) - ($zonesWere[$zone] ?? 0);
            if ($difference < 0) {
                $lost[$zone] = -$difference;
            } elseif ($difference > 0) {
                $gained[$zone] = $difference;
            }
        }

        $changes = [];
        foreach (array_keys($lost) as $from) {
            foreach (array_keys($gained) as $to) {
                $moved = min($lost[$from], $gained[$to]);
                if ($moved === 0) {
                    continue;
                }
                $changes[] = self::change(DeckCardEventKind::Zone, $card, $moved, ['from' => $from, 'to' => $to]);
                $lost[$from] -= $moved;
                $gained[$to] -= $moved;
            }
        }
        foreach ($gained as $zone => $count) {
            if ($count > 0 && ! ($changedSlot && in_array($zone, self::SLOT_ZONES, true))) {
                $changes[] = self::change(DeckCardEventKind::Quantity, $card, $count, ['zone' => $zone]);
            }
        }
        foreach ($lost as $zone => $count) {
            if ($count > 0 && ! ($changedSlot && in_array($zone, self::SLOT_ZONES, true))) {
                $changes[] = self::change(DeckCardEventKind::Quantity, $card, -$count, ['zone' => $zone]);
            }
        }

        return $changes;
    }

    /**
     * Copies of one value that became another: each value that lost copies paired with each that
     * gained some, in the order the values come, as many as both allow. What stays unpaired came
     * or went with copies added or removed.
     *
     * @param  array<string, int>  $was
     * @param  array<string, int>  $is
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private static function turned(array $was, array $is): array
    {
        $lost = [];
        $gained = [];
        foreach (array_keys($was + $is) as $value) {
            $value = (string) $value;
            $difference = ($is[$value] ?? 0) - ($was[$value] ?? 0);
            if ($difference < 0) {
                $lost[$value] = -$difference;
            } elseif ($difference > 0) {
                $gained[$value] = $difference;
            }
        }

        $turned = [];
        foreach (array_keys($lost) as $from) {
            foreach (array_keys($gained) as $to) {
                $count = min($lost[$from], $gained[$to]);
                if ($count === 0) {
                    continue;
                }
                $turned[] = [(string) $from, (string) $to, $count];
                $lost[$from] -= $count;
                $gained[$to] -= $count;
            }
        }

        return $turned;
    }

    /**
     * Copies per finish, language and proxy: a row's claimed copies by their card stacks', the
     * rest by its plan.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private static function plans(array $rows): array
    {
        $sums = [];
        foreach ($rows as $row) {
            /** @var array<string, int> $claimedPlans */
            $claimedPlans = $row['claimedPlans'] ?? [];
            foreach ($claimedPlans as $plan => $count) {
                $sums[(string) $plan] = ($sums[(string) $plan] ?? 0) + $count;
            }
            $planned = (int) $row['quantity'] - array_sum($claimedPlans);
            if ($planned > 0) {
                $sums[(string) $row['plan']] = ($sums[(string) $row['plan']] ?? 0) + $planned;
            }
        }

        return $sums;
    }

    /**
     * Copies of the rows that their claims cover: a row's claimed stacks, up to its own copies.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function claimedCopies(array $rows): int
    {
        return array_sum(array_map(fn (array $row) => min((int) $row['quantity'], (int) $row['claimed']), $rows));
    }

    /**
     * Copies per value of one column, a null value counted under ''.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private static function sum(array $rows, string $column): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $value = (string) ($row[$column] ?? '');
            $sums[$value] = ($sums[$value] ?? 0) + (int) $row['quantity'];
        }

        return $sums;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function inZone(array $rows, string $zone): array
    {
        return array_values(array_filter($rows, fn (array $row) => $row['zone'] === $zone));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private static function byCard(array $rows): array
    {
        $byCard = [];
        foreach ($rows as $row) {
            $byCard[(string) $row['oracle']][] = $row;
        }

        return $byCard;
    }

    /**
     * Role → the card holding it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private static function holders(array $rows): array
    {
        $holders = [];
        foreach ($rows as $row) {
            if ($row['role'] !== null) {
                $holders[(string) $row['role']] = (string) $row['oracle'];
            }
        }

        return $holders;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array{kind: DeckCardEventKind, oracle: ?string, quantity: ?int, details: array<string, mixed>}
     */
    private static function change(DeckCardEventKind $kind, ?string $card, ?int $quantity, array $details): array
    {
        return ['kind' => $kind, 'oracle' => $card, 'quantity' => $quantity, 'details' => $details];
    }
}
