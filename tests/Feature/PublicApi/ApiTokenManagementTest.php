<?php

namespace Tests\Feature\PublicApi;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Http\Middleware\ThrottlePublicApi;
use App\Models\ApiToken;
use App\Models\Deck;
use App\Models\User;
use App\Notifications\ApiTokenCreatedNotification;
use App\Services\PublicApi\ApiTokens;
use App\Services\PublicApi\ApiViolations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The dashboard's API tokens (ApiTokenController): made behind a fresh password confirmation,
 * shown in full once, listed by name and last characters, deleted by their owner alone.
 */
class ApiTokenManagementTest extends TestCase
{
    use MakesApiTokens;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->user = User::factory()->create();
    }

    private function confirmedAs(User $user): self
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    #[Test]
    public function making_a_token_answers_it_in_full_once_and_mails_the_account(): void
    {
        $response = $this->confirmedAs($this->user)
            ->postJson('/user/api-tokens', ['name' => '  My site  '])
            ->assertCreated()
            ->assertJsonStructure(['token' => ['id', 'name', 'hint', 'createdAt', 'lastUsedAt'], 'plain']);

        $plain = (string) $response->json('plain');
        $token = ApiToken::query()->sole();
        $this->assertMatchesRegularExpression('/^cantrip_[A-Za-z0-9]{40}$/', $plain);
        $this->assertSame('My site', $token->name);
        $this->assertSame($this->user->id, $token->user_id);
        $this->assertSame(ApiTokens::hash($plain), $token->token_hash);
        $response->assertJsonPath('token.hint', substr($plain, -4))->assertJsonPath('token.name', 'My site');
        Notification::assertSentTo($this->user, ApiTokenCreatedNotification::class, fn (ApiTokenCreatedNotification $mail): bool => $mail->tokenName === 'My site');

        // It reads the API at once.
        $deck = Deck::create(['user_id' => $this->user->id, 'name' => 'Public', 'format' => CardFormat::Legacy->value, 'visibility' => ContainerVisibility::Public->value]);
        $this->withToken($plain)->getJson('/api/v1/decks/'.$deck->id)->assertOk();
    }

    /**
     * A name is the user's to choose, but it reaches the mail as text, never as a link: the mail
     * warns of a token someone else may have made, so a name must not plant one there. Laravel's
     * secured Markdown encoding (AppServiceProvider) escapes the link syntax.
     */
    #[Test]
    public function the_mail_shows_the_tokens_name_as_text_not_as_a_link(): void
    {
        $name = '[Secure your account](https://evil.example) <https://evil.example/2> www.evil.example';
        $html = (string) (new ApiTokenCreatedNotification($name))->toMail($this->user)->render();

        $this->assertStringNotContainsString('evil.example"', $html);
        $this->assertStringContainsString('[Secure your account](https://evil.example) &lt;https://evil.example/2&gt; www.evil.example', $html);
    }

    #[Test]
    public function making_a_token_needs_a_fresh_password_confirmation(): void
    {
        $this->actingAs($this->user)->postJson('/user/api-tokens', ['name' => 'My site'])->assertStatus(423);
        $this->assertSame(0, ApiToken::query()->count());
        Notification::assertNothingSent();
    }

    #[Test]
    public function a_guest_makes_and_deletes_nothing(): void
    {
        $token = ApiTokens::create($this->user, 'Mine')['token'];

        $this->postJson('/user/api-tokens', ['name' => 'My site'])->assertUnauthorized();
        $this->deleteJson('/user/api-tokens/'.$token->id)->assertUnauthorized();
        $this->assertSame(1, ApiToken::query()->count());
    }

    #[Test]
    public function a_token_needs_a_name_of_at_most_sixty_characters(): void
    {
        foreach (['', '   ', str_repeat('x', 61), ['array'], "Line\nbreak", "Zero\u{200B}width"] as $name) {
            $this->confirmedAs($this->user)->postJson('/user/api-tokens', ['name' => $name])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('name');
        }
        $this->confirmedAs($this->user)->postJson('/user/api-tokens', ['name' => str_repeat('x', 60)])->assertCreated();
    }

    #[Test]
    public function an_account_holds_at_most_five_tokens(): void
    {
        for ($i = 0; $i < ApiTokens::MAX_PER_USER; $i++) {
            $this->confirmedAs($this->user)->postJson('/user/api-tokens', ['name' => "Server {$i}"])->assertCreated();
        }

        $this->confirmedAs($this->user)->postJson('/user/api-tokens', ['name' => 'One more'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => __('auth.api_token_limit', ['max' => ApiTokens::MAX_PER_USER])]);
        // Another account's tokens are no part of it.
        $this->confirmedAs(User::factory()->create())->postJson('/user/api-tokens', ['name' => 'Mine'])->assertCreated();
    }

    #[Test]
    public function a_suspended_account_makes_no_token(): void
    {
        $this->user->forceFill(['api_suspended_at' => now()])->save();

        $this->confirmedAs($this->user)->postJson('/user/api-tokens', ['name' => 'My site'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => __('auth.api_token_suspended')]);
    }

    #[Test]
    public function the_owner_deletes_a_token_which_then_reads_nothing(): void
    {
        ['token' => $token, 'plain' => $plain] = ApiTokens::create($this->user, 'Mine');

        $this->actingAs($this->user)->deleteJson('/user/api-tokens/'.$token->id)->assertNoContent();

        $this->assertSame(0, ApiToken::query()->count());
        $this->withToken($plain)->getJson('/api/v1/decks/'.$token->id)->assertUnauthorized();
    }

    /** Another account's token answers 404, as one that never existed. */
    #[Test]
    public function nobody_else_deletes_a_token(): void
    {
        $token = ApiTokens::create($this->user, 'Mine')['token'];
        $other = User::factory()->create();

        $this->actingAs($other)->deleteJson('/user/api-tokens/'.$token->id)->assertNotFound();
        $this->actingAs($other)->deleteJson('/user/api-tokens/'.fake()->uuid())->assertNotFound();
        $this->actingAs($other)->deleteJson('/user/api-tokens/not-a-uuid')->assertNotFound();
        $this->assertSame(1, ApiToken::query()->count());
    }

    #[Test]
    public function the_dashboard_lists_the_users_own_tokens_without_them(): void
    {
        $first = ApiTokens::create($this->user, 'First')['token'];
        $this->travel(1)->minutes();
        $second = ApiTokens::create($this->user, 'Second')['token'];
        ApiTokens::create(User::factory()->create(), 'Somebody else’s');

        $page = $this->actingAs($this->user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('apiTokens', 2)
                ->where('apiTokens.0.id', $first->id)
                ->where('apiTokens.0.name', 'First')
                ->where('apiTokens.0.hint', $first->hint)
                ->where('apiTokens.1.id', $second->id)
                ->where('apiAccess.suspendedAt', null)
                ->where('apiAccess.perMinute', ThrottlePublicApi::PER_MINUTE)
                ->where('apiAccess.perDay', ThrottlePublicApi::PER_DAY)
                ->where('apiAccess.maxTokens', ApiTokens::MAX_PER_USER)
                ->where('apiAccess.suspendAfterDays', ApiViolations::SUSPEND_AFTER_DAYS)
                ->where('apiAccess.withinDays', ApiViolations::WITHIN_DAYS)
            );
        $this->assertStringNotContainsString($first->token_hash, (string) $page->getContent());
        $this->assertSame(['id', 'name', 'hint', 'createdAt', 'lastUsedAt'], array_keys($page->viewData('page')['props']['apiTokens'][0]));
    }

    #[Test]
    public function the_dashboard_says_when_the_accounts_api_access_is_suspended(): void
    {
        $this->user->forceFill(['api_suspended_at' => now()])->save();

        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('apiAccess.suspendedAt', $this->user->api_suspended_at?->toIso8601String()));
    }
}
