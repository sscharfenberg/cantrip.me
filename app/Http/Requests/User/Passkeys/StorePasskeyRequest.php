<?php

namespace App\Http\Requests\User\Passkeys;

use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;

/**
 * Storing a passkey the browser has just created (`POST /user/passkeys`).
 *
 * The package's request, minus the name. It already does the part that matters — checks the
 * credential's shape, deserialises it, and pulls the one-time registration options out of the
 * session (`registrationOptions()`), so a challenge cannot be answered twice. What it adds that
 * this app does not want is a required `name`: the user is never asked for one before the
 * browser's own dialog, because the passkey's AAGUID names it better than they would ("iCloud
 * Keychain" rather than "my Mac" — a synced passkey is on all of their devices).
 * PasskeyController names it after storing; the user can rename it afterwards.
 *
 * Authorization is the route's: `auth`, `verified` and `password.confirm`. A passkey is created
 * for the caller and nobody else, so there is no subject here to own.
 */
class StorePasskeyRequest extends PasskeyRegistrationRequest
{
    /**
     * The credential, exactly as the package checks it — `name` is the only rule dropped.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_diff_key(parent::rules(), ['name' => true]);
    }
}
