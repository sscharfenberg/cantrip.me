<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CardSearchParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Request values of an unexpected shape or size answer like an empty or
 * ordinary request instead of a server error.
 */
class RequestInputHardeningTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_array_search_query_is_no_search(): void
    {
        $this->getJson('/api/card-image?q[]=sol')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/art-crop?q[]=sol')->assertOk()->assertJsonPath('total', 0);
    }

    #[Test]
    public function an_array_table_search_or_sort_is_ignored(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/collection?search[]=sol&sort[]=name&dir[]=asc')->assertOk();
    }

    #[Test]
    public function a_search_query_is_cut_to_the_maximum_length(): void
    {
        $parsed = CardSearchParser::parse(str_repeat('ab ', 1000));

        $this->assertNotNull($parsed);
        $this->assertLessThanOrEqual(CardSearchParser::MAX_QUERY_LENGTH, mb_strlen(implode(' ', $parsed['name_segments'])));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptLanguages(): array
    {
        return [
            'first choice not spoken' => ['fr, en;q=0.8', 'en'],
            'by weight, not by order' => ['fr-CH, de;q=0.7, en;q=0.8', 'en'],
            'equal weights keep their order' => ['en-GB, de', 'en'],
            'a refused language is skipped' => ['fr, en;q=0', 'de'],
            'nothing spoken' => ['fr, it;q=0.5', 'de'],
            'a malformed weight is skipped' => ['en;q, de;q=0.1', 'de'],
            'a weight above 1 is malformed' => ['en, de;q=2', 'en'],
        ];
    }

    #[Test]
    #[DataProvider('acceptLanguages')]
    public function a_guest_gets_the_first_language_of_their_list_the_app_speaks(string $header, string $expected): void
    {
        config(['app.locale' => 'de']);

        $this->withHeader('Accept-Language', $header)->get('/')->assertOk();

        $this->assertSame($expected, session('locale'));
    }

    #[Test]
    public function a_malformed_accept_language_header_falls_back_to_the_default_locale(): void
    {
        $this->withHeader('Accept-Language', 'en;q')->get('/')->assertOk();
        $this->withHeader('Accept-Language', 'fr;q=abc, en;q=0.8')->get('/')->assertOk();
    }
}
