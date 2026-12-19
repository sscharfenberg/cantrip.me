import { router, usePage } from "@inertiajs/vue3";
import type { Ref } from "vue";
import { computed, ref } from "vue";
import type { Composer } from "vue-i18n";
import { getI18n } from "@/i18n.ts";
import { passkeyRequest as jsonRequest, validationErrors } from "@/utils/passkeys.ts";
import { useToast } from "Composables/useToast.ts";
import type { UserSession, UserSessionsPageProps } from "Types/userSessions.ts";

/**
 * Translate through the global i18n instance — the messages are raised from async handlers,
 * outside component setup.
 */
const translate = (key: string, values: Record<string, unknown> = {}): string =>
    (getI18n().global as unknown as Composer).t(key, values);

/**
 * How a sign-out ended. `needs-password` is the one the section acts on: the server answered 423
 * because the session's password confirmation has lapsed, so the section asks for the password and
 * runs the SAME action again. `cancelled` — another one was still running.
 */
export type DeviceActionResult = "done" | "needs-password" | "cancelled" | "failed";

/** Return type of {@link useSignedInDevices}. */
export type UseSignedInDevicesReturn = {
    /** A sign-out is in flight. */
    processing: Ref<boolean>;
    /** The message under the password field, from a refused confirmation. */
    passwordError: Ref<string>;
    /** Sign out one device. */
    signOut: (session: UserSession) => Promise<DeviceActionResult>;
    /** Sign out every device but this one. */
    signOutOthers: () => Promise<DeviceActionResult>;
    /** Confirm the password, so the next sign-out passes `password.confirm`. */
    confirmPassword: (password: string) => Promise<boolean>;
};

/**
 * The dashboard's "Signed-in devices": signing out one device or every other one
 * (`DELETE /user/sessions/{key}`, `DELETE /user/sessions`), and the password confirmation both sit
 * behind — the passkey section's pattern (usePasskeyManagement): the request is simply made, and a
 * 423 comes back as `needs-password` for the section to prompt and re-run it.
 *
 * Every outcome but the 423 is said in a toast; a success reloads the section's `sessions` prop
 * and the CSRF token — only those, so nothing else on the page re-renders. The token because a
 * remembered device is signed in again, which renews it (UserSessions::forgetRememberedDevices). A 404 for one device means it is gone
 * already (signed out in another tab, or its session lapsed), which is what the user asked for.
 */
export const useSignedInDevices = (): UseSignedInDevicesReturn => {
    const page = usePage<Partial<UserSessionsPageProps>>();
    const csrfToken = computed(() => page.props.csrfToken as string);
    const { addToast } = useToast();

    const processing = ref(false);
    const passwordError = ref("");

    /** Raise the generic failure toast — for anything that is not the user's doing. */
    const failed = (key: string): DeviceActionResult => {
        addToast(translate(key), "error");
        return "failed";
    };

    /** Send one sign-out and say how it went. */
    const send = async (url: string, doneKey: string): Promise<DeviceActionResult> => {
        if (processing.value) return "cancelled";
        processing.value = true;
        try {
            let response: Response;
            try {
                response = await jsonRequest(url, csrfToken.value, { method: "DELETE" });
            } catch {
                return failed("pages.dashboard.sessions.errors.request");
            }
            if (response.status === 423) return "needs-password";
            if (response.status === 429) return failed("pages.dashboard.sessions.errors.throttled");
            if (!response.ok && response.status !== 404) return failed("pages.dashboard.sessions.errors.request");

            addToast(translate(doneKey), "success");
            router.reload({ only: ["sessions", "csrfToken"] });
            return "done";
        } finally {
            processing.value = false;
        }
    };

    const signOut = (session: UserSession): Promise<DeviceActionResult> =>
        send(`/user/sessions/${encodeURIComponent(session.key)}`, "pages.dashboard.sessions.signed_out");

    const signOutOthers = (): Promise<DeviceActionResult> =>
        send("/user/sessions", "pages.dashboard.sessions.signed_out_others");

    /**
     * Confirm the password against the server, so `password.confirm` lets the next request by.
     *
     * A 422 is the password's fault and lands under the field; anything else is a failed
     * request, said in a toast. Never throws — the prompt has a spinner running.
     */
    const confirmPassword = async (password: string): Promise<boolean> => {
        passwordError.value = "";
        let response: Response;
        try {
            response = await jsonRequest("/confirm-password", csrfToken.value, { method: "POST", body: { password } });
        } catch {
            failed("pages.dashboard.sessions.errors.request");
            return false;
        }
        if (response.ok) return true;
        if (response.status === 422) {
            const errors = await validationErrors(response);
            passwordError.value = errors.password ?? translate("pages.dashboard.sessions.errors.request");
            return false;
        }
        failed(response.status === 429 ? "pages.dashboard.sessions.errors.throttled" : "pages.dashboard.sessions.errors.request");
        return false;
    };

    return { processing, passwordError, signOut, signOutOthers, confirmPassword };
};
