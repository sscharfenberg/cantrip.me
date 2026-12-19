/******************************************************************************
 * The user's passkeys, as the dashboard receives them (DashboardController::passkeyProps).
 *
 * Raw on the wire: instants are ISO-8601 and formatted in the user's locale on the client.
 *****************************************************************************/

/** One passkey the user may sign in with. */
export type Passkey = {
    /** UUID — :key, and the route parameter for rename and remove. */
    id: string;
    /** The password manager that holds it ("iCloud Keychain"), "Passkey", or the user's own name for it. */
    name: string;
    /** The credential id, base64url — handed to the browser when the list changes (the Signal API). */
    credentialId: string;
    /** When it was added. */
    createdAt: string | null;
    /** When it last signed the user in; null for one never used. */
    lastUsedAt: string | null;
};

/**
 * What the WebAuthn Signal API calls this account, so the dashboard can keep the user's password
 * manager in step with the server (docs/passkeys.md → the Signal API).
 */
export type PasskeyAccount = {
    /** The relying party — the host passkeys are bound to. */
    rpId: string;
    /** The user handle, base64url, exactly as registration sent it. */
    userId: string;
    /** The account name a password manager files the passkey under — the login name. */
    name: string;
    /** The longer label beside it — also the login name. */
    displayName: string;
};

/** The props the passkey section reads; all absent while the feature is off. */
export type PasskeyPageProps = {
    passkeys: Passkey[];
    passkeyAccount: PasskeyAccount;
    /** How long one password confirmation lasts, in seconds (`auth.password_timeout`). */
    passwordConfirmSeconds: number;
};
