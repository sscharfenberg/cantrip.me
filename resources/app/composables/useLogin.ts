import { router, usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import type { Ref } from "vue";
import { toastRequestFailure } from "@/utils/requestFailure.ts";

type TwoFactorLoginResponse = { two_factor?: boolean; redirect?: string };

export type UseLoginWithTwoFactorReturn = {
    errors: Ref<Record<string, string>>;
    name: Ref<string>;
    password: Ref<string>;
    remember: Ref<boolean>;
    requiresTwoFactor: Ref<boolean>;
    recoveryCode: Ref<string>;
    showRecoveryCode: Ref<boolean>;
    processing: Ref<boolean>;
    submit: () => Promise<void>;
    backToCredentials: () => void;
};

/**
 * Composable that handles the login + two-factor challenge flow on one page.
 *
 * Uses JSON requests for `/login` so Fortify returns `{ two_factor: true }`
 * instead of redirecting to `route('two-factor.login')`.
 */
export const useLogin = (): UseLoginWithTwoFactorReturn => {
    const page = usePage();
    const csrfToken = computed(() => page.props.csrfToken as string);

    const errors = ref<Record<string, string>>({});
    const name = ref("");
    const password = ref("");
    const remember = ref(true);
    const requiresTwoFactor = ref(false);
    const recoveryCode = ref("");
    const showRecoveryCode = ref(false);
    const processing = ref(false);

    /**
     * POST a JSON body to a Fortify endpoint.
     *
     * JSON mode is important because Fortify then returns `{ two_factor: true }`
     * instead of redirecting to `route('two-factor.login')`, allowing this app
     * to keep the full challenge flow on the same Login page.
     *
     * @returns The response, or null when none arrived (offline, connection cut).
     */
    const post = async (url: string, body: Record<string, unknown>): Promise<Response | null> => {
        try {
            return await fetch(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-TOKEN": csrfToken.value
                },
                body: JSON.stringify(body)
            });
        } catch {
            return null;
        }
    };

    /**
     * Show what a failed request says, and re-enable the form.
     *
     * Validation errors — a 422, or Fortify's login throttle, a 429 naming the
     * username field — go inline, first message per field. A failure without
     * any (an expired session, the 2FA throttle, a server error, no answer at
     * all) gets a toast naming it, so a submit never fails silently.
     *
     * @param response - The failed response, null when none arrived.
     */
    const reportFailure = async (response: Response | null): Promise<void> => {
        const data = response ? ((await response.json().catch(() => null)) as { errors?: unknown } | null) : null;
        const fieldErrors = data?.errors && typeof data.errors === "object" ? data.errors : {};
        errors.value = Object.fromEntries(
            Object.entries(fieldErrors).map(([key, messages]) => [
                key,
                Array.isArray(messages) ? String(messages[0]) : String(messages)
            ])
        );
        if (Object.keys(errors.value).length === 0) {
            toastRequestFailure(response?.status ?? 0);
        }
        processing.value = false;
    };

    /** Submit the credentials to Fortify's login endpoint. */
    const submitLogin = async (): Promise<void> => {
        processing.value = true;
        errors.value = {};

        const response = await post("/login", {
            name: name.value,
            password: password.value,
            remember: remember.value
        });

        if (!response?.ok) {
            await reportFailure(response);
            return;
        }

        const data = (await response.json().catch(() => ({}))) as TwoFactorLoginResponse;

        if (data.two_factor) {
            requiresTwoFactor.value = true;
            password.value = "";
            processing.value = false;
            return;
        }

        router.visit(data.redirect ?? "/dashboard");
    };

    /**
     * Submit the second-factor challenge to Fortify.
     *
     * Sends either an authenticator code (`code`) or a backup recovery code
     * (`recovery_code`) depending on the current UI mode. On success, the user
     * is fully authenticated and redirected to the dashboard.
     */
    const submitTwoFactorChallenge = async (): Promise<void> => {
        processing.value = true;
        errors.value = {};

        const response = await post(
            "/two-factor-challenge",
            showRecoveryCode.value ? { recovery_code: recoveryCode.value } : { code: recoveryCode.value }
        );

        if (!response?.ok) {
            await reportFailure(response);
            return;
        }

        const data = (await response.json().catch(() => ({}))) as { redirect?: string };
        router.visit(data.redirect ?? "/dashboard");
    };

    /**
     * Unified submit handler for the Login page.
     *
     * Delegates to password login first and, once Fortify indicates that
     * second-factor verification is required, delegates to the challenge
     * endpoint on subsequent submits.
     */
    const submit = async (): Promise<void> => {
        if (requiresTwoFactor.value) {
            await submitTwoFactorChallenge();
            return;
        }
        await submitLogin();
    };

    /**
     * Leave the challenge for the password step — another account, or a
     * mistyped name. The name stays filled in; the code and its mode are
     * dropped, and signing in again starts a new challenge.
     */
    const backToCredentials = (): void => {
        requiresTwoFactor.value = false;
        recoveryCode.value = "";
        showRecoveryCode.value = false;
        errors.value = {};
    };

    return {
        errors,
        name,
        password,
        remember,
        requiresTwoFactor,
        recoveryCode,
        showRecoveryCode,
        processing,
        submit,
        backToCredentials
    };
};
