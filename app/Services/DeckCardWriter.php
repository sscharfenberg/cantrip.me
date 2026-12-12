<?php

namespace App\Services;

use App\Enums\CardLanguage;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Enums\Finish;
use App\Models\CardStack;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Models\OracleCard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes resolved card rows onto a deck — the write side both deck imports
 * share.
 *
 * The CSV import ({@see DeckCsvImportService}) and the deck list import
 * ({@see DeckList\DeckListImportService}) find their cards very differently
 * — by Scryfall id, by set + collector number, by name — but once every row
 * names an oracle card and a printing, putting them on the deck is the same
 * job: command-zone rows by role, the first companion, everything else into
 * its zone with its custom category, created on first use — each claiming
 * the card stacks it names, where they are still free to claim.
 *
 * Purely additive, like the CSV import always was: nothing on the deck is
 * removed. The caller decides what state the deck is in beforehand.
 */
final class DeckCardWriter
{
    /**
     * Write the rows in one transaction.
     *
     * `role` is `card`, `commander`, `partner`, `signature_spell`,
     * `partner_signature_spell` or `companion`. `card_stack_ids` are the stacks a row asks to claim, in
     * the order it names them; which of them it gets is {@see claim}'s
     * call, for command-zone and companion rows as for every other.
     *
     * `finish` (a label), `language` and `proxy` are the plan for the card's
     * copies ({@see DeckCardCopiesService}); each is optional, and a row
     * without one gets the model's default — English, not a proxy, the
     * printing's first finish. A finish the printing lacks falls back the
     * same way.
     *
     * Each special slot holds one card (`UNIQUE(deck_id, role)`), counting
     * the cards the deck already has; a row whose slot is taken is left out,
     * as a second companion always was, and its index returned in
     * `left_out`. Which slot a plain `commander` row takes is
     * {@see commandZoneRoles}' call.
     *
     * @param  list<array{oracle_card_id: string, default_card_id: string, role: string, is_partner: bool, zone: string, quantity: int, category: string|null, card_stack_ids: list<string>, finish?: string|null, language?: string|null, proxy?: bool|null}>  $rows
     * @return array{imported: int, commanders: int, companion: int, left_out: list<int>}
     */
    public static function write(Deck $deck, array $rows): array
    {
        // The maybeboard is one group of its own, like the sideboard's
        // `side` zone on the deck page: its cards join no custom group.
        foreach ($rows as $i => $row) {
            if ($row['zone'] === DeckZone::Maybe->value) {
                $rows[$i]['category'] = null;
            }
        }

        return DB::transaction(function () use ($deck, $rows): array {
            $categoryMap = self::ensureCategories($deck, $rows);
            $claimable = self::claimableStacks($deck, $rows);

            $imported = 0;
            $commanders = 0;
            $companion = 0;
            $leftOut = [];
            $takenRoles = DeckCard::query()
                ->where('deck_id', $deck->id)
                ->whereNotNull('role')
                ->pluck('role')
                ->map(fn (DeckCardRole $role): string => $role->value)
                ->flip()
                ->all();

            $commandZoneRoles = self::commandZoneRoles($deck, $rows, $takenRoles);

            foreach ($rows as $index => $row) {
                if (array_key_exists($index, $commandZoneRoles)) {
                    $role = $commandZoneRoles[$index];
                    if ($role === null || isset($takenRoles[$role])) {
                        $leftOut[] = $index;

                        continue;
                    }
                    $takenRoles[$role] = true;
                    $deckCard = DeckCard::create([
                        'deck_id' => $deck->id,
                        'oracle_card_id' => $row['oracle_card_id'],
                        'default_card_id' => $row['default_card_id'],
                        'zone' => DeckZone::Command->value,
                        'role' => $role,
                        'quantity' => 1,
                        ...self::plan($row),
                    ]);
                    self::claim($deckCard, $row['card_stack_ids'], $claimable);
                    $commanders++;

                    continue;
                }

                if ($row['role'] === 'companion') {
                    // First companion wins — the deck's own, else the
                    // first row; the others are left out.
                    if (isset($takenRoles[DeckCardRole::Companion->value])) {
                        $leftOut[] = $index;

                        continue;
                    }
                    $takenRoles[DeckCardRole::Companion->value] = true;
                    $deckCard = DeckCard::create([
                        'deck_id' => $deck->id,
                        'oracle_card_id' => $row['oracle_card_id'],
                        'default_card_id' => $row['default_card_id'],
                        'zone' => DeckZone::Companion->value,
                        'role' => DeckCardRole::Companion->value,
                        'quantity' => 1,
                        ...self::plan($row),
                    ]);
                    self::claim($deckCard, $row['card_stack_ids'], $claimable);
                    $companion++;

                    continue;
                }

                $deckCard = DeckCard::create([
                    'deck_id' => $deck->id,
                    'oracle_card_id' => $row['oracle_card_id'],
                    'default_card_id' => $row['default_card_id'],
                    'category_id' => $row['category'] !== null
                        ? ($categoryMap[$row['category']] ?? null)
                        : null,
                    'zone' => $row['zone'],
                    'quantity' => $row['quantity'],
                    ...self::plan($row),
                ]);
                $imported += $row['quantity'];
                self::claim($deckCard, $row['card_stack_ids'], $claimable);
            }

            return [
                'imported' => $imported,
                'commanders' => $commanders,
                'companion' => $companion,
                'left_out' => $leftOut,
            ];
        });
    }

