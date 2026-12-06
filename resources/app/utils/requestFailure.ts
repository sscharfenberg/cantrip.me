import type { Composer } from "vue-i18n";
import { getI18n } from "@/i18n.ts";
import { useToast } from "Composables/useToast.ts";

/**
 * The message key for a request that failed without validation errors to
 * show: an expired session (419 — the CSRF token on the page is stale), too
 * many attempts (429), the site down for maintenance (503), anything else the
 * server answered, or no answer at all (status 0 — offline, connection cut).
 *
 * @param status - The response status, 0 when no response arrived.
 */
export const requestFailureKey = (status: number): string => {
    if (status === 419) return "toast.request.session_expired";
    if (status === 429) return "toast.request.too_many_attempts";
    if (status === 503) return "toast.maintenance";
    return "toast.request.failed";
};

/**
 * What to tell the user about a failed request: the server's own message
 * for a validation failure (a 422's `message`, already in the user's
 * language), else the message for its status — see {@link requestFailureKey}.
 *
 * @param response - The failed response, null when none arrived.
 * @param t - The translate function of the caller's i18n instance.
 */
export const requestFailureMessage = async (
    response: Response | null,
    t: (key: string) => string
): Promise<string> => {
    if (response?.status === 422) {
        const data = (await response.json().catch(() => null)) as { message?: unknown } | null;
        if (typeof data?.message === "string" && data.message !== "") return data.message;
    }
    return t(requestFailureKey(response?.status ?? 0));
};

/**
 * Tell the user in an error toast that a request failed — see
 * {@link requestFailureKey}. For `fetch()` flows; Inertia visits report their
 * own failures.
 *
 * @param status - The response status, 0 when no response arrived.
 */
export const toastRequestFailure = (status: number): void => {
    const t = (getI18n().global as unknown as Composer).t;
    useToast().addToast(t(requestFailureKey(status)), "error");
};
