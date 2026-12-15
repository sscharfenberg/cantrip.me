<?php

namespace Tests\Feature;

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
    public function a_signed_in_user_reads_it_too(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/help/api')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Guest/Help/ApiHelp'));
    }
}
