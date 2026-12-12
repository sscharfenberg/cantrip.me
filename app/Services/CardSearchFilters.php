<?php

namespace App\Services;

use App\Enums\Scryfall\ScryfallCardLayout;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The card tokens of a search ({@see CardSearchParser}: `t:`, `o:`, `mv`,
 * `r:`, `c:`, `id:`, and a negated `set:` or `cn:`) as constraints on a
 * query whose rows carry an oracle card id — oracle cards, printings or card
 * stacks alike.
 *
 * Each card token is a subquery on the card's own tables, so one method
 * serves every search box whatever its query is rooted at, and a negated
 * token is simply its `NOT`: the subquery answers for the card id, never
 * NULL, so a card without the column's value (a colourless card's NULL
 * colours) lands on the right side. `t:` and `o:` compare through the
 * trigram-indexed expression ({@see FoldedSearch::whereContainsIndexed}); a
 * colour token is one grouped subquery ({@see colorComparison}).
 *
 * Rarity, set and collector number belong to a printing. A query of
 * printings or card stacks names the printing's table (`$printingTable`),
 * and the row's own printing must match. A query of oracle cards passes
 * null, and the card needs one printing that matches all of them — a
 * negated token included: `-r:common` keeps a card with an uncommon
 * printing, as a search of its printings would find that one.
 *
 * @phpstan-import-type CardFilter from CardSearchParser
 * @phpstan-import-type ParsedSearch from CardSearchParser
 */
final class CardSearchFilters
{
    /** The tokens that judge a printing rather than the card. */
    private const PRINTING_FIELDS = ['rarity', 'set', 'number'];

    /**
     * Every token of a parsed search as filters, `set:` and `cn:` among the
     * printing tokens: a query of oracle cards that passes these to
     * {@see apply} holds one printing to all of them — `set:mh2 r:mythic` is
     * a mythic MH2 printing, not an MH2 printing and a mythic one elsewhere.
     *
     * @param  ParsedSearch  $parsed
     * @return list<CardFilter>
     */
    public static function of(array $parsed): array
    {
        $filters = $parsed['filters'];
        if ($parsed['set_code'] !== null) {
            $filters[] = ['field' => 'set', 'negated' => false, 'operator' => ':', 'value' => $parsed['set_code']];
        }
        if ($parsed['collector_number'] !== null) {
            $filters[] = ['field' => 'number', 'negated' => false, 'operator' => ':', 'value' => $parsed['collector_number']];
        }

        return $filters;
    }

    /**
     * @param  list<CardFilter>  $filters
     */
    public static function apply(Builder $query, array $filters, string $oracleIdColumn, ?string $printingTable = null): void
    {
        $printingFilters = [];
        foreach ($filters as $filter) {
            if (in_array($filter['field'], self::PRINTING_FIELDS, true)) {
                $printingFilters[] = $filter;

                continue;
            }
            $constrain = fn (Builder $q) => self::constrain($q, $filter, $oracleIdColumn);
            $filter['negated'] ? $query->whereNot($constrain) : $query->where($constrain);
        }

        if ($printingTable !== null) {
            self::applyPrinting($query, $printingFilters, $printingTable);
        } elseif ($printingFilters !== []) {
            // OFFSET 0 keeps Postgres from turning the check into a join that
            // starts from all ~120 000 printings and judges every card's name
            // after it: as a check per card it runs only for the cards the
            // rest of the query lets through (`sol -set:c21` 630 ms, not 990).
            $query->whereExists(function (QueryBuilder $printing) use ($printingFilters, $oracleIdColumn): void {
                $printing->selectRaw('1')
                    ->from('default_cards as search_printing')
                    ->whereColumn('search_printing.oracle_id', $oracleIdColumn);
                if ($printing->getConnection()->getDriverName() === 'pgsql') {
                    $printing->offset(0);
                }
                self::applyPrinting($printing, $printingFilters, 'search_printing');
            });
        }
    }

    /**
     * Only the printing tokens of `$filters`.
     *
     * @param  list<CardFilter>  $filters
     * @return list<CardFilter>
     */
    public static function printingFilters(array $filters): array
    {
        return array_values(array_filter($filters, fn (array $filter): bool => in_array($filter['field'], self::PRINTING_FIELDS, true)));
    }

    /**
     * Only the printing tokens, on the printing's own columns — the second
     * phase of a search whose first phase already held the oracle cards to
     * every token, the printing tokens as "a printing of the card".
     *
     * @param  list<CardFilter>  $filters
     */
    public static function applyPrinting(Builder $query, array $filters, string $printingTable): void
    {
        foreach ($filters as $filter) {
            if (in_array($filter['field'], self::PRINTING_FIELDS, true)) {
                self::wherePrinting($query, $filter, $printingTable);
            }
        }
    }

    /**
     * @param  CardFilter  $filter
     */
    private static function wherePrinting(Builder $query, array $filter, string $printingTable): void
    {
        $constrain = fn (Builder $q) => match ($filter['field']) {
            'rarity' => $q->whereIn("{$printingTable}.rarity", (array) $filter['value']),
            'set' => $q->whereIn("{$printingTable}.set_id", fn (QueryBuilder $sets) => $sets->select('id')
                ->from('sets')
                ->where('code', (string) $filter['value'])),
            'number' => FoldedSearch::whereEqualsIgnoringCase($q, "{$printingTable}.collector_number", (string) $filter['value']),
        };
        $filter['negated'] ? $query->whereNot($constrain) : $query->where($constrain);
    }

