<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Notifications\EmailChangedNotification;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Laravel\Fortify\Features;
use Throwable;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * Enforces unique name and email constraints (ignoring the current user)
     * and project-specific length rules. Changing the email address takes the
     * current password: the address is where password resets go, so whoever
     * holds a session must not be able to redirect them. When the email
     * address changes on a verified user, verification is revoked and a new
     * verification notification is dispatched. Any change of address tells
     * the old one ({@see EmailChangedNotification}). An address compares
     * ignoring case (`users.email` is citext): correcting its capitals is no
     * change. A name is held to the visible-characters rule only when it
     * changes, so an older name never blocks an address change.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        $emailChanges = mb_strtolower((string) ($input['email'] ?? '')) !== mb_strtolower($user->email);
        $nameChanges = ($input['name'] ?? null) !== $user->name;

        Validator::make($input, [
            'name' => [
                'required',
                'string',
                'min:'.User::NAME_MIN,
                'max:'.User::NAME_MAX,
                ...($nameChanges ? ['not_regex:'.User::NAME_INVISIBLE_CHARACTERS] : []),
                Rule::unique('users')->ignore($user->id),
            ],
            'email' => [
                'required',
                'string',
                'email:rfc,dns',
                'max:255',
                Rule::unique('users')->ignore($user->id),
            ],
            'current_password' => [
                Rule::requiredIf($emailChanges),
                'nullable',
                'string',
                'current_password:web',
            ],
        ])->validate();

        $oldEmail = $user->email;

        if ($emailChanges &&
            $user instanceof MustVerifyEmail &&
            Features::enabled(Features::emailVerification())) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
            ])->save();
        }

        if ($emailChanges) {
            $this->tellOldAddress($user, $oldEmail);
        }
    }

    /**
     * Mail the old address about the change. The change is saved by now, so
     * a mail server that is down must not turn it into an error page: the
     * failure is reported and the request goes on.
     */
    private function tellOldAddress(User $user, string $oldEmail): void
    {
        try {
            Notification::route('mail', $oldEmail)
                ->notify((new EmailChangedNotification($user->name, $user->email))->locale($user->preferredLocale()));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Update a previously verified user's profile information.
     *
     * Clears the email verification timestamp and sends a fresh
     * verification notification so the user must re-verify the new address.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();
    }
}
