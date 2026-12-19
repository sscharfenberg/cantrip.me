<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Services\UserSessions;
use App\Traits\PasswordValidationRules;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * Verifies the current password, enforces the shared password rules
     * (length + entropy) with confirmation, then hashes and persists the new
     * password. Whoever else held a session or a "remember me" cookie of this
     * account is signed out: the other sessions end and the remember token
     * rotates. This device stays signed in, and stays remembered if it was.
     * Then the account holder is mailed — a password change is the one
     * security event a thief would want to go unnoticed; through `rescue()`,
     * so a mail server that refuses cannot undo a change that succeeded.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => [...$this->passwordRules(), 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ])->validate();

        $user->forceFill(['password' => Hash::make($input['password'])])->save();

        $request = request();
        $current = $request->hasSession() ? $request->session()->getId() : null;
        UserSessions::forgetRememberedDevices($user, $request, fn () => UserSessions::endAllExcept($user, $current));

        rescue(fn () => $user->notify(new PasswordChangedNotification));
    }
}
