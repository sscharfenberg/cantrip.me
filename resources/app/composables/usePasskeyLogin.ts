import { router, usePage } from "@inertiajs/vue3";
import {
    browserSupportsWebAuthn,
    browserSupportsWebAuthnAutofill,
    sendSignal,
    startAuthentication,
    WebAuthnAbortService
} from "@simplewebauthn/browser";
import type { AuthenticationResponseJSON, PublicKeyCredentialRequestOptionsJSON } from "@simplewebauthn/browser";
import type { Ref } from "vue";
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import type { Composer } from "vue-i18n";
import { getI18n } from "@/i18n.ts";
import { ceremonyFailure, passkeyRequest, validationErrors } from "@/utils/passkeys.ts";
import type { PasskeyOptionsResponse } from "@/utils/passkeys.ts";

/**
 * Translate through the global i18n instance — the messages are set from async handlers, outside
 * component setup.
 */
const translate = (key: string): string => (getI18n().global as unknown as Composer).t(key);

/** Return shape of {@link usePasskeyLogin}. */
export type UsePasskeyLoginReturn = {
    /**
     * Whether passkeys are on here and this browser can do WebAuthn at all — the button is drawn
     * only when both hold, and nothing is asked of the server otherwise.
     */
    supported: Ref<boolean>;
    /** A passkey sign-in is being checked, or the page is on its way out after one. */
    processing: Ref<boolean>;
    /** What went wrong with the last attempt, in the user's language; null when nothing did. */
    error: Ref<string | null>;
    /** The button: run the browser's passkey dialog and sign in with what it returns. */
    signIn: () => Promise<void>;
    /** Stop offering passkeys on this page — for the two-factor step, which has no name field. */
    stop: () => void;
    /** Offer them again — back from the two-factor step to the name and password. */
    resume: () => void;
};

/**
 * The login page's passkey half: autofill on the name field, and the "sign in with a passkey"
 * button for everything autofill cannot reach (docs/passkeys.md → signing in).
 *
 * ONE CHALLENGE SERVES BOTH, and that is the design. laravel/passkeys keeps one set of options in
 * the session and uses it up only when an assertion is POSTed, so the challenge fetched on load
 * can be offered through autofill AND handed to the button: pressing the button aborts the
 * autofill request (@simplewebauthn's abort service replaces one ceremony with the next) and
 * runs the dialog on the same challenge. Two consequences, both deliberate:
 *
 * - THE BUTTON STARTS THE CEREMONY WITH NOTHING AWAITED IN FRONT OF IT. Safari wants WebAuthn
 *   called close to the click that asked for it; a request between the two is exactly the gap a
 *   browser may count against the gesture. So the challenge is fetched on mount — whether or not
 *   the browser has autofill to offer it through — and held as a plain value once it arrives,
 *   so the press hands it over without even a resolved promise in between.
 * - A CHALLENGE THAT FAILED TO ARRIVE IS NOT KEPT. A 429 behind a shared address, a dropped
 *   connection: the next caller asks again, and the button tries once more before saying
 *   anything, so one bad moment at page load does not become an error on the first press.
 * - A NEW CHALLENGE IS FETCHED ONLY AFTER A POST, because only a POST spends one. A closed
 *   dialog spends nothing, so autofill is re-armed on the challenge it already had.
 *
 * AUTOFILL RE-ARMS ONLY AFTER A SERVER ANSWER OR A CLOSED BUTTON DIALOG, never after its own
 * ceremony error. Each of those needs the user to act first, so re-arming cannot loop;
 * re-arming on autofill's own error could, on a browser that refuses the conditional request at
 * once.
 *
 * AUTOFILL NEVER STARTS WHILE THE BUTTON'S CEREMONY RUNS. Starting a ceremony aborts the one
 * before it, so an autofill request armed a moment late — its challenge arriving after the
 * button was pressed, which is exactly when a fast user presses it — would close the dialog
 * the user just opened. `processing` is set before the button awaits anything, and autofill
 * checks it both before and after waiting for the challenge.
 *
 * A REMOVED PASSKEY IS FORGOTTEN BY THE BROWSER TOO: the server answers `unknown_credential`,
 * and the page tells the password manager so through the Signal API
 * (`signalUnknownCredential`), where the browser has it — otherwise it would offer the dead
 * passkey at every visit.
 *
 * `remember` is read when the assertion is POSTed, not when autofill was armed: the autofill
 * request starts on load, long before the user decides about "stay signed in".
 */
