<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;

/**
 * Re-encrypts what the database holds encrypted with the application key —
 * Fortify's `users.two_factor_secret` and `users.two_factor_recovery_codes` —
 * with the current `APP_KEY`, so an old key can be retired.
 *
 * Rotating the key: the new key goes into `APP_KEY` and the old one into
 * `APP_PREVIOUS_KEYS`, through which every value still decrypts; this command
 * then writes each value again under the new key, and `APP_PREVIOUS_KEYS` is
 * emptied. Sessions are not encrypted (`SESSION_ENCRYPT` is off); cookies and
 * signed links made under the old key stop working once it is gone, so
 * everyone signs in once more.
 *
 * All or nothing: one value that no key decrypts aborts the run and changes
 * no row. Running it twice is harmless.
 */
class ReencryptTwoFactor extends Command
{
    /**
     * @var string
     */
    protected $signature = 'users:reencrypt-two-factor';

    /**
     * @var string
     */
    protected $description = 'Re-encrypt the users\' two-factor secrets and recovery codes with the current APP_KEY.';

    private const COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes'];

    public function handle(): int
    {
        try {
            $count = DB::transaction(function (): int {
                $count = 0;
                User::query()
                    ->where(fn ($q) => $q->whereNotNull('two_factor_secret')->orWhereNotNull('two_factor_recovery_codes'))
                    ->select(['id', ...self::COLUMNS])
                    ->lazyById()
                    ->each(function (User $user) use (&$count): void {
                        $values = [];
                        foreach (self::COLUMNS as $column) {
                            $raw = $user->getRawOriginal($column);
                            if ($raw !== null) {
                                $values[$column] = encrypt(decrypt($raw));
                            }
                        }
                        User::query()->whereKey($user->id)->toBase()->update($values);
                        $count++;
                    });

                return $count;
            });
        } catch (DecryptException) {
            $this->components->error('A value decrypts with neither APP_KEY nor APP_PREVIOUS_KEYS; nothing was changed.');

            return self::FAILURE;
        }

        $this->components->info("Re-encrypted the two-factor data of {$count} user(s) with the current key.");

        return self::SUCCESS;
    }
}
