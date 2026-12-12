<?php

namespace App\Services;

use App\Enums\Scryfall\ScryfallSetType;
use App\Models\Set;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * How complete a user's sets are, in two views:
 *
 * - the **master set**: every paper printing of the set, showcase,
 *   borderless and extended-art variants included;
 * - the **set** as printed: the collector numbers 1 to the set's printed
 *   size, each number one slot — its letter variants (Unfinity's 200a–f)
 *   share it, and any of them fills it. Scryfall knows the printed size of
 *   about one set in six; for every other set the set view is the master
 *   set (`set` is null).
 *
 * A card is owned in any finish and language; proxies are not. Digital
 * sets and memorabilia are no sets to complete, and a paper set's digital
 * printings no part of it. Token, promo and other child sets count on
 * their own.
 *
 * @phpstan-type Progress array{owned: int, total: int}
 * @phpstan-type SetRow array{
 *     code: string,
 *     name: string,
 *     path: string|null,
 *     set_type: string,
 *     released_at: string|null,
 *     set: Progress|null,
 *     master: Progress
 * }
 * @phpstan-type SetPrinting array{
 *     id: string,
 *     name: string,
 *     collector_number: string,
 *     rarity: string,
 *     image: string|null,
 *     owned: int,
 *     proxies: int,
 *     in_set: bool,
 *     missing_in_set: bool
 * }
 */
final class SetCompletionService
{
    /** The longest collector-number prefix read as a slot. */
    private const SLOT_DIGITS = 6;

    /**
     * Whether a set has a completion to show: a paper set, not memorabilia.
     */
    public static function isListed(Set $set): bool
    {
        return ! $set->digital && $set->set_type !== ScryfallSetType::Memorabilia;
    }

    /**
     * Every listed set the user owns a card of, with both views' progress.
     *
     * @return list<SetRow>
     */
    public static function setsOf(User $user): array
    {
        $slot = self::slotSql();
        $owned = DB::table('card_stacks')
            ->join('default_cards', 'default_cards.id', '=', 'card_stacks.default_card_id')
            ->join('sets', 'sets.id', '=', 'default_cards.set_id')
            ->where('card_stacks.user_id', $user->id)
            ->where('card_stacks.proxy', false)
            ->where('default_cards.digital', false)
            ->where('sets.digital', false)
            ->where('sets.set_type', '<>', ScryfallSetType::Memorabilia->value)
            ->groupBy('sets.id')
            ->selectRaw("sets.id as id, COUNT(DISTINCT default_cards.id) as master_owned, COUNT(DISTINCT {$slot}) as set_owned")
            ->get()
            ->keyBy('id');
        if ($owned->isEmpty()) {
            return [];
        }

        return DB::table('default_cards')
            ->join('sets', 'sets.id', '=', 'default_cards.set_id')
            ->whereIn('sets.id', $owned->keys()->all())
            ->where('default_cards.digital', false)
            ->groupBy('sets.id', 'sets.code', 'sets.name', 'sets.path', 'sets.set_type', 'sets.released_at')
            ->selectRaw("sets.id as id, sets.code as code, sets.name as name, sets.path as path, sets.set_type as set_type, sets.released_at as released_at, COUNT(*) as master_total, COUNT(DISTINCT {$slot}) as set_total")
            ->orderBy('sets.name')
            ->get()
            ->map(function (object $row) use ($owned): array {
                $mine = $owned[$row->id];

                return [
                    'code' => (string) $row->code,
                    'name' => (string) $row->name,
                    'path' => $row->path,
                    'set_type' => (string) $row->set_type,
                    'released_at' => $row->released_at === null ? null : substr((string) $row->released_at, 0, 10),
                    'set' => (int) $row->set_total > 0 ? ['owned' => (int) $mine->set_owned, 'total' => (int) $row->set_total] : null,
                    'master' => ['owned' => (int) $mine->master_owned, 'total' => (int) $row->master_total],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * One set's paper printings in collector-number order, each with the
     * user's copies, and both views' progress.
     *
     * @return array{set: array{code: string, name: string, path: string|null, set_type: string, released_at: string|null, printed_size: int|null}, progress: array{set: Progress|null, master: Progress}, printings: list<SetPrinting>}
     */
    public static function forSet(User $user, Set $set): array
    {
        $printedSize = (int) $set->printed_size > 0 ? (int) $set->printed_size : null;
        $rows = DB::table('default_cards')
            ->leftJoin('card_stacks', function ($join) use ($user): void {
                $join->on('card_stacks.default_card_id', '=', 'default_cards.id')
                    ->where('card_stacks.user_id', '=', $user->id);
            })
            ->where('default_cards.set_id', $set->id)
            ->where('default_cards.digital', false)
            ->groupBy('default_cards.id', 'default_cards.name', 'default_cards.collector_number', 'default_cards.rarity', 'default_cards.card_image_0')
            ->selectRaw('default_cards.id as id, default_cards.name as name, default_cards.collector_number as collector_number, default_cards.rarity as rarity, default_cards.card_image_0 as image')
            ->selectRaw('COALESCE(SUM(CASE WHEN card_stacks.proxy THEN 0 ELSE card_stacks.amount END), 0) as owned')
            ->selectRaw('COALESCE(SUM(CASE WHEN card_stacks.proxy THEN card_stacks.amount ELSE 0 END), 0) as proxies')
            ->get()
            ->sort(fn (object $a, object $b): int => strnatcmp((string) $a->collector_number, (string) $b->collector_number) ?: strcmp((string) $a->id, (string) $b->id))
            ->values();

        $slots = [];
        $filled = [];
        foreach ($rows as $row) {
            $slot = self::slotOf((string) $row->collector_number, $printedSize);
            $slots[$row->id] = $slot;
            if ($slot !== null && (int) $row->owned > 0) {
                $filled[$slot] = true;
            }
        }

        $printings = $rows->map(fn (object $row): array => [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'collector_number' => (string) $row->collector_number,
            'rarity' => (string) $row->rarity,
            'image' => $row->image,
            'owned' => (int) $row->owned,
            'proxies' => (int) $row->proxies,
            'in_set' => $slots[$row->id] !== null,
            'missing_in_set' => $slots[$row->id] !== null && ! isset($filled[$slots[$row->id]]),
        ])->all();
        $setTotal = count(array_unique(array_filter($slots, fn (?int $slot): bool => $slot !== null)));

        return [
            'set' => [
                'code' => $set->code,
                'name' => $set->name,
                'path' => $set->path,
                'set_type' => $set->set_type->value,
                'released_at' => $set->released_at?->toDateString(),
                'printed_size' => $printedSize,
            ],
            'progress' => [
                'set' => $setTotal > 0 ? ['owned' => count($filled), 'total' => $setTotal] : null,
                'master' => [
                    'owned' => count(array_filter($printings, fn (array $printing): bool => $printing['owned'] > 0)),
                    'total' => count($printings),
                ],
            ],
            'printings' => $printings,
        ];
    }

    /**
     * The missing cards of a set as a card list a shop or a deck site reads,
     * one line each: `1 Name (CODE) number`. In the set view a slot missing
     * names its first printing; a set without a printed size lists the
     * master set's.
     */
    public static function missingList(User $user, Set $set, string $view): string
    {
        $completion = self::forSet($user, $set);
        $asPrinted = $view === 'set' && $completion['progress']['set'] !== null;

        $lines = [];
        $listedSlots = [];
        foreach ($completion['printings'] as $printing) {
            if ($asPrinted) {
                $slot = self::slotOf($printing['collector_number'], $completion['set']['printed_size']);
                if (! $printing['missing_in_set'] || isset($listedSlots[$slot])) {
                    continue;
                }
                $listedSlots[$slot] = true;
            } elseif ($printing['owned'] > 0) {
                continue;
            }
            $lines[] = "1 {$printing['name']} (".strtoupper($set->code).") {$printing['collector_number']}";
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /**
     * The slot a collector number fills: its leading number, when it lies
     * between 1 and the printed size.
     */
    private static function slotOf(string $collectorNumber, ?int $printedSize): ?int
    {
        if ($printedSize === null || preg_match('/^[0-9]{1,'.self::SLOT_DIGITS.'}/', $collectorNumber, $match) !== 1) {
            return null;
        }
        $number = (int) $match[0];

        return $number >= 1 && $number <= $printedSize ? $number : null;
    }

    /**
     * {@see slotOf} in SQL, over `default_cards.collector_number` and
     * `sets.printed_size`; NULL for a printing outside the set as printed.
     */
    private static function slotSql(): string
    {
        $leading = DB::connection()->getDriverName() === 'pgsql'
            ? "CAST(substring(default_cards.collector_number from '^[0-9]{1,".self::SLOT_DIGITS."}') AS integer)"
            : "CASE WHEN default_cards.collector_number GLOB '[0-9]*' THEN CAST(substr(default_cards.collector_number, 1, ".self::SLOT_DIGITS.') AS INTEGER) END';

        return "CASE WHEN sets.printed_size > 0 AND {$leading} BETWEEN 1 AND sets.printed_size THEN {$leading} END";
    }
}
