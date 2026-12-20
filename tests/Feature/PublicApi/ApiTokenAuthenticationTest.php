<?php

namespace Tests\Feature\PublicApi;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Deck;
use App\Models\User;
use App\Services\PublicApi\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every public API request names a token (AuthenticateApiToken): 401 without a valid one, 403
 * while its account is suspended, and an address sending too many without one answers 429.
 */
class ApiTokenAuthenticationTest extends TestCase
{
    use MakesApiTokens;
    use RefreshDatabase;

    private Deck $deck;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deck = Deck::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Public',
            'format' => CardFormat::Legacy->value,
            'visibility' => ContainerVisibility::Public->value,
        ]);
    }

    private function url(): string
    {
        return '/api/v1/decks/'.$this->deck->id;
    }

    #[Test]
    public function a_valid_token_reads_the_api(): void
    {
        $this->withToken($this->apiToken())->getJson($this->url())->assertOk()->assertJsonPath('data.name', 'Public');
    }

    #[Test]
    public function a_request_without_a_token_answers_401_with_a_bearer_challenge(): void
    {
        $this->getJson($this->url())
            ->assertUnauthorized()
            ->assertExactJson(['message' => AuthenticateApiToken::MISSING])
            ->assertHeader('WWW-Authenticate', 'Bearer realm="cantrip.me"')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function a_malformed_unknown_or_deleted_token_answers_401(): void
    {
        $plain = $this->apiToken();
        $deleted = $this->apiToken();
        ApiToken::query()->where('token_hash', ApiTokens::hash($deleted))->delete();

        foreach ([
            'not-a-token',
            'cantrip_short',
            ApiTokens::PREFIX.str_repeat('a', ApiTokens::RANDOM_LENGTH),
            strtoupper($plain),
            substr($plain, strlen(ApiTokens::PREFIX)),
            $deleted,
        ] as $token) {
            $this->withToken($token)->getJson($this->url())
                ->assertUnauthorized()
                ->assertExactJson(['message' => AuthenticateApiToken::INVALID]);
        }
        // Another scheme, or the token where no header is read.
        $this->withToken($plain, 'Basic')->getJson($this->url())->assertUnauthorized();
        $this->withHeaders(['Authorization' => ''])->getJson($this->url().'?token='.$plain)->assertUnauthorized();
    }

    /** A malformed token never reaches the database. */
    #[Test]
    public function a_malformed_token_is_refused_before_any_lookup(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->withToken('cantrip_'.str_repeat('!', 40))->getJson($this->url())->assertUnauthorized();

        $this->assertEmpty(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'api_tokens')));
    }

    #[Test]
    public function only_the_tokens_hash_and_last_characters_are_stored(): void
    {
        $plain = $this->apiToken();
        $token = ApiToken::query()->sole();

        $this->assertMatchesRegularExpression('/^cantrip_[A-Za-z0-9]{40}$/', $plain);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertSame(substr($plain, -4), $token->hint);
        $this->assertStringNotContainsString(substr($plain, 8), json_encode(DB::table('api_tokens')->get()) ?: '');
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
    }

    #[Test]
    public function a_request_notes_when_its_token_was_last_used_at_most_once_a_minute(): void
    {
        $plain = $this->apiToken();
        $this->freezeTime();
        $this->withToken($plain)->getJson($this->url())->assertOk();
        $first = ApiToken::query()->sole()->last_used_at;
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $this->withToken($plain)->getJson($this->url())->assertOk();
        $this->assertTrue(ApiToken::query()->sole()->last_used_at?->equalTo($first));

        $this->travel(31)->seconds();
        $this->withToken($plain)->getJson($this->url())->assertOk();
        $this->assertSame(now()->toDateTimeString(), ApiToken::query()->sole()->last_used_at?->toDateTimeString());
    }

    #[Test]
    public function a_suspended_account_answers_403_with_every_token(): void
    {
        $user = User::factory()->create();
        $plain = $this->apiToken($user);
        $user->forceFill(['api_suspended_at' => now()])->save();

        $this->withToken($plain)->getJson($this->url())
            ->assertForbidden()
            ->assertExactJson(['message' => AuthenticateApiToken::SUSPENDED])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNull(ApiToken::query()->sole()->last_used_at);
    }

    /** A suspended account's client that keeps asking is slowed like one without a valid token. */
    #[Test]
    public function a_suspended_accounts_requests_count_against_the_address_limit(): void
    {
        $user = User::factory()->create();
        $suspended = $this->apiToken($user);
        $user->forceFill(['api_suspended_at' => now()])->save();
        $working = $this->apiToken();

        for ($i = 1; $i < AuthenticateApiToken::FAILURES_PER_MINUTE; $i++) {
            $this->withToken($suspended)->getJson($this->url())->assertForbidden();
        }
        $this->withToken('cantrip_wrong')->getJson($this->url())->assertUnauthorized();

        $this->withToken($suspended)->getJson($this->url())
            ->assertStatus(429)
            ->assertExactJson(['message' => AuthenticateApiToken::TOO_MANY_FAILURES]);
        $this->withToken($working)->getJson($this->url())->assertOk();
    }

    /**
     * Past FAILURES_PER_MINUTE requests without a valid token, an address's next ones answer 429
     * until the minute is over; another address is not affected, and neither is a valid token
     * from the same address — it may be another client behind the same NAT.
     */
    #[Test]
    public function an_address_without_a_valid_token_answers_429_past_its_limit(): void
    {
        $plain = $this->apiToken();
        for ($i = 0; $i < AuthenticateApiToken::FAILURES_PER_MINUTE; $i++) {
            $this->withToken('cantrip_wrong')->getJson($this->url())->assertUnauthorized();
        }

        foreach (['cantrip_wrong', 'cantrip_'.str_repeat('a', 40)] as $wrong) {
            $this->withToken($wrong)->getJson($this->url())
                ->assertStatus(429)
                ->assertExactJson(['message' => AuthenticateApiToken::TOO_MANY_FAILURES])
                ->assertHeader('Retry-After')
                ->assertHeader('X-Robots-Tag', 'noindex');
        }
        $this->withoutToken()->getJson($this->url())->assertStatus(429);
        $this->withToken($plain)->getJson($this->url())->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withToken('cantrip_wrong')->getJson($this->url())->assertUnauthorized();

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withToken('cantrip_wrong')->getJson($this->url())->assertUnauthorized();
    }

    #[Test]
    public function a_deleted_account_takes_its_tokens_along(): void
    {
        $user = User::factory()->create();
        $plain = $this->apiToken($user);
        $user->delete();

        $this->assertSame(0, ApiToken::query()->count());
        $this->withToken($plain)->getJson($this->url())->assertUnauthorized();
    }
}
