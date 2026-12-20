import { router, usePage } from "@inertiajs/vue3";
import type { Ref } from "vue";
import { computed, ref } from "vue";
import type { Composer } from "vue-i18n";
import { getI18n } from "@/i18n.ts";
import { passkeyRequest as jsonRequest, validationErrors } from "@/utils/passkeys.ts";
import { useToast } from "Composables/useToast.ts";
import type { ApiToken, ApiTokensPageProps, CreatedApiToken } from "Types/apiTokens.ts";

/**
 * Translate through the global i18n instance — the messages are raised from async handlers,
 * outside component setup.
 */
const translate = (key: string, values: Record<string, unknown> = {}): string =>
    (getI18n().global as unknown as Composer).t(key, values);

/**
 * How an action ended. `needs-password` is the one the section acts on: the server answered 423
 * because the session's password confirmation has lapsed, so the section asks for the password and
 * runs the SAME action again. `invalid` — the name was refused, its message is in `nameError`.
 * `cancelled` — another action was still running.
 */
export type ApiTokenActionResult = "done" | "needs-password" | "invalid" | "cancelled" | "failed";

/** Return type of {@link useApiTokens}. */
export type UseApiTokensReturn = {
    /** A request is in flight. */
    processing: Ref<boolean>;
    /** The message under the name field, from a refused name. */
    nameError: Ref<string>;
    /** The message under the password field, from a refused confirmation. */
    passwordError: Ref<string>;
    /** The token just made, while its dialog shows it; null otherwise. */
    created: Ref<CreatedApiToken | null>;
    /** Make a token by this name. */
    create: (name: string) => Promise<ApiTokenActionResult>;
    /** Delete a token. */
    remove: (token: ApiToken) => Promise<ApiTokenActionResult>;
    /** Confirm the password, so the next `create` passes `password.confirm`. */
    confirmPassword: (password: string) => Promise<boolean>;
};

/**
 * The dashboard's API tokens: making one (`POST /user/api-tokens`, behind `password.confirm`) and
 * deleting one (`DELETE /user/api-tokens/{id}`) — the passkey section's pattern
 * (usePasskeyManagement): the request is simply made, and a 423 comes back as `needs-password` for
 * the section to prompt and re-run it.
 *
 * The whole token arrives once, in the answer to the request that makes it; it is kept in
 * `created` only while its dialog is open, and the reload that follows fetches the list alone,
 * which never carries it. A 404 on delete means the token is gone already (deleted in another
 * tab), which is what the user asked for.
 */
export const useApiTokens = (): UseApiTokensReturn => {
    const page = usePage<Partial<ApiTokensPageProps>>();
    const csrfToken = computed(() => page.props.csrfToken as string);
    const { addToast } = useToast();

    const processing = ref(false);
    const nameError = ref("");
    const passwordError = ref("");
    const created = ref<CreatedApiToken | null>(null);

    /** Raise the generic failure toast — for anything that is not the user's doing. */
    const failed = (key: string): ApiTokenActionResult => {
        addToast(translate(key), "error");
        return "failed";
    };

    /** The failure toast for a status no branch expects. */
    const refused = (response: Response): ApiTokenActionResult =>
        failed(
            response.status === 429
                ? "pages.dashboard.api_tokens.errors.throttled"
                : "pages.dashboard.api_tokens.errors.request"
        );

    /** Reload the list alone, so nothing else on the page re-renders. */
    const reloadList = (): void => router.reload({ only: ["apiTokens"] });

    const create = async (name: string): Promise<ApiTokenActionResult> => {
        if (processing.value) return "cancelled";
        processing.value = true;
        nameError.value = "";
        try {
            let response: Response;
            try {
                response = await jsonRequest("/user/api-tokens", csrfToken.value, { method: "POST", body: { name } });
            } catch {
                return failed("pages.dashboard.api_tokens.errors.request");
            }
            if (response.status === 423) return "needs-password";
            if (response.status === 422) {
                const errors = await validationErrors(response);
                nameError.value = errors.name ?? translate("pages.dashboard.api_tokens.errors.request");
                return "invalid";
            }
            if (!response.ok) return refused(response);

            const body = (await response.json().catch(() => null)) as { token?: ApiToken; plain?: string } | null;
            if (!body?.plain) return failed("pages.dashboard.api_tokens.errors.request");
            created.value = { name: body.token?.name ?? name, plain: body.plain };
            reloadList();
            return "done";
        } finally {
            processing.value = false;
        }
    };

    const remove = async (token: ApiToken): Promise<ApiTokenActionResult> => {
        if (processing.value) return "cancelled";
        processing.value = true;
        try {
            let response: Response;
            try {
                response = await jsonRequest(`/user/api-tokens/${encodeURIComponent(token.id)}`, csrfToken.value, {
                    method: "DELETE"
                });
            } catch {
                return failed("pages.dashboard.api_tokens.errors.request");
            }
            if (!response.ok && response.status !== 404) return refused(response);

            addToast(translate("pages.dashboard.api_tokens.removed", { name: token.name }), "success");
            reloadList();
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
     */
    const confirmPassword = async (password: string): Promise<boolean> => {
        passwordError.value = "";
        let response: Response;
        try {
            response = await jsonRequest("/confirm-password", csrfToken.value, { method: "POST", body: { password } });
        } catch {
            failed("pages.dashboard.api_tokens.errors.request");
            return false;
        }
        if (response.ok) return true;
        if (response.status === 422) {
            const errors = await validationErrors(response);
            passwordError.value = errors.password ?? translate("pages.dashboard.api_tokens.errors.request");
            return false;
        }
        refused(response);
        return false;
    };

    return { processing, nameError, passwordError, created, create, remove, confirmPassword };
};
