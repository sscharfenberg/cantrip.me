<?php

namespace Tests\Feature;

use App\Enums\DeckImportSource;
use App\Enums\DeckSite;
use App\Enums\ImportSource;
use App\Http\Controllers\Api\PublicContainerController;
use App\Http\Controllers\Api\PublicStatsController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\ThrottlePublicApi;
use App\Http\Requests\Decks\ParseDeckListRequest;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Services\BracketSuggestionService;
use App\Services\PublicApi\ApiTokens;
use App\Services\PublicApi\ApiViolations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public help pages under /help: readable without an account.
 */
class HelpPageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_guest_reads_the_api_help(): void
    {
        $this->get('/help/api')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guest/Help/ApiHelp')
                ->where('baseUrl', url('/api/v1'))
                ->where('perMinute', ThrottlePublicApi::PER_MINUTE)
                ->where('perDay', ThrottlePublicApi::PER_DAY)
                ->where('suspendAfterDays', ApiViolations::SUSPEND_AFTER_DAYS)
                ->where('withinDays', ApiViolations::WITHIN_DAYS)
                ->where('failuresPerMinute', AuthenticateApiToken::FAILURES_PER_MINUTE)
                ->where('maxTokens', ApiTokens::MAX_PER_USER)
            );
    }

    /** Each endpoint has a page of its own, with the numbers the API enforces. */
    #[Test]
    public function a_guest_reads_each_api_endpoints_help(): void
    {
        $this->get('/help/api/decks')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guest/Help/ApiDecksHelp')
                ->where('baseUrl', url('/api/v1'))
            );
        $this->get('/help/api/containers')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guest/Help/ApiContainersHelp')
                ->where('baseUrl', url('/api/v1'))
                ->where('perPage', PublicContainerController::PER_PAGE)
                ->where('maxPerPage', PublicContainerController::MAX_PER_PAGE)
            );
        $this->get('/help/api/stats')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guest/Help/ApiStatsHelp')
                ->where('baseUrl', url('/api/v1'))
                ->where('siteCacheMinutes', intdiv(PublicStatsController::SITE_CACHE_SECONDS, 60))
            );
    }

    #[Test]
    public function a_guest_reads_the_import_help_with_the_columns_each_import_requires(): void
    {
        $page = $this->get('/help/import')->assertOk()->viewData('page');

        $this->assertSame('Guest/Help/ImportHelp', $page['component']);
        $props = $page['props'];
        foreach (['collectionSources' => ImportSource::class, 'deckSources' => DeckImportSource::class] as $key => $enum) {
            $this->assertSame(array_column($enum::cases(), 'value'), array_column($props[$key], 'source'), $key);
            foreach ($props[$key] as $source) {
                $mapper = $enum::from($source['source'])->mapper();
                $required = array_column(array_filter($source['columns'], fn (array $column): bool => $column['required']), 'header');
                $this->assertEqualsCanonicalizing($mapper->requiredHeaders(), $required, $source['source']);
                $this->assertEquals($mapper->readColumns(), array_column($source['columns'], 'field', 'header'), $source['source']);
                $this->assertCount(count($mapper->readColumns()), $source['columns'], $source['source']);
                $firstOptional = array_search(false, array_column($source['columns'], 'required'), true);
                $this->assertNotContains(true, array_slice(array_column($source['columns'], 'required'), $firstOptional === false ? count($source['columns']) : $firstOptional), "{$source['source']}: required columns first");
            }
        }
        $this->assertSame(DeckSite::readableLabels(), $props['deckSites']);
        $this->assertSame(['AetherHub', 'Deckstats', 'TappedOut'], $props['refusedSites']);
        $this->assertSame(['main', 'side', 'maybe'], $props['values']['zone']);
        $this->assertContains('near_mint', $props['values']['condition']);
        $this->assertSame(['nonfoil', 'foil', 'etched'], $props['values']['finish']);
        $this->assertSame(ParseDeckListRequest::MAX_LINES, $props['maxLines']);
        $this->assertSame((int) config('cantrip.csv_upload.max_bytes'), $props['maxUploadBytes']);
    }

    #[Test]
    public function a_guest_reads_the_brackets_help_with_the_limits_and_lists_the_hint_uses(): void
    {
        $oracles = [];
        foreach (['Rhystic Study' => true, 'Mana Vault' => true, 'Mox Opal' => false, 'Sol Ring' => false] as $name => $gameChanger) {
            $oracles[$name] = OracleCard::create([
                'id' => (string) Str::uuid(),
                'name' => $name,
                'searchable_name' => strtolower($name),
                'collector_number' => '1',
                'layout' => 'normal',
                'lang' => 'en',
                'cmc' => 1,
                'color_identity' => '',
                'scryfall_uri' => 'https://example.com/'.Str::slug($name),
                'game_changer' => $gameChanger,
            ]);
        }
        $vault = $this->makePrinting($oracles['Mana Vault'], '1995-01-01');
        $this->makePrinting($oracles['Mana Vault'], '2026-01-01');

        $this->get('/help/brackets')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guest/Help/BracketsHelp')
                ->where('gameChangers', [
                    ['name' => 'Mana Vault', 'printing' => ['id' => $vault->id, 'image' => '/card-images/1995-01-01.webp']],
                    ['name' => 'Rhystic Study', 'printing' => null],
                ])
                ->where('fastMana', ['Mana Vault'])
                ->where('limits', [
                    'bracket3' => BracketSuggestionService::BRACKET_3_GAME_CHANGERS,
                    'bracket4' => BracketSuggestionService::BRACKET_4_GAME_CHANGERS,
                    'bracket4FastMana' => BracketSuggestionService::BRACKET_4_FAST_MANA,
                ])
            );
    }

    #[Test]
    public function a_signed_in_user_reads_it_too(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/help/api')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Guest/Help/ApiHelp'));
    }

    /** A printing of the card in a set of its own, released on the given day. */
    private function makePrinting(OracleCard $oracle, string $releasedAt): DefaultCard
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set '.Str::random(6),
            'code' => Str::lower(Str::random(3)),
            'released_at' => $releasedAt,
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $oracle->name,
            'searchable_name' => mb_strtolower($oracle->name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'card_image_0' => "/card-images/{$releasedAt}.webp",
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
