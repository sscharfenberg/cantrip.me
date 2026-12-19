<?php

namespace Tests\Feature\Passkeys;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Fortify\RecoveryCode;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * The toast that offers a passkey (OffersPasskey) — the one place passkeys are advertised.
 *
 * Offered after a password sign-in by an account that holds no passkey, on either of the two
 * password paths (with and without a two-factor code); never to an account that has one, and
 * never while the feature is off. The toast stays longer than the default and links to the
 * dashboard's passkey section. A passkey sign-in flashes nothing (PasskeyLoginTest).
 */
class PasskeyOfferTest extends TestCase
{
    use RefreshDatabase;
    use RegistersPasskeys;

    /** Sign Ada in with her password, the way the login page does. */
    private function signInWithPassword(): TestResponse
    {
        return $this->postJson('/login', ['name' => 'Ada Lovelace', 'password' => 's3cret-pass']);
    }

    /** Ada, with a password and nothing else. */
    private function ada(): User
    {
        return User::factory()->create(['name' => 'Ada Lovelace', 'password' => Hash::make('s3cret-pass')]);
    }

    #[Test]
    public function a_password_sign_in_without_a_passkey_is_offered_one(): void
    {
        $this->ada();

        $this->signInWithPassword()
            ->assertOk()
            ->assertSessionHas('message', __('auth.passkey_offer', ['name' => 'Ada Lovelace']))
            ->assertSessionHas('type', 'info')
            ->assertSessionHas('duration', 12000)
            ->assertSessionHas('action', [
                'label' => __('auth.passkey_offer_action'),
                'href' => '/dashboard#passkeysSection',
            ]);
    }

    #[Test]
    public function the_offer_reaches_the_dashboard_in_the_users_language(): void
    {
        // The JSON login has no redirect to carry the flash; the page the login page visits next
        // must find it in its props, in the account's language rather than the browser's.
        $this->ada()->forceFill(['locale' => 'en'])->save();

        $this->signInWithPassword()->assertOk();

        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('flash.message', 'Welcome back, Ada Lovelace! If you like, you can also sign in with a passkey — your fingerprint, face or device PIN. Your password keeps working either way.')
            ->where('flash.duration', 12000)
            ->where('flash.action.label', 'Set up a passkey')
            ->where('flash.action.href', '/dashboard#passkeysSection')
            ->where('flash.nonce', fn ($nonce) => is_string($nonce))
            ->etc()
        );
    }

    #[Test]
    public function an_account_that_has_a_passkey_is_offered_nothing(): void
    {
        $this->registerPasskey($this->ada(), SoftwareAuthenticator::forApp());

        $this->signInWithPassword()
            ->assertOk()
            ->assertSessionMissing('message')
            ->assertSessionMissing('action');
    }

    #[Test]
    public function the_two_factor_path_offers_one_too(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $this->ada()->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(
                Collection::times(8, fn () => RecoveryCode::generate())->all()
            )),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->signInWithPassword()
            ->assertJson(['two_factor' => true])
            ->assertSessionMissing('message');

        $this->postJson('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()
            ->assertSessionHas('message', __('auth.passkey_offer', ['name' => 'Ada Lovelace']))
            ->assertSessionHas('action.href', '/dashboard#passkeysSection');
    }

    #[Test]
    public function nothing_is_offered_while_the_feature_is_off(): void
    {
        config(['fortify.features' => array_values(array_filter(
            config('fortify.features'),
            fn ($feature) => $feature !== Features::passkeys(),
        ))]);
        $this->ada();

        $this->signInWithPassword()
            ->assertOk()
            ->assertSessionMissing('message')
            ->assertSessionMissing('action');
    }
}
