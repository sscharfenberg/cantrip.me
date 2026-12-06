<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

class DataTableService
{
    /** @var int[] */
    private const ALLOWED_PAGE_SIZES = [25, 50, 100];

    private const DEFAULT_PAGE_SIZE = 50;

    private const DEFAULT_SORT_DIR = 'asc';

    /**
     * Build a paginated, sorted, searchable table response array
     * conforming to the frontend TableResponse<T> contract.
     *
     * @param  Builder|HasMany  $query  Base query (with joins/selects already applied).
     * @param  Request  $request  The current HTTP request (reads sort, dir, page, pageSize, search).
     * @param  string[]  $sortable  Whitelist of allowed sort keys.
     * @param  array<string, string>  $sortColumnMap  Maps sort key → actual DB column (e.g. ['name' => 'default_cards.name']).
     * @param  string  $defaultSort  Default sort key.
     * @param  (callable(Builder, string): void)|null  $searchCallback  Optional callback to apply search filtering.
     * @param  callable(mixed): array  $rowMapper  Transforms each Eloquent model into a plain array for the frontend.
     * @param  array<string, string>  $filters  Filters the caller has already applied to `$query`, echoed back so the UI shows what the rows were narrowed by.
     * @return array{rows: array, total: int, page: int, pageSize: int, sort: array{key: string, direction: string}, search: string|null, filters: array<string, string>|null}
     */
    public static function buildResponse(
        Builder|HasMany $query,
        Request $request,
        array $sortable,
        array $sortColumnMap,
        string $defaultSort,
        ?callable $searchCallback,
        callable $rowMapper,
        string $defaultDirection = self::DEFAULT_SORT_DIR,
        array $filters = [],
    ): array {
        $sortKey = $request->input('sort', $defaultSort);
        $sortDir = $request->input('dir', $defaultDirection);

        if (! is_string($sortKey) || ! in_array($sortKey, $sortable, true)) {
            $sortKey = $defaultSort;
        }
        if (! is_string($sortDir) || ! in_array($sortDir, ['asc', 'desc'], true)) {
            $sortDir = self::DEFAULT_SORT_DIR;
        }

        $pageSize = (int) $request->input('pageSize', self::DEFAULT_PAGE_SIZE);
        if (! in_array($pageSize, self::ALLOWED_PAGE_SIZES)) {
            $pageSize = self::DEFAULT_PAGE_SIZE;
        }

        $search = $request->input('search');
        if (! is_string($search)) {
            $search = null;
        }

        if ($search && $searchCallback) {
            $searchCallback($query, $search);
        }

        $sortColumn = $sortColumnMap[$sortKey] ?? $sortKey;

        // The primary key breaks ties: rows sharing a sort value (an import
        // stamps every stack with the same `updated_at`) have no order of
        // their own in Postgres, and LIMIT/OFFSET pages over them could
        // repeat some rows and skip others.
        $query->orderBy($sortColumn, $sortDir)->orderBy($query->getModel()->getQualifiedKeyName());
        $paginator = $query->paginate($pageSize);
        // A page past the end — the last row of the last page was just
        // deleted and the user sent back to it, or an old bookmark — shows
        // the last page that exists instead of an empty table.
        if ($paginator->isEmpty() && $paginator->currentPage() > $paginator->lastPage()) {
            $paginator = $query->paginate($pageSize, page: $paginator->lastPage());
        }

        return [
            'rows' => $paginator->map($rowMapper)->values()->all(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'pageSize' => $pageSize,
            'sort' => ['key' => $sortKey, 'direction' => $sortDir],
            'search' => $search,
            'filters' => $filters === [] ? null : $filters,
        ];
    }
}
