<?php

namespace Tests\Feature\PublicApi;

use App\Models\ApiViolation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `php artisan api:unsuspend`: the one way an account's API suspension ends.
 */
class ApiUnsuspendCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email' => 'busy@example.com', 'api_suspended_at' => null]);
        $this->user->forceFill(['api_suspended_at' => now()])->save();
        foreach (['2026-12-18', '2026-12-19', '2026-12-20'] as $day) {
            ApiViolation::query()->create(['user_id' => $this->user->id, 'day' => $day, 'refused_minutes' => 40]);
        }
    }

    #[Test]
    public function without_an_account_it_lists_the_suspended_ones(): void
    {
        User::factory()->create(['email' => 'calm@example.com']);

        $this->artisan('api:unsuspend')
            ->expectsTable(['Name', 'Email', 'Suspended at', 'Minutes refused'], [
                [$this->user->name, 'busy@example.com', $this->user->api_suspended_at?->toDateTimeString(), 120],
            ])
            ->assertSuccessful();
    }

    #[Test]
    public function it_lifts_a_suspension_by_address_or_id_and_forgets_its_days(): void
    {
        $this->artisan('api:unsuspend', ['user' => 'busy@example.com'])->assertSuccessful();
        $this->assertNull($this->user->fresh()?->api_suspended_at);
        $this->assertSame(0, ApiViolation::query()->count());

        $this->user->forceFill(['api_suspended_at' => now()])->save();
        $this->artisan('api:unsuspend', ['user' => $this->user->id])->assertSuccessful();
        $this->assertNull($this->user->fresh()?->api_suspended_at);
    }

    #[Test]
    public function an_unknown_account_fails_and_an_unsuspended_one_is_left_alone(): void
    {
        $calm = User::factory()->create(['email' => 'calm@example.com']);
        ApiViolation::query()->create(['user_id' => $calm->id, 'day' => '2026-12-20', 'refused_minutes' => 1]);

        $this->artisan('api:unsuspend', ['user' => 'nobody@example.com'])->assertFailed();
        $this->artisan('api:unsuspend', ['user' => 'calm@example.com'])->assertSuccessful();

        $this->assertNotNull($this->user->fresh()?->api_suspended_at);
        $this->assertSame(4, ApiViolation::query()->count());
    }
}