    /**
     * The slot each command-zone row takes, by row index — null leaves the
     * row out because its slot is taken.
     *
     * An explicit `partner`, `signature_spell` or `partner_signature_spell`
     * keeps its role; a partner's signature spell needs a partner, on the
     * deck or in the import, or it belongs to no Oathbreaker. A plain
     * `commander` row — Archidekt calls every command-zone card that, and a
     * cantrip export before roles had `Is Partner` instead — takes the free
     * slot its card fits. Outside Oathbreaker that is the commander, then the
     * partner (`is_partner` asks for the partner straight away). In
     * Oathbreaker the planeswalkers take the commander and partner slots, the
     * other cards the signature spells — a card with no planeswalker in the
     * import becomes the Oathbreaker itself (Rule 0) — and with two
     * Oathbreakers the spells are dealt so that each gets one inside its own
     * colours where the cards allow it, as the list import deals them.
     *
     * @param  list<array{oracle_card_id: string, role: string, is_partner: bool}>  $rows
     * @param  array<string, mixed>  $takenRoles  Roles the deck already holds, as keys.
     * @return array<int, string|null>
     */
    private static function commandZoneRoles(Deck $deck, array $rows, array $takenRoles): array
    {
        $commandZone = array_map(fn (DeckCardRole $role): string => $role->value, DeckCardRole::commandZone());
        $roles = [];
        $holders = [];
        $assign = function (int $index, string $role) use (&$roles, &$holders, $takenRoles, $rows): bool {
            if (isset($takenRoles[$role]) || isset($holders[$role])) {
                return false;
            }
            $roles[$index] = $role;
            $holders[$role] = $rows[$index]['oracle_card_id'];

            return true;
        };

        $plain = [];
        $partnerSpells = [];
        foreach ($rows as $index => $row) {
            if (! in_array($row['role'], $commandZone, true)) {
                continue;
            }
            $roles[$index] = null;
            if ($row['role'] === DeckCardRole::Commander->value) {
                $plain[] = $index;
            } elseif ($row['role'] === DeckCardRole::PartnerSignatureSpell->value) {
                $partnerSpells[] = $index;
            } else {
                $assign($index, $row['role']);
            }
        }

        if (! $deck->format->rules()->hasSignatureSpell()) {
            foreach ($plain as $index) {
                if ($rows[$index]['is_partner'] || ! $assign($index, DeckCardRole::Commander->value)) {
                    $assign($index, DeckCardRole::Partner->value);
                }
            }
        } elseif ($plain !== []) {
            $oracles = OracleCard::query()
                ->with('faces')
                ->whereIn('id', [
                    ...array_map(fn (int $index): string => $rows[$index]['oracle_card_id'], $plain),
                    ...DeckCard::query()->where('deck_id', $deck->id)
                        ->whereIn('role', [DeckCardRole::Commander->value, DeckCardRole::Partner->value])
                        ->pluck('oracle_card_id')->all(),
                    ...array_values($holders),
                ])
                ->get()
                ->keyBy('id');
            $isWalker = fn (int $index): bool => str_contains(
                (string) $oracles->get($rows[$index]['oracle_card_id'])?->faces->firstWhere('face_index', 0)?->type_line,
                'Planeswalker',
            );
            $walkers = array_values(array_filter($plain, $isWalker));
            $spells = array_values(array_diff($plain, $walkers));
            if ($walkers === [] && $spells !== [] && ! isset($takenRoles[DeckCardRole::Commander->value])) {
                $walkers[] = array_shift($spells);
            }
            foreach ($walkers as $index) {
                $assign($index, DeckCardRole::Commander->value) || $assign($index, DeckCardRole::Partner->value);
            }
            self::dealSignatureSpells($deck, $rows, $spells, $oracles, $assign, $holders, $takenRoles);
        }

        $hasPartner = isset($takenRoles[DeckCardRole::Partner->value]) || isset($holders[DeckCardRole::Partner->value]);
        foreach ($partnerSpells as $index) {
            if ($hasPartner) {
                $assign($index, DeckCardRole::PartnerSignatureSpell->value);
            }
        }

        return $roles;
    }

