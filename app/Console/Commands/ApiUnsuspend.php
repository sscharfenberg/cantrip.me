<?php

namespace App\Console\Commands;

use App\Models\ApiViolation;
use App\Models\User;
use App\Services\PublicApi\ApiViolations;
use Illuminate\Console\Command;

/**
 * Lifts an account's public API suspension (ApiViolations) — the only way it ends. Without an
 * account, lists the suspended ones: name, address, since when, and in how many minutes of the
 * days that led to it requests were refused. Lifting forgets those days too, so the next refused request does not
 * suspend the account again at once.
 */
class ApiUnsuspend extends Command
{
    /**
     * @var string
     */
    protected $signature = 'api:unsuspend {user? : The account\'s email address or id}';

    /**
     * @var string
     */
    protected $description = 'Lift an account\'s public API suspension, or list the suspended accounts.';

    public function handle(): int
    {
        $account = $this->argument('user');
        if (! is_string($account) || $account === '') {
            return $this->list();
        }

        $user = User::query()->where('email', $account)->first()
            ?? (preg_match('/^[0-9a-f-]{36}$/i', $account) === 1 ? User::query()->find($account) : null);
        if ($user === null) {
            $this->components->error("No account with the address or id {$account}.");

            return self::FAILURE;
        }
        if ($user->api_suspended_at === null) {
            $this->components->warn("The API access of {$user->email} is not suspended.");

            return self::SUCCESS;
        }

        ApiViolations::lift($user);
        $this->components->info("Lifted the API suspension of {$user->email}.");

        return self::SUCCESS;
    }

    private function list(): int
    {
        $users = User::query()->whereNotNull('api_suspended_at')->orderBy('api_suspended_at')->get();
        if ($users->isEmpty()) {
            $this->components->info('No account\'s API access is suspended.');

            return self::SUCCESS;
        }

        $this->table(
            ['Name', 'Email', 'Suspended at', 'Minutes refused'],
            $users->map(fn (User $user): array => [
                $user->name,
                $user->email,
                $user->api_suspended_at?->toDateTimeString(),
                (int) ApiViolation::query()->where('user_id', $user->id)->sum('refused_minutes'),
            ])->all(),
        );
        $this->line('Lift one with: php artisan api:unsuspend <email>');

        return self::SUCCESS;
    }
}
