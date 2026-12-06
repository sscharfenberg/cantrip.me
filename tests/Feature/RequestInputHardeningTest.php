<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CardSearchParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    #[Test]
    public function a_malformed_accept_language_header_falls_back_to_the_default_locale(): void
    {
        $this->withHeader('Accept-Language', 'en;q')->get('/')->assertOk();
        $this->withHeader('Accept-Language', 'fr;q=abc, en;q=0.8')->get('/')->assertOk();
    }
}
