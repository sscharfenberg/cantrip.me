<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ForgotUsernameNotification;
use App\Rules\PasswordEntropy;
use App\Services\UserSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The account flows an attacker would reach for: password scoring cost,
 * password reset, email change, sessions after a password change, the
 * unverified-session landing page and the login's verified check.
 */
class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG_PASSWORD = 'Velvet-Harbor-Quartz-91!';

    #[Test]
    public function the_entropy_endpoint_scores_only_the_first_128_characters(): void
    {
        $started = microtime(true);

        $this->postJson('/api/auth/entropy', ['p' => str_repeat('a1B!', 2000)])
            ->assertOk()
            ->assertJsonStructure(['guesses', 'score', 'time']);

        $this->assertLessThan(5, microtime(true) - $started, 'zxcvbn was handed the whole 8000-character input');
    }

    #[Test]
    public function the_entropy_endpoint_refuses_a_non_string(): void
    {
        $this->postJson('/api/auth/entropy', ['p' => ['x']])->assertStatus(422);
    }

    #[Test]
    public function a_password_longer_than_the_limit_fails_validation_without_being_scored(): void
    {
        $rule = new PasswordEntropy;
        $failed = false;
        $rule->validate('password', str_repeat('a', PasswordEntropy::MAX_LENGTH + 1), function () use (&$failed) {
            $failed = true;
        });
        $this->assertFalse($failed, 'the entropy rule scored an over-long password instead of leaving it to max');

        $this->post('/register', [
            'name' => 'long-password-user',
            'email' => 'long-password@example.com',
            'password' => str_repeat('Zq9!', 40),
            'password_confirmation' => str_repeat('Zq9!', 40),
        ])->assertSessionHasErrors('password');
    }

    #[Test]
    public function a_password_reset_does_not_sign_the_user_in(): void
    {
        $user = User::factory()->create(['email' => 'reset-test@cantrip.me']);
        $token = Password::broker()->createToken($user);
        $rememberToken = $user->remember_token;

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
        ])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNotSame($rememberToken, $user->fresh()->remember_token);
    }

    #[Test]
    public function the_reset_form_does_not_tell_whether_an_address_has_an_account(): void
    {
        $response = $this->from('/reset-password')->post('/reset-password', [
            'token' => 'whatever',
            'email' => 'nobody-here@cantrip.me',
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
        ]);

        $response->assertSessionHasErrors(['email' => __(Password::INVALID_TOKEN)]);
    }

    #[Test]
    public function changing_the_email_address_takes_the_current_password(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => $user->name, 'email' => 'someone-else@example.com'])
            ->assertSessionHasErrors('current_password');

        $this->actingAs($user)
            ->put('/user/profile-information', [
                'name' => $user->name,
                'email' => 'someone-else@example.com',
                'current_password' => 'not-the-password',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertNotSame('someone-else@example.com', $user->fresh()->email);
    }

    #[Test]
    public function changing_only_the_name_needs_no_password(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => 'a-new-user-name', 'email' => $user->email])
            ->assertSessionDoesntHaveErrors('current_password');
    }

    #[Test]
    public function a_password_change_rotates_the_remember_token(): void
    {
        $user = User::factory()->create();
        $rememberToken = $user->remember_token;

        $this->actingAs($user)->put('/user/password', [
            'current_password' => 'password',
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
        ])->assertSessionHasNoErrors();

        $this->assertNotSame($rememberToken, $user->fresh()->remember_token);
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function ending_other_sessions_keeps_only_the_named_one(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $other = User::factory()->create();
        foreach (['mine-current', 'mine-stolen', 'theirs'] as $id) {
            DB::table('sessions')->insert([
                'id' => $id,
                'user_id' => $id === 'theirs' ? $other->id : $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test',
                'payload' => '',
                'last_activity' => time(),
            ]);
        }

        UserSessions::endAllExcept($user, 'mine-current');

        $this->assertSame(['mine-current', 'theirs'], DB::table('sessions')->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function an_unverified_session_is_signed_out_and_sent_to_the_resend_page(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('verification.notice'));

        $this->get(route('verification.notice'))->assertRedirect(route('verification.resend'));
        $this->assertGuest();
    }

    #[Test]
    public function a_verified_session_that_opens_the_notice_stays_signed_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('verification.notice'))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function the_login_reveals_an_unverified_address_only_for_the_right_password(): void
    {
        $user = User::factory()->unverified()->create(['name' => 'unverified-user']);

        $this->post('/login', ['name' => $user->name, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['name' => __('auth.failed')]);

        $this->post('/login', ['name' => $user->name, 'password' => 'password'])
            ->assertSessionHasErrors(['name' => __('auth.email_not_verified')]);
    }

    #[Test]
    public function a_username_cannot_inject_a_link_into_the_username_reminder(): void
    {
        $user = User::factory()->make(['name' => '[Verify your account](https://evil.example)']);

        $html = (string) (new ForgotUsernameNotification)->toMail($user)->render();

        $this->assertStringNotContainsString('href="https://evil.example"', $html);
        $this->assertStringContainsString('Verify your account', $html);
    }
}
