<?php

namespace App\Actions\Passkeys;

use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\VerifyPasskey as BaseVerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;

/**
 * laravel/passkeys' assertion check, with one answer told apart: "this passkey is not registered
 * here".
 *
 * The package answers every failure under one key, `credential`, so a passkey this server no
 * longer knows reads exactly like a signature that did not check out. The login page treats them
 * differently: a forgotten passkey is the normal aftermath of removing one on the dashboard while
 * a password manager still holds it, and the page answers it by telling the browser to forget the
 * credential (the WebAuthn Signal API's `signalUnknownCredential`) and the user to sign in with
 * their password — where a failed check is just "try again". Hence its own key,
 * `unknown_credential`.
 *
 * Saying "not registered" tells a caller nothing worth having: a credential id is a random value
 * of at least sixteen bytes that only the authenticator holding it can produce an assertion for,
 * so there is no list of them to walk.
 *
 * Bound in place of the package's action (FortifyServiceProvider), so its login controller
 * resolves this one.
 */
class VerifyPasskey extends BaseVerifyPasskey
{
    /**
     * Find the stored passkey an assertion names, or refuse under `unknown_credential`.
     *
     * Only the not-found case is translated: the parent throws its own exception for exactly
     * that and nothing else, so catching it here cannot swallow a different failure.
     *
     * @throws ValidationException
     */
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        try {
            return parent::getPasskey($credential, $lock);
        } catch (InvalidPasskeyException) {
            throw ValidationException::withMessages([
                'unknown_credential' => __('auth.passkey_unknown'),
            ]);
        }
    }
}
