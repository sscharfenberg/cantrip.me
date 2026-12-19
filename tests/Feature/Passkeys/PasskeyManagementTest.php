<?php

namespace Tests\Feature\Passkeys;

use App\Models\Passkey;
use App\Models\User;
use App\Notifications\PasskeyAddedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkeys;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The dashboard's passkey section (docs/passkeys.md → the dashboard): the props it reads, and the
 * four routes behind it.
 *
 * Adding and removing sit behind a recent password confirmation, answered 423 over JSON so the
 * page can ask for the password and try again; renaming does not, because a name changes nothing
 * about who can sign in. Every route answers 404 for a passkey that is not the user's — a 403
 * would confirm somebody else's exists. A new passkey is named after the password manager that
 * holds it, from its AAGUID, falling back to "Passkey".
 */
class PasskeyManagementTest extends TestCase
{
    use RefreshDatabase;
    use RegistersPasskeys;

    /** Act as `$user` with a password confirmation the `password.confirm` gate accepts. */
    private function confirmedAs(User $user): self
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /** Run the dashboard's registration over HTTP: options, the authenticator's answer, the store. */
    private function addPasskey(SoftwareAuthenticator $authenticator): TestResponse
    {
        $options = $this->getJson('/user/passkeys/options')->assertOk()->json('options');

        return $this->postJson('/user/passkeys', ['credential' => $authenticator->register($options)]);
    }

