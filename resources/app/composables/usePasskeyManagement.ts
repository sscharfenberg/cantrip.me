import { router, usePage } from "@inertiajs/vue3";
import { sendSignal, startRegistration } from "@simplewebauthn/browser";
import type { PublicKeyCredentialCreationOptionsJSON, RegistrationResponseJSON } from "@simplewebauthn/browser";
import type { Ref } from "vue";
import { computed, ref } from "vue";
import type { Composer } from "vue-i18n";
import { getI18n } from "@/i18n.ts";
import { ceremonyFailure, passkeyRequest, validationErrors } from "@/utils/passkeys.ts";
import type { PasskeyOptionsResponse } from "@/utils/passkeys.ts";
import { useToast } from "Composables/useToast.ts";
import type { Passkey, PasskeyAccount, PasskeyPageProps } from "Types/passkeys.ts";

/**
 * Translate through the global i18n instance — the messages are raised from async handlers,
 * outside component setup.
 */
const translate = (key: string, values: Record<string, unknown> = {}): string =>
    (getI18n().global as unknown as Composer).t(key, values);

/**
 * How an add or a remove ended.
 *
 * `needs-password` is the one the section acts on: the server answered 423 because the session's
 * password confirmation has lapsed, so the section asks for the password and runs the SAME
 * action again. Everything else has already been said in a toast.
 */
export type PasskeyActionResult = "done" | "needs-password" | "cancelled" | "failed";

/** Return shape of {@link usePasskeyManagement}. */
export type UsePasskeyManagementReturn = {
    /** An add or a remove is in flight — the section's buttons wait for it. */
    processing: Ref<boolean>;
    /** The message under the password field, from a refused confirmation. */
    passwordError: Ref<string>;
    /** Fetch the next registration challenge ahead of the press; the section calls it on mount. */
    prepare: () => Promise<void>;
    /** Make a passkey: challenge, the browser's dialog, store, refresh the list. */
    add: () => Promise<PasskeyActionResult>;
    /** Remove one, refresh the list, and tell the browser which passkeys are still accepted. */
    remove: (passkey: Passkey) => Promise<PasskeyActionResult>;
    /** Confirm the password, so the next add or remove passes `password.confirm`. */
    confirmPassword: (password: string) => Promise<boolean>;
    /** Tell the password manager the account's current name (the Signal API). */
    signalUserDetails: () => void;
};

/**
 * The dashboard passkey section's requests (docs/passkeys.md → the dashboard).
 *
 * PASSWORD CONFIRMATION IS ASKED FOR ONLY WHEN THE SERVER WANTS IT. Adding and removing sit
 * behind `password.confirm`, which stays satisfied for `auth.password_timeout` after a
 * confirmation; a field shown on every visit would ask for a password the server does not need.
 * So the request is simply made, and a 423 comes back as `needs-password` for the section to
 * turn into a prompt — after which it re-runs the action from the prompt's own button press,
 * which keeps the browser's passkey dialog close to a gesture that asked for it.
 *
 * THE CHALLENGE IS FETCHED BEFORE THE PRESS (`prepare`), so "add a passkey" reaches the
 * browser's dialog with nothing awaited — the rule the login page's button keeps, and for the same
 * reason: Safari has refused a WebAuthn call that a network round trip separates from the gesture
 * that asked for it, and it refuses with the same `NotAllowedError` a closed dialog gives, so the
 * press would simply do nothing. A prefetch that answered 423 is just as useful: the press opens
 * the password prompt without a request. Each fetch REPLACES the challenge the session holds, so
 * a press never fetches beside one in flight (it waits for it), and every challenge is used once —
 * the next is fetched as soon as an attempt ends. Only after the password prompt are two requests
 * unavoidable between a press and the dialog; on a Safari that still refuses that, the prompt
 * closes, the challenge is ready, and the next press works.
 *
 * NO NAME IS ASKED FOR. The server names a new passkey after its password manager
 * (PasskeyController::store); the toast says what it was called, and the row can be renamed.
 *
 * THE SIGNAL API IS SENT FRESH-PROPS-ONLY. `allAcceptedCredentials` tells a password manager to
 * hide every passkey for this account that is not in the list, so a list read from props that
 * predate a passkey would hide that passkey. It is sent only from the reload that follows a
 * remove — the one moment the list is known to be the server's current answer — never from a
 * page that may have been restored from history.
 */