    /**
     * Deal the plain `commander` rows that are no Oathbreaker out over the
     * free signature-spell slots: with both slots open and a partner, the
     * first two that give each Oathbreaker a spell inside its colours; else
     * each slot the first spell that fits its Oathbreaker; whatever is left
     * fills the slots still open, in order, for the deck's legality check to
     * judge.
     *
     * @param  list<array{oracle_card_id: string}>  $rows
     * @param  list<int>  $spells  Row indexes.
     * @param  Collection<string, OracleCard>  $oracles
     * @param  callable(int, string): bool  $assign
     * @param  array<string, string>  $holders  Role → oracle id assigned in this import.
     * @param  array<string, mixed>  $takenRoles
     */
    private static function dealSignatureSpells(Deck $deck, array $rows, array $spells, Collection $oracles, callable $assign, array $holders, array $takenRoles): void
    {
        $existing = DeckCard::query()->where('deck_id', $deck->id)->whereNotNull('role')->pluck('oracle_card_id', 'role')->all();
        $oathbreakerOf = fn (string $role): ?OracleCard => $oracles->get($holders[$role] ?? $existing[$role] ?? '');
        $slots = [];
        foreach ([DeckCardRole::SignatureSpell, DeckCardRole::PartnerSignatureSpell] as $slot) {
            $oathbreaker = $oathbreakerOf($slot->oathbreakerRole()->value);
            if (! isset($takenRoles[$slot->value]) && ($slot === DeckCardRole::SignatureSpell || $oathbreaker !== null)) {
                $slots[$slot->value] = $oathbreaker;
            }
        }
        $fits = fn (int $index, ?OracleCard $oathbreaker): bool => $oathbreaker !== null
            && ($card = $oracles->get($rows[$index]['oracle_card_id'])) !== null
            && CommandZoneService::isSignatureSpellCandidate($card, $oathbreaker->color_identity);

        $deal = [];
        if (count($slots) === 2) {
            [$first, $second] = array_values($slots);
            foreach ($spells as $a) {
                foreach ($spells as $b) {
                    if ($a !== $b && $deal === [] && $fits($a, $first) && $fits($b, $second)) {
                        $deal = array_combine(array_keys($slots), [$a, $b]);
                    }
                }
            }
        }
        foreach ($slots as $slot => $oathbreaker) {
            if (! isset($deal[$slot])) {
                $pick = array_values(array_filter(
                    $spells,
                    fn (int $index): bool => ! in_array($index, $deal, true) && $fits($index, $oathbreaker),
                ))[0] ?? null;
                if ($pick !== null) {
                    $deal[$slot] = $pick;
                }
            }
        }
        foreach ($slots as $slot => $oathbreaker) {
            if (! isset($deal[$slot])) {
                $rest = array_values(array_diff($spells, $deal));
                if ($rest !== []) {
                    $deal[$slot] = $rest[0];
                }
            }
        }
        foreach ($deal as $slot => $index) {
            $assign($index, $slot);
        }
    }

    /**
     * The plan values a row names, as model attributes — absent ones are left
     * to the model's defaults.
     *
     * @param  array{finish?: string|null, language?: string|null, proxy?: bool|null}  $row
     * @return array{finish?: Finish, language?: CardLanguage, proxy?: bool}
     */
    private static function plan(array $row): array
    {
        $plan = [];
        $finish = Finish::fromLabel((string) ($row['finish'] ?? ''));
        if ($finish !== null) {
            $plan['finish'] = $finish;
        }
        $language = CardLanguage::tryFrom((string) ($row['language'] ?? ''));
        if ($language !== null) {
            $plan['language'] = $language;
        }
        if (isset($row['proxy'])) {
            $plan['proxy'] = (bool) $row['proxy'];
        }

        return $plan;
    }

