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
use App\Http\Controllers\Api\PublicContainerController;
use App\Http\Controllers\Api\PublicStatsController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\ThrottlePublicApi;
use App\Http\Requests\Decks\ParseDeckListRequest;
use App\Models\OracleCard;
use App\Services\BracketSuggestionService;
use App\Services\DeckCsvMappers\CantripDeckMapper;
use App\Services\FirstPrintingService;
use App\Services\PublicApi\ApiTokens;
use App\Services\PublicApi\ApiViolations;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public help pages under /help, readable without an account.
 */
class HelpController extends Controller
{
    /**
     * The public API's overview: its endpoints, tokens, limits, suspension,
     * status codes, caching and terms of use, the numbers from the code
     * that enforces them (docs/api.md holds the same for the repository —
     * change both together).
     */
    public function api(): Response
    {
        return Inertia::render('Guest/Help/ApiHelp', [
            'baseUrl' => url('/api/v1'),
            'perMinute' => ThrottlePublicApi::PER_MINUTE,
            'perDay' => ThrottlePublicApi::PER_DAY,
            'suspendAfterDays' => ApiViolations::SUSPEND_AFTER_DAYS,
            'withinDays' => ApiViolations::WITHIN_DAYS,
            'failuresPerMinute' => AuthenticateApiToken::FAILURES_PER_MINUTE,
            'maxTokens' => ApiTokens::MAX_PER_USER,
        ]);
    }

    /**
     * The public API's deck endpoint: a public deck as JSON.
     */
    public function apiDecks(): Response
    {
        return Inertia::render('Guest/Help/ApiDecksHelp', [
            'baseUrl' => url('/api/v1'),
        ]);
    }

    /**
     * The public API's container endpoint: a public container's cards, a
     * page at a time.
     */
    public function apiContainers(): Response
    {
        return Inertia::render('Guest/Help/ApiContainersHelp', [
            'baseUrl' => url('/api/v1'),
            'perPage' => PublicContainerController::PER_PAGE,
            'maxPerPage' => PublicContainerController::MAX_PER_PAGE,
        ]);
    }

    /**
     * The public API's statistics endpoints: the token's own account's and
     * the whole site's.
     */
    public function apiStats(): Response
    {
        return Inertia::render('Guest/Help/ApiStatsHelp', [
            'baseUrl' => url('/api/v1'),
            'siteCacheMinutes' => intdiv(PublicStatsController::SITE_CACHE_SECONDS, 60),
        ]);
    }

    /**
     * The Commander Brackets: what each bracket expects and allows, the Game
     * Changers — the Permanent Fast Mana ones apart — and what the bracket
     * hint on the deck form reads ({@see BracketSuggestionService}). The
     * limits and lists come from the code and the card data, so the page
     * says what the hint checks. Each Game Changer comes with the printing
     * that pictures it ({@see FirstPrintingService}, as on the banned &
     * restricted lists): its hover preview and its detail modal.
     */
    public function brackets(): Response
    {
        $oracles = OracleCard::query()
            ->where('game_changer', true)
            ->orderBy('name')
            ->get(['id', 'name']);
        $printings = FirstPrintingService::forOracles($oracles->pluck('id')->all());
        $names = $oracles->pluck('name')->all();

        return Inertia::render('Guest/Help/BracketsHelp', [
            'gameChangers' => $oracles->map(fn (OracleCard $oracle): array => [
                'name' => $oracle->name,
                'printing' => $printings[$oracle->id] ?? null,
            ])->all(),
            // A listed card counts only while Scryfall marks it as a Game
            // Changer ({@see OracleCard::isPermanentFastMana()}), so the page
            // names only those.
            'fastMana' => array_values(array_intersect(OracleCard::PERMANENT_FAST_MANA, $names)),
            'limits' => [
                'bracket3' => BracketSuggestionService::BRACKET_3_GAME_CHANGERS,
                'bracket4' => BracketSuggestionService::BRACKET_4_GAME_CHANGERS,
                'bracket4FastMana' => BracketSuggestionService::BRACKET_4_FAST_MANA,
            ],
        ]);
    }

    /**
     * Importing a collection or a deck: what each import reads, how to export
     * it from each app, and what becomes of a row that does not come through.
     * The columns come from the mappers, so the page lists what they read.
     */
    public function import(): Response
    {
        // Moxfield has a sentence of its own: it refuses sites with a deck builder.
        $refused = array_filter(DeckSite::cases(), fn (DeckSite $site): bool => ! $site->readable() && $site !== DeckSite::Moxfield);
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
