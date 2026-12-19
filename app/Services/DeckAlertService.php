<?php

namespace App\Services;

use App\Enums\CardFormat;
use App\Enums\DeckAlertKind;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckAlert;
use App\Models\User;
use App\Notifications\DeckAlertsNotification;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Tells a deck's owner what the nightly Scryfall update changed under their deck: a card newly
 * banned or unbanned in the deck's format, a card that joined or left Wizards' Game Changer list
 * (in the formats that use it — Commander).
 *
 * `scryfall:update` reads the changes before its swap, while the live tables and the new build sit
 * side by side ({@see pendingChanges()}), and records them only after the swap committed
 * ({@see record()}) — a run that aborts tells nobody about data that never went live.
 *
 * Only built decks raise alerts, from the cards they play: main deck, sideboard, command zone and
 * companion. A planned deck is not played yet, an archived one no longer, and nothing judges the
 * maybeboard. An alert shows until the owner dismisses it — on the decks page or the deck page,
 * one flag for both — and only while its card is in those zones and the deck in that format.
 *
 * A run that dies between its swap and {@see record()} tells nothing of that night's changes: the
 * next run compares against data that already has them.
 */
class DeckAlertService
{
    /** The zones a built deck plays. */
    public const array ZONES = [DeckZone::Main, DeckZone::Side, DeckZone::Command, DeckZone::Companion];

    /** How many ids one `whereIn` carries — under every driver's bound-parameter limit. */
    private const int CHUNK = 1000;

    /**
     * What the new build changes for the cards of built decks: their bans in the deck's format and
     * their Game Changer flag, live against the new tables.
     *
     * @param  string  $newLegalities  the build's `legalities` table
     * @param  string  $newOracleCards  the build's `oracle_cards` table
     * @return list<array{deck_id: string, oracle_card_id: string, kind: DeckAlertKind, format: CardFormat}>
     */
    public static function pendingChanges(string $newLegalities, string $newOracleCards): array
    {
        $played = DB::table('deck_cards')
            ->join('decks', 'decks.id', '=', 'deck_cards.deck_id')
            ->where('decks.state', DeckState::Built->value)
            ->whereIn('deck_cards.zone', array_map(fn (DeckZone $zone) => $zone->value, self::ZONES))
            ->distinct()
            ->orderBy('deck_cards.deck_id')
            ->orderBy('deck_cards.oracle_card_id')
            ->get(['deck_cards.deck_id', 'deck_cards.oracle_card_id', 'decks.format']);
        if ($played->isEmpty()) {
            return [];
        }

        $oracleIds = $played->pluck('oracle_card_id')->unique()->values();
        $formats = $played->pluck('format')->unique()->values()->all();
        $was = self::legalities('legalities', $oracleIds, $formats);
        $is = self::legalities($newLegalities, $oracleIds, $formats);
        // A build that marks no Game Changer while live does is a glitch, not a list emptied overnight.
        $gameChangersRead = DB::table($newOracleCards)->where('game_changer', true)->exists()
            || ! DB::table('oracle_cards')->where('game_changer', true)->exists();
        $wasGameChanger = self::gameChangers('oracle_cards', $oracleIds);
        $isGameChanger = self::gameChangers($newOracleCards, $oracleIds);

        $changes = [];
        foreach ($played as $row) {
            $format = CardFormat::tryFrom((string) $row->format);
            if ($format === null) {
                continue;
            }
            $change = fn (DeckAlertKind $kind) => [
                'deck_id' => (string) $row->deck_id,
                'oracle_card_id' => (string) $row->oracle_card_id,
                'kind' => $kind,
                'format' => $format,
            ];

            $key = $row->oracle_card_id.'|'.$format->value;
            $kind = self::banChange($was[$key] ?? null, $is[$key] ?? null);
            if ($kind !== null) {
                $changes[] = $change($kind);
            }

            if ($gameChangersRead && $format->rules()->usesGameChangerList()) {
                $id = (string) $row->oracle_card_id;
                $kind = self::direction(isset($wasGameChanger[$id]), isset($isGameChanger[$id]), DeckAlertKind::GameChanger, DeckAlertKind::NoLongerGameChanger);
                if ($kind !== null) {
                    $changes[] = $change($kind);
                }
            }
        }

        return $changes;
    }

