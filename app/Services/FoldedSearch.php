<?php

namespace App\Services;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Comparisons for text a user typed, ignoring case (and accents, where the
 * method says so): `dandan` finds Dandân, `HYDRA` finds Hydra, `number:s3`
 * finds collector number S3.
 *
 * Postgres compares text exactly, so plain `=` or `LIKE` would make every one
 * of those come back empty. Accents are folded with `unaccent` — an extension,
 * created by the migration that makes user names case-insensitive — which
 * exists on Postgres only; elsewhere (the SQLite test database) the methods
 * fold case but not accents.
 *
 * A `whereContains` term matches literally: `%`, `_` and `\` in it are
 * characters to find, not LIKE wildcards.
 */
final class FoldedSearch
{
    /**
     * The immutable Postgres function behind {@see whereContainsIndexed}:
     * lower case without accents. The migration
     * `add_trigram_indexes_for_card_search` creates it and builds trigram
     * indexes on it.
     */
    public const FOLD_FUNCTION = 'cantrip_fold';

    /**
     * Constrain `$column` to equal `$value`, ignoring case — for a value typed
     * by hand that is stored in a fixed case, like a collector number (`S3`,
     * `WAR-158`). `lower()` on both sides works on both drivers; SQLite's folds
     * ASCII only, which is all a collector number has.
     */
    public static function whereEqualsIgnoringCase(Builder $query, string $column, string $value): Builder
    {
        return $query->whereRaw('lower('.$query->getGrammar()->wrap($column).') = lower(?)', [$value]);
    }

    /**
     * Constrain `$column` to equal one of `$values`, ignoring case and (on
     * Postgres) accents — a pre-filter for names typed by hand, where PHP then
     * decides which row really matches.
     *
     * @param  list<string>  $values
     */
    public static function whereInIgnoringCaseAndAccents(Builder $query, string $column, array $values): Builder
    {
        if ($values === []) {
            return $query->whereRaw('1 = 0');
        }

        $folded = $query->getConnection()->getDriverName() === 'pgsql'
            ? ['lower(unaccent('.$query->getGrammar()->wrap($column).'::text))', 'lower(unaccent(?))']
            : ['lower('.$query->getGrammar()->wrap($column).')', 'lower(?)'];

        return $query->whereRaw(
            $folded[0].' IN ('.implode(', ', array_fill(0, count($values), $folded[1])).')',
            array_values($values),
        );
    }

    /**
     * Constrain `$column` to contain `$term` literally, ignoring case and
     * accents. On Postgres the term is escaped after `unaccent()`, which
     * folds the fullwidth `％`, `＿` and `＼` into the very characters LIKE
     * would read as wildcards.
     */
    public static function whereContains(Builder $query, string $column, string $term, string $boolean = 'and'): void
    {
        $wrapped = $query->getGrammar()->wrap($column);

        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $query->whereRaw(
                'unaccent('.$wrapped."::text) ILIKE '%' || replace(replace(replace(unaccent(?), '\\', '\\\\'), '%', '\\%'), '_', '\\_') || '%' ESCAPE '\\'",
                [$term],
                $boolean,
            );

            return;
        }

        $query->whereRaw($wrapped." LIKE ? ESCAPE '\\'", ['%'.addcslashes($term, '%_\\').'%'], $boolean);
    }

    /**
     * {@see whereContains()} through {@see FOLD_FUNCTION}, so that Postgres
     * can use a trigram index built on `FOLD_FUNCTION(column)` — the type
     * line and rules text the card search's `t:` and `o:` tokens read. The
     * same folding otherwise: case and accents ignored, the term matched
     * literally.
     */
    public static function whereContainsIndexed(Builder $query, string $column, string $term): void
    {
        if ($query->getConnection()->getDriverName() !== 'pgsql') {
            self::whereContains($query, $column, $term);

            return;
        }

        $fold = self::FOLD_FUNCTION;
        $query->whereRaw(
            $fold.'('.$query->getGrammar()->wrap($column).") LIKE '%' || replace(replace(replace({$fold}(?), '\\', '\\\\'), '%', '\\%'), '_', '\\_') || '%' ESCAPE '\\'",
            [$term],
        );
    }

    /** {@see whereContains()} as an OR branch. */
    public static function orWhereContains(Builder $query, string $column, string $term): void
    {
        self::whereContains($query, $column, $term, 'or');
    }
}
