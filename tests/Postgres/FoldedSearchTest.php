<?php

namespace Tests\Postgres;

use App\Models\Container;
use App\Models\User;
use App\Services\FoldedSearch;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * On Postgres a search box ignores accents as well as case, and still finds
 * `%`, `_` and `\` literally ({@see FoldedSearch::whereContains}) — also
 * where `unaccent()` folds a fullwidth `％` or `＿` into one. The indexed
 * form the card search's `t:` and `o:` use folds the same way.
 */
class FoldedSearchTest extends PostgresTestCase
{
    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function terms(): array
    {
        return [
            'percent' => ['100%', ['100% Foil']],
            'underscore' => ['a_b', ['A_B Binder']],
            'backslash' => ['c\\d', ['C\\D Box']],
            'accent and case' => ['DANDAN', ['Dandân Box']],
            'accented term' => ['dandân', ['Dandân Box']],
            'fullwidth percent, folded to a literal %' => ['100％', ['100% Foil']],
            'fullwidth underscore, folded to a literal _' => ['a＿b', ['A_B Binder']],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('terms')]
    public function a_term_matches_literally_ignoring_case_and_accents(string $term, array $expected): void
    {
        $this->containers();

        $query = DB::table('containers');
        FoldedSearch::whereContains($query, 'name', $term);

        $this->assertSame($expected, $query->orderBy('name')->pluck('name')->all());
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('terms')]
    public function the_indexed_form_matches_the_same_way(string $term, array $expected): void
    {
        $this->containers();

        $query = DB::table('containers');
        FoldedSearch::whereContainsIndexed($query, 'name', $term);

        $this->assertSame($expected, $query->orderBy('name')->pluck('name')->all());
    }

    /**
     * The card search's `t:` and `o:` compare through the expression their
     * trigram indexes are built on; an expression that differs by a cast or
     * a function would leave each search reading every face.
     */
    #[Test]
    public function the_type_line_and_rules_text_searches_can_use_their_trigram_indexes(): void
    {
        DB::statement('SET LOCAL enable_seqscan = off');

        foreach ([
            'oracle_cards' => ['type_line', 'oracle_cards_type_line_trigram_index'],
            'oracle_card_faces' => ['oracle_text', 'oracle_card_faces_oracle_text_trigram_index'],
        ] as $table => [$column, $index]) {
            $query = DB::table($table)->select('id');
            FoldedSearch::whereContainsIndexed($query, $column, 'draw a card');
            $plan = implode("\n", array_column(DB::select('EXPLAIN '.$query->toRawSql()), 'QUERY PLAN'));

            $this->assertStringContainsString($index, $plan, $plan);
        }
    }

    private function containers(): void
    {
        $user = User::factory()->create();
        foreach (['100% Foil', '1000 Foil', 'A_B Binder', 'AxB Binder', 'C\\D Box', 'CxD Box', 'Dandân Box'] as $i => $name) {
            Container::create(['user_id' => $user->id, 'name' => $name, 'type' => 'binder', 'sort_order' => $i + 1]);
        }
    }
}
