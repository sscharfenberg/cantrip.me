<?php

namespace App\Services\DeckHistory;

use App\Enums\CardLanguage;
use App\Enums\DeckCardEventKind;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Models\Deck;
use App\Models\DeckCardEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A deck's history: what each change did to its cards, for its owner.
 *
 * {@see RecordDeckHistory} takes a snapshot of the decks a request may change before and after it
 * and hands both here; {@see DeckHistoryDiff} reads the change card by card, whichever way the
 * request wrote it. One request is one batch, at one time. A batch that only adds or removes
 * copies of one card in one zone joins the entry before it when that is the same card and zone,
 * alone in its batch and at most {@see BURST_MINUTES} old — a burst of +/− is one entry, and one
 * that nets nothing leaves none.
 *
 * Cards are named as they were then; no key points into the Scryfall tables.
 */
final class DeckHistoryService
{
    public const BURST_MINUTES = 5;

    public const PER_PAGE = 50;

    /**
     * A deck's cards as the diff reads them — each row's copies with what is told about them — and
     * the names of its groups.
     *
     * A copy's finish, language and proxy are what the deck page shows: a claimed copy's those of
     * its card stack (`claimedPlans`, the stacks claimed for the row up to its own copies), the
     * rest the row's plan. `claimed` counts the stacks' copies, which a stack bigger than the row
     * can put above the row's own. Without claims — the owner's collection integration off — every
     * copy is planned and none claimed, as the deck page has it.
     *
     * @return array{rows: list<array{oracle: string, printing: string, zone: string, role: ?string, quantity: int, plan: string, category: ?string, claimed: int, claimedPlans: array<string, int>}>, groups: array<string, string>}
     */
    public static function snapshot(string $deckId, bool $withClaims = true): array
    {
        $stacks = [];
        if ($withClaims) {
            DB::table('deck_card_card_stack')
                ->join('card_stacks', 'card_stacks.id', '=', 'deck_card_card_stack.card_stack_id')
                ->join('deck_cards', 'deck_cards.id', '=', 'deck_card_card_stack.deck_card_id')
                ->where('deck_cards.deck_id', $deckId)
                ->orderBy('card_stacks.id')
                ->get(['deck_card_card_stack.deck_card_id', 'card_stacks.amount', 'card_stacks.finish', 'card_stacks.language', 'card_stacks.proxy'])
                ->each(function (object $stack) use (&$stacks): void {
                    $stacks[(string) $stack->deck_card_id][] = [
                        'amount' => (int) $stack->amount,
                        'plan' => self::planKey((int) $stack->finish, (string) $stack->language, (bool) $stack->proxy),
                    ];
                });
        }

        $rows = DB::table('deck_cards')
            ->where('deck_id', $deckId)
            ->get(['id', 'oracle_card_id', 'default_card_id', 'zone', 'role', 'quantity', 'finish', 'language', 'proxy', 'category_id'])
            ->map(function (object $row) use ($stacks) {
                $quantity = (int) $row->quantity;
                $claimed = 0;
                $claimedPlans = [];
                foreach ($stacks[(string) $row->id] ?? [] as $stack) {
                    $covers = min($stack['amount'], $quantity - array_sum($claimedPlans));
                    if ($covers > 0) {
                        $claimedPlans[$stack['plan']] = ($claimedPlans[$stack['plan']] ?? 0) + $covers;
                    }
                    $claimed += $stack['amount'];
                }

                return [
                    'oracle' => (string) $row->oracle_card_id,
                    'printing' => (string) $row->default_card_id,
                    'zone' => (string) $row->zone,
                    'role' => $row->role === null ? null : (string) $row->role,
                    'quantity' => $quantity,
                    'plan' => self::planKey((int) $row->finish, (string) $row->language, (bool) $row->proxy),
                    'category' => $row->category_id === null ? null : (string) $row->category_id,
                    'claimed' => $claimed,
                    'claimedPlans' => $claimedPlans,
                ];
            })
            ->values()
            ->all();

        /** @var array<string, string> $groups */
        $groups = DB::table('deck_categories')->where('deck_id', $deckId)->pluck('name', 'id')->all();

        return ['rows' => $rows, 'groups' => $groups];
    }