    /**
     * Store the changes as alerts, each replacing an alert on the same axis still showing for that
     * deck, card and format — banned last night, unbanned tonight shows only the unban. Then mail
     * every owner who asked for it ({@see mailOwners()}).
     *
     * @param  list<array{deck_id: string, oracle_card_id: string, kind: DeckAlertKind, format: CardFormat}>  $changes
     * @return int how many owners were mailed
     */
    public static function record(array $changes): int
    {
        // The update runs for half an hour: a deck deleted since the changes were read, or a card
        // the build dropped with it, leaves its change out rather than failing the rest.
        /** @var array<string, int> $decks */
        $decks = array_flip(Deck::query()->whereIn('id', array_unique(array_column($changes, 'deck_id')))->pluck('id')->map(fn ($id) => (string) $id)->all());
        /** @var array<string, int> $cards */
        $cards = array_flip(DB::table('oracle_cards')->whereIn('id', array_unique(array_column($changes, 'oracle_card_id')))->pluck('id')->map(fn ($id) => (string) $id)->all());
        $changes = array_values(array_filter(
            $changes,
            fn (array $change) => isset($decks[$change['deck_id']], $cards[$change['oracle_card_id']]),
        ));
        if ($changes === []) {
            return 0;
        }

        $now = now();
        $alerts = DB::transaction(fn () => array_map(function (array $change) use ($now): DeckAlert {
            DeckAlert::query()
                ->where('deck_id', $change['deck_id'])
                ->where('oracle_card_id', $change['oracle_card_id'])
                ->where('format', $change['format']->value)
                ->whereIn('kind', array_map(fn (DeckAlertKind $kind) => $kind->value, $change['kind']->axis()))
                ->whereNull('dismissed_at')
                ->delete();

            return DeckAlert::query()->create([
                'deck_id' => $change['deck_id'],
                'oracle_card_id' => $change['oracle_card_id'],
                'kind' => $change['kind'],
                'format' => $change['format'],
                'created_at' => $now,
            ]);
        }, $changes));

        try {
            return self::mailOwners(collect($alerts));
        } catch (Throwable $e) {
            throw new RuntimeException("the alerts are stored, but mailing their owners failed: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * One mail per owner who switched the mails on, listing every deck of theirs the run touched.
     *
     * Only while `cantrip.deck_alerts.mail` is on — production; staging runs the same update on a
     * copy of production's users and must never mail them. Each mail through `rescue()`: the
     * alerts are stored and shown either way, so a refused mail is reported, not fatal.
     *
     * @param  Collection<int, DeckAlert>  $alerts
     */
    private static function mailOwners(Collection $alerts): int
    {
        if (! config('cantrip.deck_alerts.mail')) {
            return 0;
        }

        $decks = Deck::query()
            ->whereIn('id', $alerts->pluck('deck_id')->unique())
            ->with('user')
            ->get()
            ->keyBy('id');
        $names = DB::table('oracle_cards')
            ->whereIn('id', $alerts->pluck('oracle_card_id')->unique())
            ->pluck('name', 'id');

        // A deck deleted since its alerts were stored has nobody to tell.
        $alerts = $alerts->filter(fn (DeckAlert $alert) => $decks->has($alert->deck_id));

        $mailed = 0;
        foreach ($alerts->groupBy(fn (DeckAlert $alert) => (string) $decks->get($alert->deck_id)?->user_id) as $alertsOfOwner) {
            $owner = $decks->get($alertsOfOwner->first()->deck_id)?->user;
            // Never to an address nobody confirmed — an email change leaves the setting on.
            if (! $owner instanceof User || ! $owner->deck_alert_mails || ! $owner->hasVerifiedEmail()) {
                continue;
            }
            $byDeck = $alertsOfOwner
                ->groupBy('deck_id')
                ->map(fn (Collection $deckAlerts, string $deckId) => [
                    'id' => $deckId,
                    'name' => $decks[$deckId]->name,
                    'changes' => $deckAlerts->map(fn (DeckAlert $alert) => [
                        'kind' => $alert->kind,
                        'format' => $alert->format,
                        'card' => (string) ($names[$alert->oracle_card_id] ?? ''),
                    ])->values()->all(),
                ])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();
            if (rescue(fn () => $owner->notify(new DeckAlertsNotification($byDeck)), false) !== false) {
                $mailed++;
            }
        }

        return $mailed;
    }

    /**
     * The alerts still showing for the user's decks, grouped by deck, decks by name.
     *
     * @return list<array{deck: array{id: string, name: string}, alerts: list<array<string, mixed>>}>
     */
    public static function forUser(User $user): array
    {
        return self::showing(fn ($query) => $query->where('decks.user_id', $user->id))
            ->groupBy('deck_id')
            ->map(fn (Collection $alerts) => [
                'deck' => ['id' => (string) $alerts->first()->deck_id, 'name' => (string) $alerts->first()->deck_name],
                'alerts' => $alerts->map(fn (object $alert) => self::present($alert))->values()->all(),
            ])
            ->sortBy(fn (array $group) => $group['deck']['name'], SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * The alerts still showing for one deck.
     *
     * @return list<array<string, mixed>>
     */
    public static function forDeck(Deck $deck): array
    {
        return self::showing(fn ($query) => $query->where('deck_alerts.deck_id', $deck->id))
            ->map(fn (object $alert) => self::present($alert))
            ->values()
            ->all();
    }

    /**
     * Undismissed alerts of built decks whose card is still in a played zone, newest first, each
     * with the card's name and the image of the printing the deck holds it in (the hover preview).
     *
     * @param  callable(Builder): mixed  $scope
     * @return Collection<int, stdClass>
     */
    private static function showing(callable $scope): Collection
    {
        $zones = array_map(fn (DeckZone $zone) => $zone->value, self::ZONES);
        $query = DB::table('deck_alerts')
            ->join('decks', 'decks.id', '=', 'deck_alerts.deck_id')
            ->join('oracle_cards', 'oracle_cards.id', '=', 'deck_alerts.oracle_card_id')
            ->whereNull('deck_alerts.dismissed_at')
            ->where('decks.state', DeckState::Built->value)
            // An alert about another format than the deck's now has nothing left to say.
            ->whereColumn('deck_alerts.format', 'decks.format')
            ->whereExists(fn ($exists) => $exists
                ->from('deck_cards')
                ->whereColumn('deck_cards.deck_id', 'deck_alerts.deck_id')
                ->whereColumn('deck_cards.oracle_card_id', 'deck_alerts.oracle_card_id')
                ->whereIn('deck_cards.zone', $zones))
            ->select([
                'deck_alerts.id',
                'deck_alerts.deck_id',
                'deck_alerts.oracle_card_id',
                'deck_alerts.kind',
                'deck_alerts.format',
                'deck_alerts.created_at',
                'decks.name as deck_name',
                'oracle_cards.name as card_name',
            ])
            ->selectSub(fn ($image) => $image
                ->from('deck_cards')
                ->join('default_cards', 'default_cards.id', '=', 'deck_cards.default_card_id')
                ->whereColumn('deck_cards.deck_id', 'deck_alerts.deck_id')
                ->whereColumn('deck_cards.oracle_card_id', 'deck_alerts.oracle_card_id')
                ->whereIn('deck_cards.zone', $zones)
                ->orderBy('deck_cards.created_at')
                ->limit(1)
                ->select('default_cards.card_image_0'), 'card_image')
            ->orderByDesc('deck_alerts.created_at')
            ->orderBy('oracle_cards.name');
        $scope($query);

        return $query->get();
    }

    /**
     * One alert as the pages get it.
     *
     * @return array{id: string, kind: string, format: string, card: array{oracle_card_id: string, name: string, image: ?string}, created_at: ?string}
     */
    private static function present(object $alert): array
    {
        return [
            'id' => (string) $alert->id,
            'kind' => (string) $alert->kind,
            'format' => (string) $alert->format,
            'card' => [
                'oracle_card_id' => (string) $alert->oracle_card_id,
                'name' => (string) $alert->card_name,
                'image' => $alert->card_image === null ? null : (string) $alert->card_image,
            ],
            'created_at' => $alert->created_at === null ? null : Carbon::parse((string) $alert->created_at)->toIso8601String(),
        ];
    }

    /**
     * Which way a flag moved: `$on` when it was off and is on, `$off` for the reverse, null when
     * it did not move.
     */
    private static function direction(bool $was, bool $is, DeckAlertKind $on, DeckAlertKind $off): ?DeckAlertKind
    {
        return match (true) {
            ! $was && $is => $on,
            $was && ! $is => $off,
            default => null,
        };
    }

    /**
     * A ban in the deck's format that came or went: banned now and not before, or no longer banned
     * and playable — legal or restricted. A ban that turns into "not legal" (a format rotating, a
     * format Scryfall renames or drops) frees nothing and is told by nobody.
     */
    private static function banChange(?string $was, ?string $is): ?DeckAlertKind
    {
        return match (true) {
            $was !== 'banned' && $is === 'banned' => DeckAlertKind::Banned,
            $was === 'banned' && in_array($is, ['legal', 'restricted'], true) => DeckAlertKind::Unbanned,
            default => null,
        };
    }

    /**
     * `oracle id|format` → the card's legality there.
     *
     * @param  Collection<int, string>  $oracleIds
     * @param  list<string>  $formats
     * @return array<string, string>
     */
    private static function legalities(string $table, Collection $oracleIds, array $formats): array
    {
        $legalities = [];
        foreach ($oracleIds->chunk(self::CHUNK) as $chunk) {
            DB::table($table)
                ->whereIn('oracle_card_id', $chunk->values()->all())
                ->whereIn('format', $formats)
                ->get(['oracle_card_id', 'format', 'legality'])
                ->each(function (object $row) use (&$legalities): void {
                    $legalities[$row->oracle_card_id.'|'.$row->format] = (string) $row->legality;
                });
        }

        return $legalities;
    }

    /**
     * Oracle id → true for every Game Changer among these cards.
     *
     * @param  Collection<int, string>  $oracleIds
     * @return array<string, true>
     */
    private static function gameChangers(string $table, Collection $oracleIds): array
    {
        $gameChangers = [];
        foreach ($oracleIds->chunk(self::CHUNK) as $chunk) {
            DB::table($table)
                ->whereIn('id', $chunk->values()->all())
                ->where('game_changer', true)
                ->pluck('id')
                ->each(function (string $id) use (&$gameChangers): void {
                    $gameChangers[$id] = true;
                });
        }

        return $gameChangers;
    }
}