export const usePasskeyLogin = (remember: Ref<boolean>): UsePasskeyLoginReturn => {
    const page = usePage();
    const csrfToken = computed(() => page.props.csrfToken as string);

    const supported = ref(false);
    const processing = ref(false);
    const error = ref<string | null>(null);

    /** Whether the page still wants passkeys: false once unmounted, signed in, or at the 2FA step. */
    let active = true;
    /** The page is gone — {@link resume} must not bring a ceremony back after that. */
    let unmounted = false;
    /** Whether the browser can offer passkeys from the name field's autofill. */
    let autofill = false;
    /** The challenge in the session once it has arrived — what the button hands over at once. */
    let held: PublicKeyCredentialRequestOptionsJSON | null = null;
    /** The fetch of that challenge, on its way or done; null once a POST has spent it, or it failed. */
    let challenge: Promise<PublicKeyCredentialRequestOptionsJSON | null> | null = null;
    /** Why the last fetch came back empty: a 429 is "wait a moment", anything else "try again". */
    let refusal: "throttled" | "failed" = "failed";

    /**
     * Fetch a fresh challenge. Null on any failure — noting whether it was a 429 — which leaves
     * the button to say so when pressed; autofill simply stays quiet.
     *
     * A redirected answer means the user is already signed in (another tab): the guest-only
     * route sent them on, so the page follows rather than parsing that page as JSON.
     */
    const fetchChallenge = async (): Promise<PublicKeyCredentialRequestOptionsJSON | null> => {
        try {
            const response = await passkeyRequest("/passkeys/login/options", csrfToken.value);
            if (response.redirected) {
                active = false;
                window.location.assign(response.url);
                return null;
            }
            if (!response.ok) {
                refusal = response.status === 429 ? "throttled" : "failed";
                return null;
            }
            const data = (await response.json()) as PasskeyOptionsResponse<PublicKeyCredentialRequestOptionsJSON>;
            return data.options;
        } catch {
            refusal = "failed";
            return null;
        }
    };

    /**
     * The challenge to use now: the one already fetched (or on its way), or a new one when the
     * last was spent or never arrived.
     *
     * An empty answer is dropped rather than kept, so it is asked for again; one that arrives is
     * also stored in `held`, unless a POST has spent the challenge in the meantime.
     */
    const currentChallenge = (): Promise<PublicKeyCredentialRequestOptionsJSON | null> => {
        if (challenge) return challenge;
        const attempt = fetchChallenge().then(options => {
            if (challenge === attempt) {
                held = options;
                if (options === null) challenge = null;
            }
            return options;
        });
        challenge = attempt;
        return attempt;
    };

    /**
     * The challenge for a press that found none held: the fetch already on its way, and — if
     * that comes back empty — one more, before the press reports a failure.
     */
    const challengeForPress = async (): Promise<PublicKeyCredentialRequestOptionsJSON | null> => {
        const first = await currentChallenge();
        if (first || !active) return first;
        return currentChallenge();
    };

    /**
     * Tell the password manager a passkey it offered is not registered here any more.
     *
     * Fire and forget: a browser without the Signal API, or one that refuses, changes nothing
     * the user can see — they are told to use their password either way.
     */
    const forgetCredential = (credentialId: string, options: PublicKeyCredentialRequestOptionsJSON): void => {
        sendSignal({
            signalName: "unknownCredential",
            rpID: options.rpId ?? window.location.hostname,
            credentialID: credentialId
        }).catch(() => undefined);
    };

    /**
     * Post an assertion and act on the answer — navigate on success, explain on failure.
     *
     * Every answer spends the challenge (the server pulls it before checking anything), so the
     * held one is dropped and, if the page still wants passkeys, autofill is re-armed on a fresh
     * one.
     */
    const submit = async (
        credential: AuthenticationResponseJSON,
        options: PublicKeyCredentialRequestOptionsJSON
    ): Promise<void> => {
        processing.value = true;
        error.value = null;
        challenge = null;
        held = null;

        let response: Response;
        try {
            response = await passkeyRequest("/passkeys/login", csrfToken.value, {
                method: "POST",
                body: { credential, remember: remember.value }
            });
        } catch {
            error.value = translate("pages.login.passkey.failed");
            processing.value = false;
            void armAutofill();
            return;
        }

        if (response.ok) {
            active = false;
            const data = (await response.json().catch(() => ({}))) as { redirect?: string };
            router.visit(data.redirect ?? "/dashboard");
            return;
        }

        if (response.status === 422) {
            const errors = await validationErrors(response);
            if (errors.unknown_credential !== undefined) {
                forgetCredential(credential.id, options);
                error.value = translate("pages.login.passkey.unknown");
            } else if (errors.unverified !== undefined) {
                // The server's own words: the password form shows exactly this sentence for the
                // same account state, and the two must not drift apart.
                error.value = errors.unverified;
            } else {
                error.value = translate("pages.login.passkey.failed");
            }
        } else if (response.status === 429) {
            error.value = translate("pages.login.passkey.throttled");
        } else if (response.status === 419) {
            error.value = translate("pages.login.passkey.expired");
        } else {
            error.value = translate("pages.login.passkey.failed");
        }

        processing.value = false;
        void armAutofill();
    };

    /**
     * Offer the user's passkeys in the name field's autofill, on the held challenge.
     *
     * Silent in every failure: autofill is a convenience on a page that works without it. The
     * returned promise settles when the user picks a passkey (and the POST is done) or when
     * the request is aborted — by the button, by the 2FA step, or by leaving the page.
     */
    const armAutofill = async (): Promise<void> => {
        if (!active || !autofill || processing.value) return;
        const options = await currentChallenge();
        if (!options || !active || processing.value) return;

        let credential: AuthenticationResponseJSON;
        try {
            credential = await startAuthentication({ optionsJSON: options, useBrowserAutofill: true });
        } catch {
            return;
        }
        await submit(credential, options);
    };

    /**
     * The button: the browser's own passkey dialog, on the held challenge.
     *
     * With the challenge held, nothing is awaited before the dialog — see the composable's
     * docblock. A closed dialog says nothing and puts autofill back; any other ceremony failure
     * says "try again". Either way the challenge was not spent, so it is kept.
     */
    const signIn = async (): Promise<void> => {
        if (processing.value) return;
        error.value = null;
        processing.value = true;

        const options = held ?? (await challengeForPress());
        if (!options) {
            error.value = translate(refusal === "throttled" ? "pages.login.passkey.throttled" : "pages.login.passkey.failed");
            processing.value = false;
            return;
        }

        let credential: AuthenticationResponseJSON;
        try {
            credential = await startAuthentication({ optionsJSON: options });
        } catch (failure) {
            if (ceremonyFailure(failure) !== "cancelled") error.value = translate("pages.login.passkey.failed");
            processing.value = false;
            void armAutofill();
            return;
        }
        await submit(credential, options);
    };

    /**
     * Stop offering passkeys here: abort the pending autofill request and arm nothing new.
     *
     * For the two-factor step (the name field the autofill hangs off is gone) and for leaving the
     * page, where a pending conditional request would otherwise outlive it.
     */
    const stop = (): void => {
        active = false;
        WebAuthnAbortService.cancelCeremony();
    };

    /**
     * Offer passkeys again after {@link stop} — the two-factor step's "back" button returns to the
     * name field. The challenge is still the one in the session (the password POST spends no
     * passkey challenge), so autofill re-arms on it; nothing happens once the page has left, or
     * where the browser cannot do WebAuthn.
     */
    const resume = (): void => {
        if (active || !supported.value || unmounted) return;
        active = true;
        void armAutofill();
    };

    onMounted(async () => {
        // With the feature off the passkey routes do not exist: nothing to fetch, nothing to offer.
        supported.value = page.props.features?.passkeys === true && browserSupportsWebAuthn();
        if (!supported.value) return;
        // The button's challenge, fetched now whether or not autofill will offer it too.
        void currentChallenge();
        autofill = await browserSupportsWebAuthnAutofill();
        void armAutofill();
    });

    onBeforeUnmount(() => {
        unmounted = true;
        stop();
    });

    return { supported, processing, error, signIn, stop, resume };
};
