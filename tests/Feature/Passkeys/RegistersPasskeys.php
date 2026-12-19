<?php

namespace Tests\Feature\Passkeys;

use App\Models\Passkey;
use App\Models\User;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredential;

/**
 * Give a user a passkey the way the dashboard does — the package's own options and its own
 * attestation check — without the HTTP round trip and its password confirmation.
 *
 * For tests whose subject is what happens AFTER a passkey exists (signing in with it, listing
 * it, renaming it). Registration over HTTP is PasskeyManagementTest's subject and goes through
 * the routes there.
 */
trait RegistersPasskeys
{
    /**
     * Register `$authenticator` as one of `$user`'s passkeys and return the stored row.
     *
     * The authenticator remembers the user handle it was given, so it can sign in afterwards
     * exactly as a discoverable credential does.
     */
    protected function registerPasskey(User $user, SoftwareAuthenticator $authenticator, string $name = 'Passkey'): Passkey
    {
        $options = app(GenerateRegistrationOptions::class)($user);

        $response = $authenticator->register(WebAuthn::toBrowserArray($options));

        $credential = WebAuthn::fromJson(json_encode($response, JSON_THROW_ON_ERROR), PublicKeyCredential::class);

        /** @var Passkey $passkey */
        $passkey = app(StorePasskey::class)($user, $name, $credential, $options);

        return $passkey;
    }
}