    /**
     * The stacks the rows ask for that a new deck card may claim, keyed by id:
     * the deck owner's, and claimed by no deck card on any deck. A cantrip
     * export names the stacks its deck claims, so without the second rule
     * importing it beside that deck would have both claim the same cards.
     *
     * @param  list<array{card_stack_ids: list<string>}>  $rows
     * @return array<string, CardStack>
     */
    private static function claimableStacks(Deck $deck, array $rows): array
    {
        $ids = array_values(array_unique(array_merge(...array_column($rows, 'card_stack_ids'))));
        if ($ids === []) {
            return [];
        }

        return CardStack::query()
            ->where('user_id', $deck->user_id)
            ->whereIn('id', $ids)
            ->whereDoesntHave('deckCards')
            ->get(['id', 'default_card_id', 'amount'])
            ->keyBy('id')
            ->all();
    }

    /**
     * Claim the stacks a row asks for, in its order: each one that is still
     * claimable (an earlier row of this write may have taken it), of the
     * card's printing and small enough to fit the copies not yet claimed. A
     * stack that would overflow is skipped, never split, and a smaller one
     * after it may still fit; every id passed over is dropped silently, the
     * card itself is written either way. The maybeboard claims nothing: it
     * is no part of the deck.
     *
     * Claims that cover every copy hand the card their finish, language and
     * proxy flag ({@see DeckCardCopiesService::adoptClaimedValues}), as on the
     * other claim flows.
     *
     * @param  list<string>  $stackIds
     * @param  array<string, CardStack>  $claimable  Loses every stack claimed here.
     */
    private static function claim(DeckCard $deckCard, array $stackIds, array &$claimable): void
    {
        if (! $deckCard->zone->isPartOfTheDeck()) {
            return;
        }

        $claimed = [];
        $covered = 0;
        foreach ($stackIds as $id) {
            $stack = $claimable[$id] ?? null;
            if ($stack === null
                || $stack->default_card_id !== $deckCard->default_card_id
                || $covered + $stack->amount > $deckCard->quantity) {
                continue;
            }
            $claimed[] = $id;
            $covered += $stack->amount;
            unset($claimable[$id]);
        }
        if ($claimed === []) {
            return;
        }

        $deckCard->cardStacks()->attach($claimed);
        DeckCardCopiesService::adoptClaimedValues($deckCard);
    }

    /**
     * Ensure every distinct category name referenced in `card`-role
     * rows exists on the deck and return a name → id map. Rows with
     * a null category contribute nothing.
     *
     * Names match ignoring case and accents ({@see categoryKey}): "ramp" in
     * a file joins the deck's "Ramp" instead of becoming a second category
     * next to it, and "Ramp" and "ramp" in one file become one. The match is
     * made here rather than in SQL, which compares text exactly on Postgres.
     *
     * @param  list<array{role: string, category: string|null}>  $rows
     * @return array<string, string>
     */
    private static function ensureCategories(Deck $deck, array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            if ($row['role'] !== 'card') {
                continue;
            }
            $name = $row['category'];
            if ($name !== null) {
                $names[$name] = true;
            }
        }
        if ($names === []) {
            return [];
        }

        $idByKey = [];
        foreach (DeckCategory::query()->where('deck_id', $deck->id)->get(['id', 'name']) as $category) {
            $idByKey[self::categoryKey((string) $category->name)] ??= $category->id;
        }

        $map = [];
        foreach (array_keys($names) as $name) {
            $stored = Str::limit((string) $name, DeckCategory::NAME_MAX, '');
            $key = self::categoryKey($stored);
            $idByKey[$key] ??= DeckCategory::create(['deck_id' => $deck->id, 'name' => $stored])->id;
            $map[$name] = $idByKey[$key];
        }

        return $map;
    }

    /** A category name with case and accents folded: "Zaubersprüche" and "ZAUBERSPRUCHE" are one category. */
    private static function categoryKey(string $name): string
    {
        $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
        $unaccented = preg_replace('/\p{Mn}/u', '', $decomposed === false ? $name : $decomposed);

        return mb_strtolower($unaccented ?? $name);
    }
}