    /**
     * @param  CardFilter  $filter
     */
    private static function constrain(Builder $query, array $filter, string $oracleIdColumn): void
    {
        match ($filter['field']) {
            'type' => self::whereCard($query, $oracleIdColumn, fn (QueryBuilder $card) => FoldedSearch::whereContainsIndexed($card, 'search_oracle.type_line', (string) $filter['value'])),
            'oracle' => $query->whereExists(fn (QueryBuilder $face) => $face->selectRaw('1')
                ->from('oracle_card_faces as search_face')
                ->whereColumn('search_face.oracle_card_id', $oracleIdColumn)
                ->where(fn (QueryBuilder $q) => FoldedSearch::whereContainsIndexed($q, 'search_face.oracle_text', (string) $filter['value']))),
            'mv' => self::whereCard($query, $oracleIdColumn, fn (QueryBuilder $card) => $card->where('search_oracle.cmc', $filter['operator'] === '!=' ? '<>' : $filter['operator'], $filter['value'])),
            'identity' => $query->whereIn($oracleIdColumn, fn (QueryBuilder $cards) => $cards->select('search_oracle.id')
                ->from('oracle_cards as search_oracle')
                ->whereRaw(self::colorComparison(
                    (string) $filter['operator'],
                    (string) $filter['value'],
                    fn (string $color): string => "COALESCE(search_oracle.color_identity, '') LIKE '%{$color}%'",
                ))),
            'color' => $query->whereIn($oracleIdColumn, fn (QueryBuilder $faces) => $faces->select('search_face.oracle_card_id')
                ->from('oracle_card_faces as search_face')
                ->join('oracle_cards as search_card', 'search_card.id', '=', 'search_face.oracle_card_id')
                ->groupBy('search_face.oracle_card_id', 'search_card.layout')
                ->havingRaw(self::colorComparison(
                    (string) $filter['operator'],
                    (string) $filter['value'],
                    fn (string $color): string => self::faceColorsInclude($color),
                ))),
        };
    }

    /**
     * Whether a card's faces, grouped by card, include `$color` (a WUBRG
     * letter). A double-faced card's faces carry their colours, and the card
     * has those of all its faces. A split, flip, adventure or prepare card's
     * faces carry none — Scryfall keeps its colours on the card — so they
     * are read from the faces' mana costs. A card of one face without
     * colours is colourless whatever its cost: devoid.
     */
    private static function faceColorsInclude(string $color): string
    {
        $doubleFaced = "'".implode("', '", ScryfallCardLayout::DOUBLE_FACED)."'";
        $fromCosts = "COUNT(*) > 1 AND COUNT(search_face.colors) = 0 AND search_card.layout NOT IN ({$doubleFaced})";

        return "(CASE WHEN {$fromCosts}"
            ." THEN MAX(CASE WHEN search_face.mana_cost LIKE '%{$color}%' THEN 1 ELSE 0 END)"
            ." ELSE MAX(CASE WHEN search_face.colors LIKE '%{$color}%' THEN 1 ELSE 0 END) END) = 1";
    }

    /**
     * Constrain the row's oracle card through `$constrain`, which reads it as
     * `search_oracle`.
     *
     * @param  callable(QueryBuilder): mixed  $constrain
     */
    private static function whereCard(Builder $query, string $oracleIdColumn, callable $constrain): void
    {
        $query->whereExists(function (QueryBuilder $card) use ($oracleIdColumn, $constrain): void {
            $card->selectRaw('1')
                ->from('oracle_cards as search_oracle')
                ->whereColumn('search_oracle.id', $oracleIdColumn);
            $constrain($card);
        });
    }

    /**
     * A colour comparison as Scryfall reads it, as one SQL condition over
     * `$has`, the condition that one colour is present: `>=` at least these
     * colours, `<=` none but these, `=` exactly these, `<` / `>` the strict
     * forms, `!=` anything but exactly these. `M` is two colours or more; an
     * empty set is colourless.
     *
     * One condition per token, over one uncorrelated subquery — the faces
     * grouped by card for colours, since a card's colours are those of all
     * its faces — rather than a subquery per colour: `c:m` alone would
     * otherwise be twenty correlated subqueries, run for every card. The
     * colours are the parser's WUBRG letters, never typed text.
     *
     * @param  callable(string): string  $has
     */
    private static function colorComparison(string $operator, string $colors, callable $has): string
    {
        if ($colors === 'M') {
            return '('.implode(' + ', array_map(fn (string $color): string => "(CASE WHEN {$has($color)} THEN 1 ELSE 0 END)", CardSearchParser::COLORS)).') >= 2';
        }

        $letters = $colors === '' ? [] : str_split($colors);
        $wanted = array_map($has, $letters);
        $others = array_map(
            fn (string $color): string => 'NOT ('.$has($color).')',
            array_values(array_diff(CardSearchParser::COLORS, $letters)),
        );
        $all = $wanted === [] ? '1 = 1' : implode(' AND ', $wanted);
        $noOther = $others === [] ? '1 = 1' : implode(' AND ', $others);
        $someOther = $others === [] ? '1 = 0' : 'NOT ('.$noOther.')';

        return match ($operator) {
            '>=' => "({$all})",
            '<=' => "({$noOther})",
            '=' => "({$all} AND {$noOther})",
            '!=' => "NOT ({$all} AND {$noOther})",
            '<' => "({$noOther} AND NOT ({$all}))",
            '>' => "({$all} AND {$someOther})",
        };
    }
}
