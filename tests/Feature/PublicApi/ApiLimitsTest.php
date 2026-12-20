<?php

namespace Tests\Feature\PublicApi;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\ThrottlePublicApi;
use App\Models\ApiViolation;
use App\Models\Deck;
use App\Models\User;
use App\Notifications\ApiAccessSuspendedNotification;
use App\Services\PublicApi\ApiViolations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public API's limits per account (ThrottlePublicApi) — a minute's and a UTC day's — the
 * headers that name them, and the suspension that going over them on three days within a week
 * brings (ApiViolations).
 */
class ApiLimitsTest extends TestCase
{
    use MakesApiTokens;
    use RefreshDatabase;

    private Deck $deck;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-21 09:00:00', 'UTC'));
        $this->deck = Deck::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Public',
            'format' => CardFormat::Legacy->value,
            'visibility' => ContainerVisibility::Public->value,
        ]);
        $this->user = User::factory()->create();
    }

    private function url(): string
    {
        return '/api/v1/decks/'.$this->deck->id;
    }

    /** Use up the day's requests, a minute's worth at a time. */
    private function useUpTheDay(string $token): void
    {
        for ($i = 0; $i < ThrottlePublicApi::PER_DAY; $i++) {
            if ($i > 0 && $i % ThrottlePublicApi::PER_MINUTE === 0) {
                $this->travel(61)->seconds();
            }
            $this->withToken($token)->getJson($this->url())->assertOk();
        }
    }

    #[Test]
    public function each_answer_names_the_days_limit_and_what_is_left_of_it(): void
    {
        $token = $this->apiToken($this->user);

        $first = $this->withToken($token)->getJson($this->url())->assertOk()
            ->assertHeader('X-RateLimit-Limit', (string) ThrottlePublicApi::PER_DAY)
            ->assertHeader('X-RateLimit-Remaining', (string) (ThrottlePublicApi::PER_DAY - 1))
            ->assertHeader('X-RateLimit-Reset', (string) Carbon::parse('2026-12-22 00:00:00', 'UTC')->getTimestamp());
        // A 304 and a 404 count too.
        $this->withToken($token)->getJson($this->url(), ['If-None-Match' => (string) $first->headers->get('ETag')])
            ->assertStatus(304)
            ->assertHeader('X-RateLimit-Remaining', (string) (ThrottlePublicApi::PER_DAY - 2));
        $this->withToken($token)->getJson('/api/v1/decks/'.Str::uuid())
            ->assertNotFound()
            ->assertHeader('X-RateLimit-Remaining', (string) (ThrottlePublicApi::PER_DAY - 3));
    }

    #[Test]
    public function an_account_answers_429_past_a_minutes_limit_with_every_token_it_holds(): void
    {
        $token = $this->apiToken($this->user);
        $second = $this->apiToken($this->user);
        for ($i = 0; $i < ThrottlePublicApi::PER_MINUTE; $i++) {
            $this->withToken($token)->getJson($this->url())->assertOk();
        }

        $refused = $this->withToken($second)->getJson($this->url())
            ->assertStatus(429)
            ->assertExactJson(['message' => ThrottlePublicApi::tooMany()])
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $refused->headers->get('Retry-After'));
        // Another account is not held up.
        $this->withToken($this->apiToken())->getJson($this->url())->assertOk();

        $this->travel(61)->seconds();
        $this->withToken($token)->getJson($this->url())->assertOk();
    }

    #[Test]
    public function an_account_answers_429_past_a_days_limit_until_midnight_utc(): void
    {
        $token = $this->apiToken($this->user);
        $this->useUpTheDay($token);
        $this->travel(61)->seconds();

        $refused = $this->withToken($token)->getJson($this->url())->assertStatus(429);
        $this->assertSame(
            Carbon::parse('2026-12-22 00:00:00', 'UTC')->getTimestamp() - now()->getTimestamp(),
            (int) $refused->headers->get('Retry-After'),
        );

        $this->travelTo(Carbon::parse('2026-12-22 00:00:01', 'UTC'));
        $this->withToken($token)->getJson($this->url())->assertOk()
            ->assertHeader('X-RateLimit-Remaining', (string) (ThrottlePublicApi::PER_DAY - 1));
    }

    #[Test]
    public function each_minute_with_a_refused_request_is_counted_for_its_account_and_day(): void
    {
        $token = $this->apiToken($this->user);
        $this->useUpTheDay($token);
        $this->withToken($token)->getJson($this->url())->assertStatus(429);
        $this->withToken($token)->getJson($this->url())->assertStatus(429);
        $this->travel(30)->seconds();
        $this->withToken($token)->getJson($this->url())->assertStatus(429);

        $violation = ApiViolation::query()->sole();
        $this->assertSame($this->user->id, $violation->user_id);
        $this->assertSame('2026-12-21', $violation->day);
        $this->assertSame(1, $violation->refused_minutes);

        $this->travel(31)->seconds();
        $this->withToken($token)->getJson($this->url())->assertStatus(429);
        $this->assertSame(2, $violation->fresh()?->refused_minutes);
        // A request refused for want of a token names no account and counts nowhere.
        $this->withoutToken()->getJson($this->url())->assertUnauthorized();
        $this->assertSame(1, ApiViolation::query()->count());
    }

    /** The first refusal of a new day is written even when the last one was a moment before. */
    #[Test]
    public function the_first_refusal_of_a_day_is_written_however_soon_after_the_last(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 23:59:50', 'UTC'));
        ApiViolations::record($this->user);
        $this->travelTo(Carbon::parse('2026-12-22 00:00:10', 'UTC'));
        ApiViolations::record($this->user);
        ApiViolations::record($this->user);

        $this->assertSame(
            ['2026-12-21' => 1, '2026-12-22' => 1],
            ApiViolation::query()->orderBy('day')->pluck('refused_minutes', 'day')->all(),
        );
    }

    #[Test]
    public function going_over_on_three_days_within_a_week_suspends_the_account(): void
    {
        $token = $this->apiToken($this->user);
        foreach (['2026-12-21', '2026-12-23'] as $day) {
            $this->travelTo(Carbon::parse($day.' 09:00:00', 'UTC'));
            $this->useUpTheDay($token);
            $this->withToken($token)->getJson($this->url())->assertStatus(429);
        }
        $this->assertNull($this->user->fresh()?->api_suspended_at);
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-27 09:00:00', 'UTC'));
        $this->useUpTheDay($token);
        $this->withToken($token)->getJson($this->url())->assertStatus(429);
        $this->withToken($token)->getJson($this->url())->assertForbidden()
            ->assertExactJson(['message' => AuthenticateApiToken::SUSPENDED]);

        $this->assertNotNull($this->user->fresh()?->api_suspended_at);
        Notification::assertSentToTimes($this->user, ApiAccessSuspendedNotification::class, 1);
        // Every token of the account, a new one too.
        $this->withToken($this->apiToken($this->user))->getJson($this->url())->assertForbidden();
    }

    #[Test]
    public function three_days_spread_over_more_than_a_week_suspend_nothing(): void
    {
        $token = $this->apiToken($this->user);
        foreach (['2026-12-21', '2026-12-24', '2026-12-28'] as $day) {
            $this->travelTo(Carbon::parse($day.' 09:00:00', 'UTC'));
            $this->useUpTheDay($token);
            $this->withToken($token)->getJson($this->url())->assertStatus(429);
        }

        $this->assertSame(3, ApiViolation::query()->count());
        $this->assertNull($this->user->fresh()?->api_suspended_at);
        $this->assertFalse(ApiViolations::repeated($this->user));
    }

    #[Test]
    public function violations_are_pruned_after_ninety_days(): void
    {
        ApiViolation::query()->create(['user_id' => $this->user->id, 'day' => now()->subDays(91)->toDateString(), 'refused_minutes' => 3]);
        $kept = ApiViolation::query()->create(['user_id' => $this->user->id, 'day' => now()->subDays(89)->toDateString(), 'refused_minutes' => 1]);

        $this->artisan('model:prune', ['--model' => [ApiViolation::class]])->assertSuccessful();

        $this->assertSame([$kept->id], ApiViolation::query()->pluck('id')->all());
    }
}
