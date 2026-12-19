<?php

namespace Tests\Feature\Passkeys;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\RecoveryCode;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Signing in with a passkey (docs/passkeys.md → signing in).
 *
 * Every assertion here is signed by a real key (SoftwareAuthenticator), so the package's
 * validators decide — the challenge taken from the session, the origin, the relying party, the
 * signature. What the app adds on top is asserted alongside: where a sign-in lands, that it asks
 * for no two-factor code, that an unverified account is held at the same gate as a password
 * sign-in, and that a passkey the server no longer knows is reported under its own key so the
 * page can tell the browser to forget it.
 */
class PasskeyLoginTest extends TestCase
{
    use RefreshDatabase;
    use RegistersPasskeys;

    /**
     * Fetch a sign-in challenge the way the login page does, and return its options.
     *
     * @return array<string, mixed>
     */
    private function challenge(): array
    {
        return $this->getJson('/passkeys/login/options')->assertOk()->json('options');
    }

    /**
     * A user with one passkey, and the authenticator that holds it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: SoftwareAuthenticator}
     */
    private function userWithPasskey(array $attributes = []): array
    {
        $user = User::factory()->create($attributes);
        $authenticator = SoftwareAuthenticator::forApp();
        $this->registerPasskey($user, $authenticator);

        return [$user, $authenticator];
    }

    #[Test]
    public function a_passkey_signs_the_user_in_and_lands_where_a_password_does(): void
    {
        [$user, $authenticator] = $this->userWithPasskey();

        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->challenge())])
            ->assertOk()
            ->assertJsonPath('redirect', url('/dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->passkeys()->first()->last_used_at);
    }

    #[Test]
    public function a_passkey_sign_in_offers_no_passkey(): void
    {
        [, $authenticator] = $this->userWithPasskey();

        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->challenge())])
            ->assertOk()
            ->assertSessionMissing('message')
            ->assertSessionMissing('action');
    }

    #[Test]
    public function a_passkey_sign_in_returns_to_the_page_the_user_was_bounced_from(): void
    {
        [, $authenticator] = $this->userWithPasskey();

        $this->get('/collection')->assertRedirect('/login');

        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->challenge())])
            ->assertOk()
            ->assertJsonPath('redirect', url('/collection'));
    }

    #[Test]
    public function a_passkey_sign_in_asks_for_no_two_factor_code(): void
    {
        [$user, $authenticator] = $this->userWithPasskey();
        $user->forceFill([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(
                Collection::times(8, fn () => RecoveryCode::generate())->all()
            )),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->challenge())])
            ->assertOk()
            ->assertJsonMissingPath('two_factor');

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('login.id'));
    }

    #[Test]
    public function stay_signed_in_applies_to_a_passkey_too(): void
    {
        [, $authenticator] = $this->userWithPasskey();

        $response = $this->postJson('/passkeys/login', [
            'credential' => $authenticator->assert($this->challenge()),
            'remember' => true,
        ])->assertOk();

        $recaller = collect($response->headers->getCookies())
            ->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));
        $this->assertNotNull($recaller, 'A remembered sign-in sets the recaller cookie.');
    }

    #[Test]
    public function an_unknown_passkey_is_reported_under_its_own_key(): void
    {
        [$user, $authenticator] = $this->userWithPasskey();
        $user->passkeys()->delete();

        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->challenge())])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unknown_credential' => __('auth.passkey_unknown')]);

        $this->assertGuest();
    }

    #[Test]
    public function an_assertion_made_for_another_origin_is_refused(): void
    {
        [, $authenticator] = $this->userWithPasskey();

        $this->postJson('/passkeys/login', [
            'credential' => $authenticator->assert($this->challenge(), origin: 'https://phish.example'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');

        $this->assertGuest();
    }

    #[Test]
    public function an_assertion_for_another_relying_party_is_refused(): void
    {
        [, $authenticator] = $this->userWithPasskey();

        // Right origin, wrong relying party: the authenticator data hashes a host that is not ours.
        $this->postJson('/passkeys/login', [
            'credential' => $authenticator->assert($this->challenge(), rpId: 'phish.example'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');

        $this->assertGuest();
    }

    #[Test]
    public function a_challenge_answers_one_attempt_only(): void
    {
        [, $authenticator] = $this->userWithPasskey();
        $options = $this->challenge();

        // A failed attempt spends the challenge as surely as a successful one would…
        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($options, origin: 'https://phish.example')])
            ->assertUnprocessable();

        // …so a correct signature over that same challenge is refused afterwards.
        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($options)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');

        $this->assertGuest();
    }

    #[Test]
    public function an_unverified_account_is_held_at_the_same_gate_as_a_password_sign_in(): void
    {
        [$user, $authenticator] = $this->userWithPasskey();
        $user->forceFill(['email_verified_at' => null])->save();

        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->challenge())])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unverified' => __('auth.email_not_verified')]);

        $this->assertGuest();
    }

    #[Test]
    public function the_sign_in_routes_are_for_guests_only(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/passkeys/login/options')->assertRedirect();
        $this->post('/passkeys/login', [])->assertRedirect();
    }

    #[Test]
    public function the_password_keeps_working_beside_a_passkey(): void
    {
        [$user] = $this->userWithPasskey(['password' => Hash::make('s3cret-pass')]);

        $this->post('/login', ['name' => $user->name, 'password' => 's3cret-pass'])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }
}
