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
 * where `unaccent()` folds a fullwidth `％` or `＿` into one.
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
        $user = User::factory()->create();
        foreach (['100% Foil', '1000 Foil', 'A_B Binder', 'AxB Binder', 'C\\D Box', 'CxD Box', 'Dandân Box'] as $i => $name) {
            Container::create(['user_id' => $user->id, 'name' => $name, 'type' => 'binder', 'sort_order' => $i + 1]);
        }

        $query = DB::table('containers');
        FoldedSearch::whereContains($query, 'name', $term);

        $this->assertSame($expected, $query->orderBy('name')->pluck('name')->all());
    }
}
