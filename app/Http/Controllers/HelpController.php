<?php

namespace App\Http\Controllers;

use App\Contracts\CsvRowMapper;
use App\Contracts\DeckCsvRowMapper;
use App\Enums\CardCondition;
use App\Enums\CardLanguage;
use App\Enums\DeckCardRole;
use App\Enums\DeckImportSource;
use App\Enums\DeckSite;
use App\Enums\Finish;
use App\Enums\ImportSource;
use App\Http\Requests\Decks\ParseDeckListRequest;
use App\Providers\AppServiceProvider;
use App\Services\DeckCsvMappers\CantripDeckMapper;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public help pages under /help, readable without an account.
 */
class HelpController extends Controller
{
    /**
     * The public deck API: how to read a public deck as JSON (docs/api.md
     * holds the same for the repository — change both together).
     */
    public function api(): Response
    {
        return Inertia::render('Guest/Help/ApiHelp', [
            'baseUrl' => url('/api/v1'),
            'perMinute' => AppServiceProvider::PUBLIC_API_PER_MINUTE,
        ]);
    }

    /**
     * Importing a collection or a deck: what each import reads, how to export
     * it from each app, and what becomes of a row that does not come through.
     * The columns come from the mappers, so the page lists what they read.
     */
    public function import(): Response
    {
        $refused = array_filter(DeckSite::cases(), fn (DeckSite $site): bool => ! $site->readable());
        $refusedLabels = array_map(fn (DeckSite $site): string => $site->label(), $refused);
        sort($refusedLabels);

        return Inertia::render('Guest/Help/ImportHelp', [
            'collectionSources' => array_map(
                fn (ImportSource $source): array => ['source' => $source->value, 'columns' => self::columns($source->mapper())],
                ImportSource::cases(),
            ),
            'deckSources' => array_map(
                fn (DeckImportSource $source): array => ['source' => $source->value, 'columns' => self::columns($source->mapper())],
                DeckImportSource::cases(),
            ),
            'deckSites' => DeckSite::readableLabels(),
            'refusedSites' => $refusedLabels,
            'values' => [
                'condition' => array_map(fn (CardCondition $condition): string => $condition->value, CardCondition::cases()),
                'language' => array_map(fn (CardLanguage $language): string => $language->value, CardLanguage::cases()),
                'finish' => array_map(fn (Finish $finish): string => $finish->label(), Finish::cases()),
                'role' => ['card', ...array_map(fn (DeckCardRole $role): string => $role->value, DeckCardRole::cases())],
                'zone' => CantripDeckMapper::ZONES,
            ],
            'maxUploadBytes' => (int) config('cantrip.csv_upload.max_bytes'),
            'maxLines' => ParseDeckListRequest::MAX_LINES,
            'maxChars' => ParseDeckListRequest::MAX_CHARS,
        ]);
    }

    /**
     * The columns a mapper reads, the required ones first.
     *
     * @return list<array{header: string, field: string, required: bool}>
     */
    private static function columns(CsvRowMapper|DeckCsvRowMapper $mapper): array
    {
        $required = $mapper->requiredHeaders();
        $columns = [];
        foreach ($mapper->readColumns() as $header => $field) {
            $columns[] = ['header' => $header, 'field' => $field, 'required' => in_array($header, $required, true)];
        }
        usort($columns, fn (array $a, array $b): int => $b['required'] <=> $a['required']);

        return $columns;
    }
}