    #[Test]
    public function the_dashboard_lists_the_users_own_passkeys_oldest_first(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace']);
        $first = $this->registerPasskey($user, SoftwareAuthenticator::forApp(), 'Laptop');
        $this->travel(1)->minutes();
        $second = $this->registerPasskey($user, SoftwareAuthenticator::forApp(), 'Phone');
        $this->registerPasskey(User::factory()->create(), SoftwareAuthenticator::forApp(), 'Not hers');

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.passkeys', true)
                ->has('passkeys', 2)
                ->where('passkeys.0.id', $first->id)
                ->where('passkeys.0.name', 'Laptop')
                ->where('passkeys.0.credentialId', $first->credential_id)
                ->where('passkeys.0.lastUsedAt', null)
                ->where('passkeys.0.createdAt', fn ($at) => is_string($at))
                ->where('passkeys.1.id', $second->id)
                ->where('passkeyAccount.name', 'Ada Lovelace')
                ->where('passkeyAccount.displayName', 'Ada Lovelace')
                ->etc()
            );
    }

    #[Test]
    public function the_signal_api_user_id_is_the_one_registration_hands_the_browser(): void
    {
        // The Signal API matches a passkey to its account by this id, so the dashboard must spell
        // it byte for byte as the registration options did, or the browser updates nothing.
        $user = User::factory()->create();

        $registered = $this->confirmedAs($user)->getJson('/user/passkeys/options')->json('options');
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('passkeyAccount.userId', $registered['user']['id'])
            ->where('passkeyAccount.rpId', $registered['rp']['id'])
            ->etc()
        );
    }

    #[Test]
    public function the_password_prompt_is_told_the_window_password_confirm_enforces(): void
    {
        // The prompt says "for the next 3 hours"; it must be the number the middleware reads, or
        // a changed setting would make the sentence a promise the server does not keep.
        config(['auth.password_timeout' => 900]);

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('passwordConfirmSeconds', 900)->etc());
    }

    #[Test]
    public function the_section_is_absent_while_the_feature_is_off(): void
    {
        config(['fortify.features' => array_values(array_filter(
            config('fortify.features'),
            fn ($feature) => $feature !== Features::passkeys(),
        ))]);

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.passkeys', false)
                ->missing('passkeys')
                ->missing('passkeyAccount')
                ->missing('passwordConfirmSeconds')
            );
    }

    #[Test]
    public function adding_a_passkey_asks_for_the_password_first(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/user/passkeys/options')->assertStatus(423);
        $this->postJson('/user/passkeys', ['credential' => []])->assertStatus(423);
    }

    #[Test]
    public function an_account_whose_address_is_unverified_cannot_add_one(): void
    {
        // An address change leaves the session signed in but unverified; a passkey made then could
        // not sign in anyway (the login gate), and the dashboard itself is behind `verified`.
        $this->confirmedAs(User::factory()->reverifying()->create());

        $this->getJson('/user/passkeys/options')->assertForbidden();
        $this->postJson('/user/passkeys', ['credential' => []])->assertForbidden();
    }

    #[Test]
    public function a_new_passkey_is_named_after_the_password_manager_that_holds_it(): void
    {
        $user = User::factory()->create();
        $this->confirmedAs($user);

        $response = $this->addPasskey(SoftwareAuthenticator::forApp(SoftwareAuthenticator::APPLE_PASSWORDS))
            ->assertCreated()
            ->assertJsonPath('name', 'Apple Passwords');

        $passkey = $user->passkeys()->sole();
        $this->assertSame($passkey->id, $response->json('id'));
        $this->assertSame('Apple Passwords', $passkey->name);
    }

    #[Test]
    public function every_new_passkey_is_announced_by_mail_under_the_name_it_ends_up_with(): void
    {
        // A passkey survives a password change, so it must never be added unnoticed.
        Notification::fake();
        $user = User::factory()->create();
        $this->confirmedAs($user);

        $this->addPasskey(SoftwareAuthenticator::forApp(SoftwareAuthenticator::APPLE_PASSWORDS))->assertCreated();

        Notification::assertSentTo($user, PasskeyAddedNotification::class, function (PasskeyAddedNotification $notification) use ($user) {
            $mail = $notification->toMail($user);

            return $notification->passkeyName === 'Apple Passwords'
                && $mail->actionUrl === route('dashboard').'#passkeysSection';
        });
        Notification::assertCount(1);
    }

    #[Test]
    public function the_mail_is_written_in_both_languages(): void
    {
        // Which of the two a holder receives is the framework's choice (User implements
        // HasLocalePreference, as for every other mail); what this pins is that both exist and
        // carry the passkey's name.
        $render = function (string $locale): string {
            App::setLocale($locale);

            return (string) (new PasskeyAddedNotification('Apple Passwords'))->toMail(User::factory()->make())->render();
        };

        $this->assertStringContainsString('„Apple Passwords“', $render('de'));
        $this->assertStringContainsString('Meine Passkeys anzeigen', $render('de'));
        $this->assertStringContainsString('“Apple Passwords”', $render('en'));
        $this->assertStringContainsString('Show my passkeys', $render('en'));
    }

    #[Test]
    public function a_mail_server_that_refuses_does_not_undo_an_addition_that_succeeded(): void
    {
        Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP said no'));
        $user = User::factory()->create();
        $this->confirmedAs($user);

        $this->addPasskey(SoftwareAuthenticator::forApp())->assertCreated();

        $this->assertSame(1, $user->passkeys()->count());
    }

    #[Test]
    public function a_passkey_that_will_not_say_what_holds_it_is_called_passkey(): void
    {
        $user = User::factory()->create();
        $this->confirmedAs($user);

        $this->addPasskey(SoftwareAuthenticator::forApp())->assertCreated()->assertJsonPath('name', 'Passkey');
    }

    #[Test]
    public function a_registration_made_on_another_origin_is_refused(): void
    {
        $user = User::factory()->create();
        $this->confirmedAs($user);
        $authenticator = new SoftwareAuthenticator(Passkeys::relyingPartyId(), 'https://phish.example');

        $this->addPasskey($authenticator)->assertUnprocessable()->assertJsonValidationErrors('credential');
        $this->assertSame(0, $user->passkeys()->count());
    }

    #[Test]
    public function one_credential_cannot_be_added_twice(): void
    {
        $user = User::factory()->create();
        $this->confirmedAs($user);
        $authenticator = SoftwareAuthenticator::forApp();

        $this->addPasskey($authenticator)->assertCreated();
        $this->addPasskey($authenticator)->assertUnprocessable()->assertJsonValidationErrors('credential');

        $this->assertSame(1, $user->passkeys()->count());
    }

    #[Test]
    public function a_registration_challenge_answers_one_attempt_only(): void
    {
        $user = User::factory()->create();
        $this->confirmedAs($user);
        $options = $this->getJson('/user/passkeys/options')->json('options');

        $this->postJson('/user/passkeys', ['credential' => SoftwareAuthenticator::forApp()->register($options)])
            ->assertCreated();
        $this->postJson('/user/passkeys', ['credential' => SoftwareAuthenticator::forApp()->register($options)])
            ->assertUnprocessable();

        $this->assertSame(1, $user->passkeys()->count());
    }

    #[Test]
    public function a_passkey_can_be_renamed_without_the_password(): void
    {
        $user = User::factory()->create();
        $passkey = $this->registerPasskey($user, SoftwareAuthenticator::forApp());

        $this->actingAs($user)->from('/dashboard')
            ->patch("/user/passkeys/{$passkey->id}", ['name' => '  Yellow key  '])
            ->assertRedirect('/dashboard')
            ->assertSessionHas('message', __('auth.passkey_renamed'));

        $this->assertSame('Yellow key', $passkey->fresh()->name);
    }

    #[Test]
    public function a_name_must_be_given_and_fit_the_column(): void
    {
        $user = User::factory()->create();
        $passkey = $this->registerPasskey($user, SoftwareAuthenticator::forApp(), 'Laptop');
        $this->actingAs($user);

        $this->patch("/user/passkeys/{$passkey->id}", ['name' => '   '])
            ->assertSessionHasErrors(['name' => __('auth.passkey_name_required')]);
        $this->patch("/user/passkeys/{$passkey->id}", ['name' => ['x']])->assertSessionHasErrors('name');
        $this->patch("/user/passkeys/{$passkey->id}", ['name' => str_repeat('x', 61)])
            ->assertSessionHasErrors(['name' => __('auth.passkey_name_max', ['max' => 60])]);
        $this->patch("/user/passkeys/{$passkey->id}", ['name' => str_repeat('x', 60)])->assertSessionHasNoErrors();
    }

    #[Test]
    public function removing_a_passkey_asks_for_the_password_first(): void
    {
        $user = User::factory()->create();
        $passkey = $this->registerPasskey($user, SoftwareAuthenticator::forApp());

        $this->actingAs($user)->deleteJson("/user/passkeys/{$passkey->id}")->assertStatus(423);
        $this->assertModelExists($passkey);

        $this->confirmedAs($user)->deleteJson("/user/passkeys/{$passkey->id}")->assertNoContent();
        $this->assertModelMissing($passkey);
    }

    #[Test]
    public function somebody_elses_passkey_is_not_found_rather_than_forbidden(): void
    {
        $theirs = $this->registerPasskey(User::factory()->create(), SoftwareAuthenticator::forApp(), 'Theirs');
        $this->confirmedAs(User::factory()->create());

        $this->patchJson("/user/passkeys/{$theirs->id}", ['name' => 'Mine now'])->assertNotFound();
        $this->deleteJson("/user/passkeys/{$theirs->id}")->assertNotFound();

        $this->assertSame('Theirs', $theirs->fresh()->name);
    }

    #[Test]
    public function an_id_that_is_no_passkey_is_not_found(): void
    {
        $this->confirmedAs(User::factory()->create());

        $this->patchJson('/user/passkeys/'.Str::uuid(), ['name' => 'x'])->assertNotFound();
        $this->deleteJson('/user/passkeys/not-a-uuid')->assertNotFound();
    }

    #[Test]
    public function the_management_routes_need_a_signed_in_user(): void
    {
        $passkey = $this->registerPasskey(User::factory()->create(), SoftwareAuthenticator::forApp());

        $this->getJson('/user/passkeys/options')->assertUnauthorized();
        $this->postJson('/user/passkeys', [])->assertUnauthorized();
        $this->patchJson("/user/passkeys/{$passkey->id}", ['name' => 'x'])->assertUnauthorized();
        $this->deleteJson("/user/passkeys/{$passkey->id}")->assertUnauthorized();
    }

    #[Test]
    public function deleting_the_account_takes_its_passkeys_with_it(): void
    {
        $user = User::factory()->create();
        $passkey = $this->registerPasskey($user, SoftwareAuthenticator::forApp());

        $user->delete();

        $this->assertModelMissing($passkey);
        $this->assertSame(0, Passkey::query()->count());
    }
}