    /**
     * Write what changed between the two snapshots as one batch.
     *
     * @param  array{rows: list<array<string, mixed>>, groups: array<string, string>}  $before
     * @param  array{rows: list<array<string, mixed>>, groups: array<string, string>}  $after
     */
    public static function record(string $deckId, array $before, array $after): void
    {
        $changes = DeckHistoryDiff::between($before['rows'], $after['rows']);
        if ($changes === []) {
            return;
        }

        $cardIds = [];
        $printingIds = [];
        foreach ($changes as $change) {
            $cardIds[] = $change['oracle'];
            if ($change['kind'] === DeckCardEventKind::Role) {
                $cardIds[] = $change['details']['from'];
            } elseif ($change['kind'] === DeckCardEventKind::Printing) {
                $printingIds[] = $change['details']['from'];
                $printingIds[] = $change['details']['to'];
            }
        }
        $cardNames = self::cardNames($cardIds);
        $printings = self::printingLabels($printingIds);
        $groups = $after['groups'] + $before['groups'];

        if (count($changes) === 1 && $changes[0]['kind'] === DeckCardEventKind::Quantity && self::joinBurst($deckId, $changes[0])) {
            return;
        }

        $batch = (string) Str::uuid();
        $now = now()->toDateTimeString();
        DB::table('deck_card_events')->insert(array_map(fn (array $change) => [
            'deck_id' => $deckId,
            'batch_id' => $batch,
            'kind' => $change['kind']->value,
            'oracle_card_id' => $change['oracle'],
            'card_name' => $change['oracle'] === null ? null : ($cardNames[$change['oracle']] ?? null),
            'quantity' => $change['quantity'],
            'details' => json_encode(self::details($change, $cardNames, $printings, $groups), JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ], $changes));
    }

    /**
     * The one entry a new deck starts its history with: how it was made and with how many cards.
     *
     * @param  'form'|'csv'|'list'|'duplicate'  $source
     */
    public static function recordCreated(Deck $deck, string $source, ?string $from = null): void
    {
        $count = (int) DB::table('deck_cards')
            ->where('deck_id', $deck->id)
            ->where('zone', '!=', DeckZone::Maybe->value)
            ->sum('quantity');

        DeckCardEvent::query()->create([
            'deck_id' => $deck->id,
            'batch_id' => (string) Str::uuid(),
            'kind' => DeckCardEventKind::Created,
            'quantity' => $count,
            'details' => ['source' => $source, 'from' => $from],
            'created_at' => now(),
        ]);
    }

    /**
     * One page of the history, newest first: the entries before `$before` (an entry id), so that
     * an entry written or folded away between two pages neither repeats nor drops one. Without
     * claims — the owner's collection integration off — no claims entry shows.
     *
     * @return array{events: list<array{id: int, batch: string, kind: string, card: ?array{oracle_card_id: string, name: ?string}, quantity: ?int, details: array<string, mixed>, created_at: ?string}>, next_before: ?int}
     */
    public static function page(Deck $deck, ?int $before, bool $withClaims): array
    {
        $events = DeckCardEvent::query()
            ->where('deck_id', $deck->id)
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->when(! $withClaims, fn ($query) => $query->where('kind', '!=', DeckCardEventKind::Claims->value))
            ->orderByDesc('id')
            ->limit(self::PER_PAGE + 1)
            ->get();
        $more = $events->count() > self::PER_PAGE;
        $events = $events->take(self::PER_PAGE);

        return [
            'events' => $events->map(fn (DeckCardEvent $event) => [
                'id' => $event->id,
                'batch' => $event->batch_id,
                'kind' => $event->kind->value,
                'card' => $event->oracle_card_id === null ? null : [
                    'oracle_card_id' => $event->oracle_card_id,
                    'name' => $event->card_name,
                ],
                'quantity' => $event->quantity,
                'details' => $event->details ?? [],
                'created_at' => $event->created_at?->toIso8601String(),
            ])->values()->all(),
            'next_before' => $more ? $events->last()?->id : null,
        ];
    }

    /**
     * Fold a lone +/− into the deck's newest entry when that is a lone +/− of the same card and
     * zone, at most {@see BURST_MINUTES} old. An entry that nets nothing goes.
     *
     * @param  array{kind: DeckCardEventKind, oracle: ?string, quantity: ?int, details: array<string, mixed>}  $change
     */
    private static function joinBurst(string $deckId, array $change): bool
    {
        $newest = DeckCardEvent::query()->where('deck_id', $deckId)->orderByDesc('id')->first();
        if ($newest === null
            || $newest->kind !== DeckCardEventKind::Quantity
            || $newest->oracle_card_id !== $change['oracle']
            || ($newest->details['zone'] ?? null) !== $change['details']['zone']
            || $newest->created_at === null
            || $newest->created_at->lt(now()->subMinutes(self::BURST_MINUTES))
            || DeckCardEvent::query()->where('deck_id', $deckId)->where('batch_id', $newest->batch_id)->count() !== 1) {
            return false;
        }

        $quantity = (int) $newest->quantity + (int) $change['quantity'];
        if ($quantity === 0) {
            $newest->delete();
        } else {
            $newest->update(['quantity' => $quantity]);
        }

        return true;
    }

    /**
     * What an entry says beyond kind, card and count, with names put to ids: a printing's set and
     * number, a group's name, a plan's values, the card a command-zone slot went from.
     *
     * @param  array{kind: DeckCardEventKind, oracle: ?string, quantity: ?int, details: array<string, mixed>}  $change
     * @param  array<string, string>  $cardNames
     * @param  array<string, array{set: string, number: string}>  $printings
     * @param  array<string, string>  $groups
     * @return array<string, mixed>
     */
    private static function details(array $change, array $cardNames, array $printings, array $groups): array
    {
        $details = $change['details'];

        return match ($change['kind']) {
            DeckCardEventKind::Printing => [
                'from' => $printings[$details['from']] ?? null,
                'to' => $printings[$details['to']] ?? null,
            ],
            DeckCardEventKind::Plan => [
                'from' => self::plan((string) $details['from']),
                'to' => self::plan((string) $details['to']),
            ],
            DeckCardEventKind::Group => [
                'zone' => $details['zone'],
                'from' => $details['from'] === null ? null : ($groups[$details['from']] ?? null),
                'to' => $details['to'] === null ? null : ($groups[$details['to']] ?? null),
            ],
            DeckCardEventKind::Role => [
                'role' => $details['role'],
                'from' => $details['from'] === null ? null : ($cardNames[$details['from']] ?? null),
            ],
            default => $details,
        };
    }

    /**
     * Oracle id → the card's name.
     *
     * @param  list<mixed>  $oracleIds
     * @return array<string, string>
     */
    private static function cardNames(array $oracleIds): array
    {
        $ids = array_values(array_unique(array_filter($oracleIds, fn ($id) => is_string($id) && $id !== '')));
        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> */
        return DB::table('oracle_cards')->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }

    /**
     * Printing id → its set code and collector number.
     *
     * @param  list<mixed>  $printingIds
     * @return array<string, array{set: string, number: string}>
     */
    private static function printingLabels(array $printingIds): array
    {
        $ids = array_values(array_unique(array_filter($printingIds, fn ($id) => is_string($id) && $id !== '')));
        if ($ids === []) {
            return [];
        }

        $labels = [];
        DB::table('default_cards')
            ->join('sets', 'sets.id', '=', 'default_cards.set_id')
            ->whereIn('default_cards.id', $ids)
            ->get(['default_cards.id', 'sets.code', 'default_cards.collector_number'])
            ->each(function (object $row) use (&$labels): void {
                $labels[(string) $row->id] = ['set' => strtoupper((string) $row->code), 'number' => (string) $row->collector_number];
            });

        return $labels;
    }

    private static function planKey(int $finish, string $language, bool $proxy): string
    {
        return $finish.'|'.$language.'|'.($proxy ? '1' : '0');
    }

    /**
     * @return array{finish: ?string, language: string, proxy: bool}
     */
    private static function plan(string $key): array
    {
        [$finish, $language, $proxy] = array_pad(explode('|', $key), 3, '');

        return [
            'finish' => Finish::tryFrom((int) $finish)?->label(),
            'language' => CardLanguage::tryFrom($language)?->value ?? $language,
            'proxy' => $proxy === '1',
        ];
    }
}
