<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Notifications\ForgotUsernameNotification;
use App\Rules\PasswordEntropy;
use App\Services\UserSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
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

    /**
     * The address rule resolves the domain's MX records for real, so the
     * successful changes below use a domain that accepts mail (example.com
     * publishes a null MX); nothing is sent, notifications are faked.
     */
    #[Test]
    public function the_old_address_is_told_of_a_new_one_masked(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old.address@example.com']);

        $this->actingAs($user)
            ->put('/user/profile-information', [
                'name' => $user->name,
                'email' => 'sven.new@gmail.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(
            EmailChangedNotification::class,
            function (EmailChangedNotification $notification, array $channels, object $notifiable): bool {
                $html = (string) $notification->toMail($notifiable)->render();

                return $notifiable->routes['mail'] === 'old.address@example.com'
                    && str_contains($html, 's***@gmail.com')
                    && ! str_contains($html, 'sven.new');
            },
        );
    }

    #[Test]
    public function a_name_change_tells_no_one(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'unchanged@gmail.com']);

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => 'a-new-user-name', 'email' => $user->email])
            ->assertSessionHasNoErrors();

        Notification::assertNothingSent();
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

    #[Test]
    public function the_two_factor_secrets_never_serialise_and_nothing_security_relevant_is_mass_assignable(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => encrypt('SECRET'),
            'two_factor_recovery_codes' => encrypt('["code"]'),
        ]);

        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->toArray());

        $user->fill([
            'email_verified_at' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => now(),
        ]);
        $this->assertFalse($user->isDirty());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invisibleNames(): array
    {
        return [
            'zero-width space' => ["sven\u{200B}scharf"],
            'right-to-left override' => ["\u{202E}nevs-scharf"],
            'control character' => ["sven\tscharfenberg"],
            'line separator' => ["sven\u{2028}scharfenberg"],
        ];
    }

    #[Test]
    #[DataProvider('invisibleNames')]
    public function a_name_with_invisible_characters_is_refused_on_register_and_on_update(string $name): void
    {
        $this->post('/register', [
            'name' => $name,
            'email' => 'a@example.com',
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
            'locale' => 'de',
        ])->assertSessionHasErrors(['name' => __('validation.custom.name.not_regex')]);

        $user = User::factory()->create();
        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => $name, 'email' => $user->email])
            ->assertSessionHasErrors(['name' => __('validation.custom.name.not_regex')]);
    }

    #[Test]
    public function a_name_in_any_script_with_spaces_and_punctuation_passes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => 'Jürgen Müller-Łódź 魔法 (ok)', 'email' => $user->email])
            ->assertSessionDoesntHaveErrors('name');
    }

    #[Test]
    public function correcting_the_capitals_of_the_address_is_no_change(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'Capitals@gmail.com']);

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => $user->name, 'email' => 'capitals@gmail.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('capitals@gmail.com', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    #[Test]
    public function an_older_name_with_invisible_characters_does_not_block_an_address_change(): void
    {
        Notification::fake();
        $user = User::factory()->create(['name' => "older\u{200B}name", 'email' => 'older@gmail.com']);

        $this->actingAs($user)
            ->put('/user/profile-information', [
                'name' => $user->name,
                'email' => 'newer@gmail.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('newer@gmail.com', $user->fresh()->email);
    }

    #[Test]
    public function joiners_that_scripts_and_emoji_need_are_allowed_in_a_name(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->put('/user/profile-information', ['name' => "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645} \u{1F469}\u{200D}\u{1F4BB}", 'email' => $user->email])
            ->assertSessionDoesntHaveErrors('name');
    }

    #[Test]
    public function a_failed_notice_is_reported_and_the_change_still_answers(): void
    {
        Exceptions::fake();
        Notification::extend('mail', fn () => new class
        {
            public function send(object $notifiable, object $notification): void
            {
                if ($notification instanceof EmailChangedNotification) {
                    throw new RuntimeException('mail server down');
                }
            }
        });
        $user = User::factory()->create(['email' => 'before@gmail.com']);

        $this->actingAs($user)
            ->put('/user/profile-information', [
                'name' => $user->name,
                'email' => 'after@gmail.com',
                'current_password' => 'password',
            ])
            ->assertRedirect();

        $this->assertSame('after@gmail.com', $user->fresh()->email);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'mail server down');
    }
}
