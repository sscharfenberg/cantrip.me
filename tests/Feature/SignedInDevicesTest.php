<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Services\UserSessions;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The dashboard's "Signed-in devices" (UserSessions, User\SessionController) and the mail a
 * password change sends.
 *
 * Sessions are database rows here, as on the servers; each request names its session through the
 * session cookie, so the test knows which row is "this device".
 */
class SignedInDevicesTest extends TestCase
{
    use RefreshDatabase;

    /** Session ids are 40 alphanumeric characters, or the store makes up a new one. */
    private const string THIS_DEVICE = 'thisdevice0000000000000000000000000000aa';

    private const string OTHER_DEVICE = 'otherdevice000000000000000000000000000bb';

    private const string STALE_DEVICE = 'staledevice000000000000000000000000000cc';

    private const string THEIR_DEVICE = 'theirdevice000000000000000000000000000dd';

    private const string STRONG_PASSWORD = 'Velvet-Harbor-Quartz-91!';

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // No garbage collection: its lottery would delete the stale row in 2% of requests.
        config(['session.driver' => 'database', 'session.lottery' => [0, 100]]);
        $this->user = User::factory()->create(['remember_token' => 'the-old-remember-token']);
        $this->other = User::factory()->create();

        // The other device was active more recently: "this device first" is not the time order.
        $this->insertSession(self::THIS_DEVICE, $this->user, time() - 120);
        $this->insertSession(self::OTHER_DEVICE, $this->user, time() - 60, 'Mozilla/5.0 (iPhone) Safari', '203.0.113.7');
        $this->insertSession(self::STALE_DEVICE, $this->user, time() - 60 * ((int) config('session.lifetime') + 5));
        $this->insertSession(self::THEIR_DEVICE, $this->other, time());
    }

    private function insertSession(string $id, User $user, int $lastActivity, string $agent = 'test', string $ip = '127.0.0.1'): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => $ip,
            'user_agent' => $agent,
            'payload' => '',
            'last_activity' => $lastActivity,
        ]);
    }

    /** Signed in on this device, with the password confirmed. */
    private function onThisDevice(bool $confirmed = true): static
    {
        // withCredentials: a JSON request in a test sends no cookies otherwise.
        $this->actingAs($this->user)->withCredentials()->withCookie(config('session.cookie'), self::THIS_DEVICE);

        return $confirmed ? $this->withSession(['auth.password_confirmed_at' => time()]) : $this;
    }

    /** @return list<string> */
    private function sessionIds(): array
    {
        return DB::table('sessions')->orderBy('id')->pluck('id')->all();
    }

    private function guard(): SessionGuard
    {
        $guard = Auth::guard('web');
        $this->assertInstanceOf(SessionGuard::class, $guard);

        return $guard;
    }

    /** The cookie "remember me" leaves on a device, as it would carry the given token. */
    private function rememberCookie(string $token): string
    {
        return $this->user->id.'|'.$token.'|'.$this->guard()->hashPasswordForCookie($this->user->password);
    }

    #[Test]
    public function the_dashboard_lists_the_users_own_live_sessions_this_device_first_and_never_an_id(): void
    {
        $response = $this->onThisDevice()->get('/dashboard');

        $response->assertInertia(fn (Assert $page) => $page
            ->has('sessions', 2)
            ->where('sessions.0.key', UserSessions::keyOf(self::THIS_DEVICE))
            ->where('sessions.0.current', true)
            ->where('sessions.1.key', UserSessions::keyOf(self::OTHER_DEVICE))
            ->where('sessions.1.current', false)
            ->where('sessions.1.ipAddress', '203.0.113.7')
            ->where('sessions.1.userAgent', 'Mozilla/5.0 (iPhone) Safari')
            ->where('passwordConfirmSeconds', (int) config('auth.password_timeout'))
        );
        foreach ([self::THIS_DEVICE, self::OTHER_DEVICE, self::STALE_DEVICE, self::THEIR_DEVICE] as $id) {
            $this->assertStringNotContainsString($id, (string) $response->getContent());
        }
    }

    #[Test]
    public function a_key_is_opaque_and_the_same_for_the_same_session(): void
    {
        $key = UserSessions::keyOf(self::OTHER_DEVICE);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        $this->assertSame($key, UserSessions::keyOf(self::OTHER_DEVICE));
        $this->assertNotSame($key, UserSessions::keyOf(self::THIS_DEVICE));
    }

    #[Test]
    public function signing_out_a_device_ends_its_session_only(): void
    {
        $this->onThisDevice()
            ->deleteJson('/user/sessions/'.UserSessions::keyOf(self::OTHER_DEVICE))
            ->assertNoContent();

        $this->assertSame([self::STALE_DEVICE, self::THEIR_DEVICE, self::THIS_DEVICE], $this->sessionIds());
    }

    #[Test]
    public function another_users_session_answers_404_and_survives(): void
    {
        $this->onThisDevice()
            ->deleteJson('/user/sessions/'.UserSessions::keyOf(self::THEIR_DEVICE))
            ->assertNotFound();

        $this->assertContains(self::THEIR_DEVICE, $this->sessionIds());
        $this->assertSame('the-old-remember-token', $this->user->fresh()->remember_token);
    }

    #[Test]
    public function this_device_is_not_signed_out_from_the_list(): void
    {
        $this->onThisDevice()
            ->deleteJson('/user/sessions/'.UserSessions::keyOf(self::THIS_DEVICE))
            ->assertNotFound();
    }

    #[Test]
    public function signing_out_everywhere_else_keeps_only_this_device(): void
    {
        $this->onThisDevice()->deleteJson('/user/sessions')->assertNoContent();

        $this->assertSame([self::THEIR_DEVICE, self::THIS_DEVICE], $this->sessionIds());
    }

    #[Test]
    public function both_ask_for_the_password_first(): void
    {
        $this->onThisDevice(confirmed: false)->deleteJson('/user/sessions')->assertStatus(423);
        $this->onThisDevice(confirmed: false)
            ->deleteJson('/user/sessions/'.UserSessions::keyOf(self::OTHER_DEVICE))
            ->assertStatus(423);

        $this->assertCount(4, $this->sessionIds());
    }

    #[Test]
    public function a_signed_out_device_cannot_sign_back_in_with_its_remember_cookie(): void
    {
        $recallerName = $this->guard()->getRecallerName();
        $removedDevicesCookie = $this->rememberCookie('the-old-remember-token');

        // Before: the cookie alone signs a device in.
        $this->withCookie($recallerName, $removedDevicesCookie)->get('/dashboard')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];

        $this->onThisDevice()
            ->deleteJson('/user/sessions/'.UserSessions::keyOf(self::OTHER_DEVICE))
            ->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];
        $this->flushSession();

        $this->withCookie($recallerName, $removedDevicesCookie)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    #[Test]
    public function this_device_stays_remembered_with_the_new_token(): void
    {
        $recallerName = $this->guard()->getRecallerName();

        $response = $this->onThisDevice()
            ->withCookie($recallerName, $this->rememberCookie('the-old-remember-token'))
            ->deleteJson('/user/sessions')
            ->assertNoContent();

        $newToken = $this->user->fresh()->remember_token;
        $this->assertNotSame('the-old-remember-token', $newToken);
        $this->assertStringContainsString('|'.$newToken.'|', (string) $response->getCookie($recallerName)?->getValue());
    }

    #[Test]
    public function a_stale_remember_cookie_is_cleared_rather_than_renewed(): void
    {
        $recallerName = $this->guard()->getRecallerName();

        $response = $this->onThisDevice()
            ->withCookie($recallerName, $this->rememberCookie('a-token-rotated-long-ago'))
            ->deleteJson('/user/sessions')
            ->assertNoContent();

        $response->assertCookieExpired($recallerName);
    }

    #[Test]
    public function another_users_remember_cookie_is_cleared_rather_than_renewed(): void
    {
        $recallerName = $this->guard()->getRecallerName();
        // The same token as this user's: only the id tells the cookie apart.
        $this->other->forceFill(['remember_token' => 'the-old-remember-token'])->save();
        $theirs = $this->other->id.'|'.$this->other->getRememberToken().'|'.$this->guard()->hashPasswordForCookie($this->other->password);

        $response = $this->onThisDevice()
            ->withCookie($recallerName, $theirs)
            ->deleteJson('/user/sessions')
            ->assertNoContent();

        $response->assertCookieExpired($recallerName);
    }

    #[Test]
    public function this_device_gets_no_remember_cookie_it_did_not_have(): void
    {
        $response = $this->onThisDevice()->deleteJson('/user/sessions')->assertNoContent();

        $response->assertCookieMissing($this->guard()->getRecallerName());
        $this->assertNotSame('the-old-remember-token', $this->user->fresh()->remember_token);
    }

    #[Test]
    public function without_database_sessions_there_is_nothing_to_list(): void
    {
        config(['session.driver' => 'array']);

        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('sessions', []));
    }

    #[Test]
    public function a_password_change_is_mailed(): void
    {
        Notification::fake();

        $this->onThisDevice(confirmed: false)->put('/user/password', [
            'current_password' => 'password',
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->user, PasswordChangedNotification::class);
        $this->assertSame([self::THEIR_DEVICE, self::THIS_DEVICE], $this->sessionIds());
    }

    #[Test]
    public function a_password_reset_is_mailed(): void
    {
        Notification::fake();
        // An address the `email:rfc,dns` rule of the reset form accepts.
        $this->user->forceFill(['email' => 'reset-test@cantrip.me'])->save();
        $token = Password::broker(config('fortify.passwords'))->createToken($this->user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $this->user->email,
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
        ])->assertRedirect(route('login'));

        Notification::assertSentTo($this->user, PasswordChangedNotification::class);
    }

    #[Test]
    public function the_mail_links_to_the_forgot_password_page(): void
    {
        $mail = (new PasswordChangedNotification)->toMail($this->user);

        $this->assertSame(route('forgot'), $mail->actionUrl);
        $this->assertSame(__('email.password_changed.subject'), $mail->subject);
    }
}
