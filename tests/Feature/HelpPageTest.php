<?php

namespace Tests\Feature;

use App\Enums\DeckImportSource;
use App\Enums\DeckSite;
use App\Enums\ImportSource;
use App\Http\Requests\Decks\ParseDeckListRequest;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
                ->where('perMinute', AppServiceProvider::PUBLIC_API_PER_MINUTE)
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
        $this->assertSame(['AetherHub', 'Deckstats', 'Moxfield', 'TappedOut'], $props['refusedSites']);
        $this->assertSame(['main', 'side', 'maybe'], $props['values']['zone']);
        $this->assertContains('near_mint', $props['values']['condition']);
        $this->assertSame(['nonfoil', 'foil', 'etched'], $props['values']['finish']);
        $this->assertSame(ParseDeckListRequest::MAX_LINES, $props['maxLines']);
        $this->assertSame((int) config('cantrip.csv_upload.max_bytes'), $props['maxUploadBytes']);
    }

    #[Test]
    public function a_signed_in_user_reads_it_too(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/help/api')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Guest/Help/ApiHelp'));
    }
}
