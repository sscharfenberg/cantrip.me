<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Rotating the application key: with the old key in `APP_PREVIOUS_KEYS`,
 * `users:reencrypt-two-factor` writes every two-factor value again under the
 * new key, after which the old key can go.
 */
class ReencryptTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_two_factor_data_survives_retiring_the_old_key(): void
    {
        $oldKey = $this->newKey();
        $newKey = $this->newKey();
        $this->useKeys($oldKey);
        $enrolled = $this->userWithTwoFactor('SECRET234', ['code-one', 'code-two']);
        $secretOnly = User::factory()->create(['two_factor_secret' => encrypt('ONLYSECRET')]);
        $without = User::factory()->create();
        $updatedAt = $enrolled->fresh()->updated_at;

        $this->travel(5)->minutes();
        $this->useKeys($newKey, $oldKey);
        $this->artisan('users:reencrypt-two-factor')
            ->expectsOutputToContain('2 user(s)')
            ->assertSuccessful();

        $this->useKeys($newKey);
        $enrolled = $enrolled->fresh();
        $this->assertSame('SECRET234', decrypt($enrolled->two_factor_secret));
        $this->assertSame(['code-one', 'code-two'], $enrolled->recoveryCodes());
        $this->assertSame('ONLYSECRET', decrypt($secretOnly->fresh()->two_factor_secret));
        $this->assertNull($secretOnly->fresh()->two_factor_recovery_codes);
        $this->assertNull($without->fresh()->two_factor_secret);
        $this->assertEquals($updatedAt, $enrolled->updated_at);
    }

    #[Test]
    public function a_value_no_key_decrypts_changes_nothing(): void
    {
        $lostKey = $this->newKey();
        $oldKey = $this->newKey();
        $newKey = $this->newKey();
        // Ids in walking order: the readable row is re-encrypted before the
        // unreadable one fails the run.
        $this->useKeys($oldKey);
        $readable = $this->userWithTwoFactor('READABLE', ['a'], '00000000-0000-4000-8000-000000000001');
        $this->useKeys($lostKey);
        $this->userWithTwoFactor('UNREADABLE', ['b'], 'ffffffff-0000-4000-8000-000000000001');
        $before = $readable->fresh()->getRawOriginal('two_factor_secret');

        $this->useKeys($newKey, $oldKey);
        $this->artisan('users:reencrypt-two-factor')->assertFailed();

        $this->assertSame($before, $readable->fresh()->getRawOriginal('two_factor_secret'));
    }

    /**
     * @param  list<string>  $codes
     */
    private function userWithTwoFactor(string $secret, array $codes, ?string $id = null): User
    {
        $user = User::factory()->make([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode($codes)),
            'two_factor_confirmed_at' => now(),
        ]);
        $user->id = $id;
        $user->save();

        return $user;
    }

    private function newKey(): string
    {
        return 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
    }

    /**
     * Points `encrypt()` / `decrypt()` at these keys, as a changed `.env`
     * and a fresh process would.
     */
    private function useKeys(string $key, string ...$previous): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }
}