export const usePasskeyManagement = (): UsePasskeyManagementReturn => {
    const page = usePage<Partial<PasskeyPageProps>>();
    const csrfToken = computed(() => page.props.csrfToken as string);
    const { addToast } = useToast();

    const processing = ref(false);
    const passwordError = ref("");

    /** A fetched challenge waiting for the press, or the 423 that says the press needs a password first. */
    let prepared: PublicKeyCredentialCreationOptionsJSON | "needs-password" | null = null;
    /** The prefetch in flight, if any — a press waits for it rather than fetching beside it. */
    let preparing: Promise<void> | null = null;
    /** Which prefetch is the latest; an older one that lands late must not overwrite it. */
    let generation = 0;

    /** Reload the section's two props — and only those, so nothing else on the page re-renders. */
    const reloadPasskeys = (onSuccess?: () => void): void => {
        router.reload({ only: ["passkeys", "passkeyAccount"], ...(onSuccess ? { onSuccess } : {}) });
    };

    /** Raise the generic failure toast — for anything that is not the user's doing. */
    const failed = (key: string): PasskeyActionResult => {
        addToast(translate(key), "error");
        return "failed";
    };

    /**
     * Fetch a registration challenge, or say why there is none.
     *
     * 423 is the password-confirmation gate, which the section answers with a prompt.
     */
    const fetchChallenge = async (): Promise<PublicKeyCredentialCreationOptionsJSON | PasskeyActionResult> => {
        let response: Response;
        try {
            response = await passkeyRequest("/user/passkeys/options", csrfToken.value);
        } catch {
            return failed("pages.dashboard.passkeys.errors.request");
        }
        if (response.status === 423) return "needs-password";
        if (response.status === 429) return failed("pages.dashboard.passkeys.errors.throttled");
        if (!response.ok) return failed("pages.dashboard.passkeys.errors.request");
        const data = (await response.json()) as PasskeyOptionsResponse<PublicKeyCredentialCreationOptionsJSON>;
        return data.options;
    };

    /**
     * Fetch the next challenge ahead of the press, silently.
     *
     * A failure says nothing and leaves `prepared` empty: the press then fetches for itself and
     * says why if that fails too. Each call supersedes the previous one, matching what the
     * session holds — the server keeps only the latest challenge.
     */
    const prepare = (): Promise<void> => {
        const mine = ++generation;
        prepared = null;
        const attempt = (async () => {
            try {
                const response = await passkeyRequest("/user/passkeys/options", csrfToken.value);
                if (mine !== generation) return;
                if (response.status === 423) {
                    prepared = "needs-password";
                    return;
                }
                if (!response.ok) return;
                const data = (await response.json()) as PasskeyOptionsResponse<PublicKeyCredentialCreationOptionsJSON>;
                if (mine === generation) prepared = data.options;
            } catch {
                // The press fetches for itself.
            } finally {
                if (mine === generation) preparing = null;
            }
        })();
        preparing = attempt;
        return attempt;
    };

    /**
     * Hand the prefetched challenge to the press, or null when there is none ready.
     *
     * Synchronous on purpose — see the composable's docblock. Taking it empties it: a challenge
     * is answered once.
     */
    const takePrepared = (): PublicKeyCredentialCreationOptionsJSON | "needs-password" | null => {
        const ready = prepared;
        prepared = null;
        return ready;
    };

    /**
     * The challenge for a press that found none ready: the prefetch in flight if there is one,
     * otherwise a fetch of its own, whose failure is said in a toast.
     */
    const challengeForPress = async (): Promise<PublicKeyCredentialCreationOptionsJSON | PasskeyActionResult> => {
        if (preparing) {
            await preparing;
            const ready = takePrepared();
            if (ready !== null) return ready;
        }
        return fetchChallenge();
    };

    /**
     * Store a credential the browser has just created, and announce it under its new name.
     *
     * The toast says how the passkey will be used next time, which is the one thing a user who
     * has just made their first passkey does not yet know.
     */
    const store = async (credential: RegistrationResponseJSON): Promise<PasskeyActionResult> => {
        let response: Response;
        try {
            response = await passkeyRequest("/user/passkeys", csrfToken.value, { method: "POST", body: { credential } });
        } catch {
            return failed("pages.dashboard.passkeys.errors.request");
        }
        if (response.status === 423) return "needs-password";
        if (response.status === 429) return failed("pages.dashboard.passkeys.errors.throttled");
        if (response.status === 422) return failed("pages.dashboard.passkeys.errors.not_saved");
        if (!response.ok) return failed("pages.dashboard.passkeys.errors.request");

        const data = (await response.json().catch(() => ({}))) as { name?: string };
        addToast(translate("pages.dashboard.passkeys.added", { name: data.name ?? "Passkey" }), "success", 10000);
        reloadPasskeys();
        return "done";
    };

    /**
     * Make a passkey: the challenge, then the browser's own dialog, then store it.
     *
     * A closed dialog is the user's decision and says nothing. A password manager that already
     * holds a passkey for this account refuses a second one (the server's `excludeCredentials`),
     * which is worth saying in so many words — otherwise it reads as the feature failing.
     */
    const add = async (): Promise<PasskeyActionResult> => {
        if (processing.value) return "cancelled";
        const ready = takePrepared();
        if (ready === "needs-password") return "needs-password";
        processing.value = true;
        try {
            const options = ready ?? (await challengeForPress());
            if (typeof options === "string") return options;

            let credential: RegistrationResponseJSON;
            try {
                credential = await startRegistration({ optionsJSON: options });
            } catch (error) {
                const failure = ceremonyFailure(error);
                if (failure === "cancelled") return "cancelled";
                if (failure === "exists") {
                    addToast(translate("pages.dashboard.passkeys.errors.exists"), "warning", 10000);
                    return "failed";
                }
                return failed("pages.dashboard.passkeys.errors.ceremony");
            }

            return await store(credential);
        } finally {
            processing.value = false;
            // Whatever happened, the challenge is spent or stale: have the next one ready.
            void prepare();
        }
    };

    /**
     * Tell the password manager which of this account's passkeys the server still accepts.
     *
     * Read from the props AFTER the reload, never before — see the composable's docblock.
     * Fire and forget: a browser without the Signal API changes nothing the user can see.
     */
    const signalAccepted = (): void => {
        const account = page.props.passkeyAccount;
        if (!account) return;
        sendSignal({
            signalName: "allAcceptedCredentials",
            rpID: account.rpId,
            userID: account.userId,
            allAcceptedCredentialIDs: (page.props.passkeys ?? []).map(passkey => passkey.credentialId)
        }).catch(() => undefined);
    };

    /**
     * Remove a passkey, then refresh the list and tell the browser it is gone.
     *
     * 404 means it is already gone — removed in another tab — which is the outcome the user
     * asked for, so the list is refreshed and nothing is called an error.
     */
    const remove = async (passkey: Passkey): Promise<PasskeyActionResult> => {
        if (processing.value) return "cancelled";
        processing.value = true;
        try {
            let response: Response;
            try {
                response = await passkeyRequest(`/user/passkeys/${passkey.id}`, csrfToken.value, { method: "DELETE" });
            } catch {
                return failed("pages.dashboard.passkeys.errors.request");
            }
            if (response.status === 423) return "needs-password";
            if (response.status === 429) return failed("pages.dashboard.passkeys.errors.throttled");
            if (!response.ok && response.status !== 404) return failed("pages.dashboard.passkeys.errors.request");

            addToast(translate("pages.dashboard.passkeys.removed", { name: passkey.name }), "success");
            reloadPasskeys(signalAccepted);
            // The challenge's `excludeCredentials` still names the removed passkey, which would
            // make a password manager that kept it refuse a new one as a duplicate.
            void prepare();
            return "done";
        } finally {
            processing.value = false;
        }
    };

    /**
     * Confirm the password against the server, so `password.confirm` lets the next request by.
     *
     * A 422 is the password's fault and lands under the field; anything else is a failed
     * request, said in a toast. Never throws — the prompt has a spinner running.
     *
     * A confirmation also re-fetches the challenge: one fetched before it answered 423, and the
     * add the prompt is about to re-run waits for this one rather than fetching its own.
     */
    const confirmPassword = async (password: string): Promise<boolean> => {
        passwordError.value = "";
        let response: Response;
        try {
            response = await passkeyRequest("/confirm-password", csrfToken.value, { method: "POST", body: { password } });
        } catch {
            failed("pages.dashboard.passkeys.errors.request");
            return false;
        }
        if (response.ok) {
            void prepare();
            return true;
        }
        if (response.status === 422) {
            const errors = await validationErrors(response);
            passwordError.value = errors.password ?? translate("pages.dashboard.passkeys.errors.request");
            return false;
        }
        failed(response.status === 429 ? "pages.dashboard.passkeys.errors.throttled" : "pages.dashboard.passkeys.errors.request");
        return false;
    };

    /**
     * Tell the password manager the account's current name, so a passkey made before a rename
     * shows the new one in the browser's picker.
     *
     * Only with at least one passkey (there is nothing to update otherwise), and harmless to
     * send from stale props: a name is shown, not used to decide what is accepted.
     */
    const signalUserDetails = (): void => {
        const account: PasskeyAccount | undefined = page.props.passkeyAccount;
        if (!account || (page.props.passkeys ?? []).length === 0) return;
        sendSignal({
            signalName: "currentUserDetails",
            rpID: account.rpId,
            userID: account.userId,
            userName: account.name,
            userDisplayName: account.displayName
        }).catch(() => undefined);
    };

    return { processing, passwordError, prepare, add, remove, confirmPassword, signalUserDetails };
};
