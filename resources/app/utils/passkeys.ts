/******************************************************************************
 * passkeys
 * What the login page and the dashboard's passkey section share: reading what went wrong in a
 * WebAuthn ceremony, and the JSON requests the ceremonies ride on (docs/passkeys.md).
 *
 * The ceremonies themselves are @simplewebauthn/browser's (`startAuthentication`,
 * `startRegistration`, `sendSignal`); the server half is laravel/passkeys behind the routes in
 * routes/web.auth.php.
 *****************************************************************************/
import { WebAuthnError } from "@simplewebauthn/browser";
import type {
    PublicKeyCredentialCreationOptionsJSON,
    PublicKeyCredentialRequestOptionsJSON
} from "@simplewebauthn/browser";

/**
 * How a ceremony the browser ran came out, as far as the page needs to know.
 *
 * - `cancelled` — the user closed the system dialog, it timed out, or another ceremony replaced
 *   it. Said nothing about: the user knows they closed it, and a red message for their own choice
 *   reads as the app having failed.
 * - `exists` — registering a second passkey in a password manager that already holds one for
 *   this account (the server's `excludeCredentials` working as intended).
 * - `failed` — anything else; worth a plain "that did not work, try again".
 */
export type CeremonyFailure = "cancelled" | "exists" | "failed";

/**
 * Sort a rejected ceremony into the three answers the pages give.
 *
 * `NotAllowedError` is cancelled, although the platforms use it for more than a closed dialog (a
 * timeout, a refused operation): there is no way to tell those apart from here, and the dialog
 * the user just saw is the one that said what happened. @simplewebauthn passes it through as a
 * WebAuthnError whose `name` is still the DOMException's, and reports an aborted ceremony — one
 * replaced by the next, which is how the login page's button takes over from autofill — as
 * `ERROR_CEREMONY_ABORTED`.
 */
export const ceremonyFailure = (error: unknown): CeremonyFailure => {
    if (!(error instanceof Error)) return "failed";
    if (error instanceof WebAuthnError) {
        if (error.code === "ERROR_CEREMONY_ABORTED") return "cancelled";
        if (error.code === "ERROR_AUTHENTICATOR_PREVIOUSLY_REGISTERED") return "exists";
    }
    if (error.name === "NotAllowedError" || error.name === "AbortError") return "cancelled";
    if (error.name === "InvalidStateError") return "exists";
    return "failed";
};

/**
 * Send a JSON request the way every passkey endpoint expects it.
 *
 * `Accept: application/json` is load-bearing: it is what makes `password.confirm` answer 423
 * rather than redirect to a confirmation page that does not exist, and what makes a FormRequest's
 * refusal a 422 body rather than a redirect back.
 *
 * Never throws for a status; a network failure rejects like any fetch.
 */
export const passkeyRequest = (
    url: string,
    csrfToken: string,
    init: { method?: "GET" | "POST" | "DELETE"; body?: unknown } = {}
): Promise<Response> =>
    fetch(url, {
        method: init.method ?? "GET",
        credentials: "same-origin",
        headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-CSRF-TOKEN": csrfToken,
            ...(init.body === undefined ? {} : { "Content-Type": "application/json" })
        },
        ...(init.body === undefined ? {} : { body: JSON.stringify(init.body) })
    });

/**
 * The body of a 422 as `{ field: firstMessage }`, or `{}` when it is not the shape Laravel sends.
 *
 * The passkey endpoints say which failure through the key — `unknown_credential`, `unverified`,
 * `credential` — so the caller reads the keys first and the text only where the server's own
 * words are the right ones to show.
 */
export const validationErrors = async (response: Response): Promise<Record<string, string>> => {
    const data = (await response.json().catch(() => ({}))) as { errors?: Record<string, unknown> };
    return Object.fromEntries(
        Object.entries(data.errors ?? {}).map(([key, messages]) => [
            key,
            String(Array.isArray(messages) ? messages[0] : messages)
        ])
    );
};

/** The options body laravel/passkeys answers both challenge routes with. */
export type PasskeyOptionsResponse<
    T extends PublicKeyCredentialCreationOptionsJSON | PublicKeyCredentialRequestOptionsJSON
> = { options: T };
