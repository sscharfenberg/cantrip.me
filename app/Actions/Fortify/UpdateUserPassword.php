<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\UserSessions;
use App\Traits\PasswordValidationRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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

        $user->forceFill([
            'password' => Hash::make($input['password']),
            'remember_token' => Str::random(60),
        ])->save();

        $request = request();
        UserSessions::endAllExcept($user, $request->hasSession() ? $request->session()->getId() : null);

        $guard = Auth::guard(config('fortify.guard'));
        if ($request->cookies->has($guard->getRecallerName())) {
            $guard->login($user, remember: true);
        }
    }
}
