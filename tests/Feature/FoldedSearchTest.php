<?php

namespace Tests\Feature;

use App\Models\Container;
use App\Models\User;
use App\Services\FoldedSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A search box finds what was typed, ignoring case: `%`, `_` and `\` are
 * characters to find, not LIKE wildcards ({@see FoldedSearch::whereContains}).
 * The accent folding runs on Postgres only — `tests/Postgres/FoldedSearchTest`.
 */
class FoldedSearchTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function terms(): array
    {
        return [
            'percent' => ['100%', ['100% Foil']],
            'underscore' => ['a_b', ['A_B Binder']],
            'backslash' => ['c\\d', ['C\\D Box']],
            'plain, any case' => ['FOIL', ['100% Foil', '1000 Foil']],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('terms')]
    public function a_term_matches_literally_ignoring_case(string $term, array $expected): void
    {
        $this->containers();

        $this->assertSame($expected, $this->search($term));
    }

    #[Test]
    public function an_or_branch_matches_literally_too(): void
    {
        $this->containers();

        $names = DB::table('containers')
            ->where(function ($query): void {
                FoldedSearch::whereContains($query, 'name', '100%');
                FoldedSearch::orWhereContains($query, 'name', 'a_b');
            })
            ->orderBy('name')
            ->pluck('name')
            ->all();

        $this->assertSame(['100% Foil', 'A_B Binder'], $names);
    }

    private function containers(): void
    {
        $user = User::factory()->create();
        foreach (['100% Foil', '1000 Foil', 'A_B Binder', 'AxB Binder', 'C\\D Box', 'CxD Box'] as $i => $name) {
            Container::create(['user_id' => $user->id, 'name' => $name, 'type' => 'binder', 'sort_order' => $i + 1]);
        }
    }

    /** @return list<string> */
    private function search(string $term): array
    {
        $query = DB::table('containers');
        FoldedSearch::whereContains($query, 'name', $term);

        return $query->orderBy('name')->pluck('name')->all();
    }
}
