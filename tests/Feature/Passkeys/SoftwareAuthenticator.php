<?php

namespace Tests\Feature\Passkeys;

use Laravel\Passkeys\Passkeys;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;

/**
 * A passkey authenticator in PHP — a real P-256 key that registers and signs exactly as a
 * browser's would, so a feature test drives the server's WebAuthn checks rather than a fake of them.
 *
 * WHY NOT FAKE `VerifyPasskey` / `StorePasskey`: those two classes ARE the security of the
 * feature — the challenge taken from the session, the origin, the relying-party hash, the
 * signature, the counter. A test that swaps them out proves only that a controller calls
 * something. This one produces the bytes an authenticator produces, and the package's own
 * validators accept or refuse them.
 *
 * It does the minimum the ceremony needs and nothing more: "none" attestation (the only format
 * the package registers), ES256, user present + verified, a discoverable credential that
 * remembers its user handle — the shape of a synced platform passkey. A hand-rolled CBOR
 * encoder covers the four types an attestation object and a COSE key are made of.
 */
final class SoftwareAuthenticator
{
    /** The AAGUID of Apple's password manager — so a registration has a provider to be named after. */
    public const string APPLE_PASSWORDS = 'fbfc3007-154e-4ecc-8c0b-6e020557d7bd';

    /** The all-zero AAGUID an authenticator sends when it will not say what it is. */
    public const string UNKNOWN = '00000000-0000-0000-0000-000000000000';

    /** The credential's private key — generated per instance, never stored. */
    private OpenSSLAsymmetricKey $key;

    /** The raw credential id. */
    public readonly string $credentialId;

    /** The user handle registration was given, raw — a discoverable credential returns it on every sign-in. */
    private ?string $userHandle = null;

    /** The signature counter; each assertion counts up, as a hardware key's does. */
    private int $counter = 0;

    /** Build an authenticator for one relying party, answering from one origin, with one AAGUID. */
    public function __construct(
        private readonly string $rpId,
        private readonly string $origin,
        private readonly string $aaguid = self::UNKNOWN,
    ) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('OpenSSL could not make a P-256 key.');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /**
     * An authenticator for THIS app as configured — its relying party and its first allowed
     * origin — so the tests follow whatever APP_URL the suite runs under.
     */
    public static function forApp(string $aaguid = self::UNKNOWN): self
    {
        return new self(Passkeys::relyingPartyId(), Passkeys::allowedOrigins()[0], $aaguid);
    }

    /** The credential id as the server stores it (`passkeys.credential_id`): base64url, unpadded. */
    public function id(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->credentialId);
    }

    /**
     * Answer a registration challenge — what `navigator.credentials.create()` hands the page,
     * in the JSON form @simplewebauthn sends.
     *
     * @param  array<string, mixed>  $options  the `options` the registration-options route returned
     * @return array<string, mixed>
     */
    public function register(array $options): array
    {
        $this->userHandle = Base64UrlSafe::decodeNoPadding($options['user']['id']);

        $clientData = $this->clientData('webauthn.create', $options['challenge']);

        $authData = hash('sha256', $this->rpId, true)
            .chr(0x45) // attested credential data + user verified + user present
            .pack('N', $this->counter)
            .hex2bin(str_replace('-', '', $this->aaguid))
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$this->coseKey();

        $attestationObject = self::map([
            self::text('fmt') => self::text('none'),
            self::text('attStmt') => self::map([]),
            self::text('authData') => self::bytes($authData),
        ]);

        return [
            'id' => $this->id(),
            'rawId' => $this->id(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'attestationObject' => Base64UrlSafe::encodeUnpadded($attestationObject),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /**
     * Answer a sign-in challenge — what `navigator.credentials.get()` hands the page.
     *
     * The signature covers the authenticator data and the hash of the client data, which is
     * what binds it to this challenge, this origin and this relying party at once.
     *
     * The two overrides forge what a phishing page would hand over: a signature made on another
     * origin, or one made for another relying party.
     *
     * @param  array<string, mixed>  $options  the `options` the login-options route returned
     * @param  string|null  $origin  where the page claims to be; defaults to this app's origin
     * @param  string|null  $rpId  the relying party the authenticator signs for; defaults to this app's
     * @return array<string, mixed>
     */
    public function assert(array $options, ?string $origin = null, ?string $rpId = null): array
    {
        $clientData = $this->clientData('webauthn.get', $options['challenge'], $origin);

        $authData = hash('sha256', $rpId ?? $this->rpId, true)
            .chr(0x05) // user verified + user present
            .pack('N', ++$this->counter);

        if (! openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('OpenSSL could not sign the assertion.');
        }

        return [
            'id' => $this->id(),
            'rawId' => $this->id(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => $this->userHandle === null ? null : Base64UrlSafe::encodeUnpadded($this->userHandle),
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /** The client data a browser collects for a ceremony: its type, the challenge, the origin. */
    private function clientData(string $type, string $challenge, ?string $origin = null): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $origin ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The public key as a COSE EC2 map — kty 2, alg -7 (ES256), crv 1 (P-256), x, y.
     *
     * OpenSSL hands back the coordinates as big numbers, which drop leading zero bytes; COSE
     * wants exactly 32 each, so they are padded back.
     */
    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->key);
        if ($details === false) {
            throw new RuntimeException('OpenSSL could not read the public key.');
        }

        return self::map([
            self::int(1) => self::int(2),
            self::int(3) => self::int(-7),
            self::int(-1) => self::int(1),
            self::int(-2) => self::bytes(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            self::int(-3) => self::bytes(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
        ]);
    }

    /** A CBOR head: the major type and the argument, in the shortest form that holds it. */
    private static function head(int $major, int $argument): string
    {
        return match (true) {
            $argument < 24 => chr(($major << 5) | $argument),
            $argument < 0x100 => chr(($major << 5) | 24).chr($argument),
            $argument < 0x10000 => chr(($major << 5) | 25).pack('n', $argument),
            default => chr(($major << 5) | 26).pack('N', $argument),
        };
    }

    /** A CBOR integer — major type 0 for zero and up, 1 for negatives (stored as -1 - n). */
    private static function int(int $value): string
    {
        return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
    }

    /** A CBOR byte string. */
    private static function bytes(string $value): string
    {
        return self::head(2, strlen($value)).$value;
    }

    /** A CBOR text string. */
    private static function text(string $value): string
    {
        return self::head(3, strlen($value)).$value;
    }

    /**
     * A CBOR map from already-encoded keys to already-encoded values, in the order given.
     *
     * @param  array<string, string>  $pairs
     */
    private static function map(array $pairs): string
    {
        $out = self::head(5, count($pairs));
        foreach ($pairs as $key => $value) {
            $out .= $key.$value;
        }

        return $out;
    }
}
