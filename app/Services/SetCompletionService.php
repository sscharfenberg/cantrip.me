<?php

namespace App\Services;

use App\Enums\Scryfall\ScryfallSetType;
use App\Models\Set;
use App\Models\User;
use App\Services\Scryfall\MainSetResolver;
use Illuminate\Support\Facades\DB;

/**
 * How complete a user's sets are, in two views:
 *
 * - the **master set**: every paper printing of the set, showcase,
 *   borderless and extended-art variants included;
 * - the **main set**: the set's regular cards, as {@see MainSetResolver}
 *   works them out at import (`default_cards.main_set`), each collector
 *   number one slot ({@see MainSetResolver::slotOf}) — its letter variants
 *   (Unstable's 49a–f) share it, and any of them fills it. A set without
 *   regular cards — a promo set, a masterpiece series — has no main set,
 *   and its set view is the master set (`set` is null).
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
 *     master: Progress,
 *     value: float
 * }
 * @phpstan-type SetPrinting array{
 *     id: string,
 *     name: string,
 *     collector_number: string,
 *     rarity: string,
 *     image: string|null,
 *     image_back: string|null,
 *     owned: int,
 *     proxies: int,
 *     in_set: bool,
 *     missing_in_set: bool
 * }
 */
final class SetCompletionService
{
    /**
     * Whether a set has a completion to show: a paper set, not memorabilia.
     */
    public static function isListed(Set $set): bool
    {
        return ! $set->digital && $set->set_type !== ScryfallSetType::Memorabilia;
    }

    /**
     * Every listed set the user owns a card of, with both views' progress
     * and what the user's copies of it are worth, in their currency and by
     * the collection's rule ({@see ContainerService::unitPriceSql}).
     *
     * @return list<SetRow>
     */
    public static function setsOf(User $user): array
    {
        $slot = self::slotSql();
        $unitPrice = ContainerService::unitPriceSql($user->currency);
        $owned = DB::table('card_stacks')
            ->join('default_cards', 'default_cards.id', '=', 'card_stacks.default_card_id')
            ->join('sets', 'sets.id', '=', 'default_cards.set_id')
            ->where('card_stacks.user_id', $user->id)
            ->where('card_stacks.proxy', false)
            ->where('default_cards.digital', false)
            ->where('sets.digital', false)
            ->where('sets.set_type', '<>', ScryfallSetType::Memorabilia->value)
            ->groupBy('sets.id')
            ->selectRaw("sets.id as id, COUNT(DISTINCT default_cards.id) as master_owned, COUNT(DISTINCT CASE WHEN default_cards.main_set THEN {$slot} END) as set_owned, COALESCE(SUM(card_stacks.amount * {$unitPrice}), 0) as value")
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
            ->selectRaw("sets.id as id, sets.code as code, sets.name as name, sets.path as path, sets.set_type as set_type, sets.released_at as released_at, COUNT(*) as master_total, COUNT(DISTINCT CASE WHEN default_cards.main_set THEN {$slot} END) as set_total")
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
                    'value' => round((float) $mine->value, 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * One set's paper printings in collector-number order, each with the
     * user's copies, and both views' progress.
     *
     * @return array{set: array{code: string, name: string, path: string|null, set_type: string, released_at: string|null}, progress: array{set: Progress|null, master: Progress}, printings: list<SetPrinting>}
     */
    public static function forSet(User $user, Set $set): array
    {
        $rows = DB::table('default_cards')
            ->leftJoin('card_stacks', function ($join) use ($user): void {
                $join->on('card_stacks.default_card_id', '=', 'default_cards.id')
                    ->where('card_stacks.user_id', '=', $user->id);
            })
            ->where('default_cards.set_id', $set->id)
            ->where('default_cards.digital', false)
            ->groupBy('default_cards.id', 'default_cards.name', 'default_cards.collector_number', 'default_cards.rarity', 'default_cards.card_image_0', 'default_cards.card_image_1', 'default_cards.main_set')
            ->selectRaw('default_cards.id as id, default_cards.name as name, default_cards.collector_number as collector_number, default_cards.rarity as rarity, default_cards.card_image_0 as image, default_cards.card_image_1 as image_back, default_cards.main_set as main_set')
            ->selectRaw('COALESCE(SUM(CASE WHEN card_stacks.proxy THEN 0 ELSE card_stacks.amount END), 0) as owned')
            ->selectRaw('COALESCE(SUM(CASE WHEN card_stacks.proxy THEN card_stacks.amount ELSE 0 END), 0) as proxies')
            ->get()
            ->sort(fn (object $a, object $b): int => strnatcmp((string) $a->collector_number, (string) $b->collector_number) ?: strcmp((string) $a->id, (string) $b->id))
            ->values();

        $slots = [];
        $filled = [];
        foreach ($rows as $row) {
            $slot = (bool) $row->main_set ? MainSetResolver::slotOf((string) $row->collector_number) : null;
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
            'image_back' => $row->image_back,
            'owned' => (int) $row->owned,
            'proxies' => (int) $row->proxies,
            'in_set' => $slots[$row->id] !== null,
            'missing_in_set' => $slots[$row->id] !== null && ! isset($filled[$slots[$row->id]]),
        ])->all();
        $setTotal = count(array_unique(array_filter($slots, fn (?string $slot): bool => $slot !== null)));

        return [
            'set' => [
                'code' => $set->code,
                'name' => $set->name,
                'path' => $set->path,
                'set_type' => $set->set_type->value,
                'released_at' => $set->released_at?->toDateString(),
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
     * names its first printing; a set without a main set lists the master
     * set's.
     */
    public static function missingList(User $user, Set $set, string $view): string
    {
        $completion = self::forSet($user, $set);
        $asPrinted = $view === 'set' && $completion['progress']['set'] !== null;

        $lines = [];
        $listedSlots = [];
        foreach ($completion['printings'] as $printing) {
            if ($asPrinted) {
                $slot = MainSetResolver::slotOf($printing['collector_number']);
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
     * {@see MainSetResolver::slotOf} in SQL, over
     * `default_cards.collector_number`: the leading digits without leading
     * zeros, or the whole number where it starts otherwise or holds a
     * hyphen.
     */
    private static function slotSql(): string
    {
        $digits = MainSetResolver::SLOT_DIGITS;
        $number = 'default_cards.collector_number';

        return DB::connection()->getDriverName() === 'pgsql'
            ? "CASE WHEN position('-' in {$number}) = 0 AND {$number} ~ '^[0-9]' THEN CAST(CAST(substring({$number} from '^[0-9]{1,{$digits}}') AS integer) AS text) ELSE {$number} END"
            : "CASE WHEN instr({$number}, '-') = 0 AND {$number} GLOB '[0-9]*' THEN CAST(CAST(substr({$number}, 1, {$digits}) AS INTEGER) AS TEXT) ELSE {$number} END";
    }
}
