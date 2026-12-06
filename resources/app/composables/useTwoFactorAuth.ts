import { router, usePage } from "@inertiajs/vue3";
import type { ComputedRef, Ref } from "vue";
import { computed, ref } from "vue";
import { toastRequestFailure } from "@/utils/requestFailure.ts";

/** Return type of the {@link useTwoFactorAuth} composable. */
export type UseTwoFactorAuthReturn = {
    qrCodeSvg: Ref<string | null>;
    manualSetupKey: Ref<string | null>;
    recoveryCodesList: Ref<string[]>;
    validationErrors: Ref<Record<string, string>>;
    processing: Ref<boolean>;
    isRecoveryCodesVisible: Ref<boolean>;
    showSetupModal: Ref<boolean>;
    requiresConfirmation: ComputedRef<boolean>;
    requiresPasswordConfirmation: ComputedRef<boolean>;
    twoFactorEnabled: ComputedRef<boolean>;
    hasSetupData: ComputedRef<boolean>;
    clearSetupData: () => void;
    clearErrors: () => void;
    clearTwoFactorAuthData: () => void;
    confirmPassword: (pw: string) => Promise<boolean>;
    enableTwoFactor: (pw: string) => Promise<void>;
    disableTwoFactor: (pw: string) => Promise<void>;
    handleShowRecoveryCodes: (pw: string) => Promise<void>;
    handleRegenerateRecoveryCodes: (pw: string) => Promise<void>;
    fetchSetupData: () => Promise<void>;
    fetchRecoveryCodes: () => Promise<void>;
};

/** A request the server answered with an error status. */
class RequestFailed extends Error {
    readonly status: number;

    constructor(status: number) {
        super(`Request failed: ${status}`);
        this.status = status;
    }
}

/**
 * Perform a JSON GET request against the given URL.
 *
 * Thin wrapper around `fetch` that sets the `Accept` header,
 * checks for a successful response status, and parses the body as JSON.
 *
 * @template T - The expected shape of the JSON response body.
 * @param url - The endpoint to request.
 * @returns The parsed JSON response.
 * @throws {RequestFailed} When the response status is not OK; whatever `fetch`
 *   throws when no answer arrived.
 */
const fetchJson = async <T>(url: string): Promise<T> => {
    const response = await fetch(url, {
        headers: { Accept: "application/json" }
    });

    if (!response.ok) {
        throw new RequestFailed(response.status);
    }

    return response.json();
};

/** The status a failed {@link fetchJson} carries; 0 when no answer arrived. */
const failedStatus = (error: unknown): number => (error instanceof RequestFailed ? error.status : 0);

// Shared reactive state — declared outside the composable so that every
// component calling `useTwoFactorAuth()` operates on the same data.
const manualSetupKey = ref<string | null>(null);
const qrCodeSvg = ref<string | null>(null);
const recoveryCodesList = ref<string[]>([]);
const isRecoveryCodesVisible = ref(false);
const showSetupModal = ref(false);

/** Whether both the QR code and manual setup key have been loaded. */
const hasSetupData = computed<boolean>(() => qrCodeSvg.value !== null && manualSetupKey.value !== null);

/**
 * Composable that manages two-factor authentication setup and recovery codes.
 *
 * The 2FA state (QR code, setup key, recovery codes) is shared across every
 * consumer so that multiple components can read/write it without
 * prop-drilling. A request that fails says so in an error toast.
 *
 * Interacts with Fortify's built-in 2FA endpoints:
 * - `GET /user/two-factor-qr-code` — SVG of the TOTP QR code.
 * - `GET /user/two-factor-secret-key` — manual entry key for authenticator apps.
 * - `GET /user/two-factor-recovery-codes` — one-time-use backup codes.
 */
export const useTwoFactorAuth = (): UseTwoFactorAuthReturn => {
    // Per-component — each consumer gets its own processing state and
    // validation errors, so that submitting one form neither disables the
    // buttons of its sibling forms nor shows its errors under them.
    const processing = ref(false);
    const validationErrors = ref<Record<string, string>>({});

    /**
     * Reset the QR code and manual setup key refs and clear any errors.
     *
     * Useful when the user cancels the 2FA enrollment flow and the
     * setup UI needs to return to its initial state.
     */
    const clearSetupData = (): void => {
        manualSetupKey.value = null;
        qrCodeSvg.value = null;
        clearErrors();
    };

    /** Clear this form's validation errors. */
    const clearErrors = (): void => {
        validationErrors.value = {};
    };

    /**
     * Reset every piece of 2FA state (setup data, recovery codes, errors).
     *
     * Intended to be called after 2FA has been fully disabled so the UI
     * no longer displays stale data from a previous enrollment.
     */
    const clearTwoFactorAuthData = (): void => {
        clearSetupData();
        clearErrors();
        recoveryCodesList.value = [];
        isRecoveryCodesVisible.value = false;
        showSetupModal.value = false;
    };

    /**
     * Fetch the current set of one-time-use recovery codes from Fortify.
     *
     * Recovery codes let the user regain access to their account if they
     * lose their authenticator device. The codes should be displayed once
     * and stored securely by the user.
     */
    const fetchRecoveryCodes = async (): Promise<void> => {
        try {
            clearErrors();
            recoveryCodesList.value = await fetchJson<string[]>("/user/two-factor-recovery-codes");
        } catch (error) {
            toastRequestFailure(failedStatus(error));
            recoveryCodesList.value = [];
        }
    };

    /**
     * Fetch the TOTP QR code SVG and the manual setup key from Fortify, in
     * parallel — everything the enrollment screen needs.
     *
     * The SVG is rendered directly so the user can scan it with their
     * authenticator app; the setup key is the base-32 secret to type in when
     * scanning is not possible. The screen needs both, so a failure of either
     * clears both and shows one toast.
     */
    const fetchSetupData = async (): Promise<void> => {
        clearErrors();
        try {
            const [qrCode, setupKey] = await Promise.all([
                fetchJson<{ svg: string; url: string }>("/user/two-factor-qr-code"),
                fetchJson<{ secretKey: string }>("/user/two-factor-secret-key")
            ]);
            qrCodeSvg.value = qrCode.svg;
            manualSetupKey.value = setupKey.secretKey;
        } catch (error) {
            qrCodeSvg.value = null;
            manualSetupKey.value = null;
            toastRequestFailure(failedStatus(error));
        }
    };

    const page = usePage();
    const requiresConfirmation = computed(() => page.props.requiresConfirmation as boolean);
    const requiresPasswordConfirmation = computed(() => page.props.requiresPasswordConfirmation as boolean);
    const twoFactorEnabled = computed(() => page.props.twoFactorEnabled as boolean);

    /**
     * Validate the user's password against the backend and mark it as confirmed
     * in the session. Uses a plain `fetch` (not Inertia) because this is a
     * side-effect-only API call — we need to set `auth.password_confirmed_at`
     * in the session so that Fortify's `password.confirm` middleware passes on
     * the subsequent 2FA enable request, without triggering an Inertia page visit.
     *
     * @returns `true` when the password was accepted, `false` otherwise: the
     *   validation errors are in `validationErrors`, any other failure (an
     *   expired session, a server error, no answer at all) gets a toast.
     */
    const confirmPassword = async (pw: string): Promise<boolean> => {
        const response = await fetch("/confirm-password", {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-CSRF-TOKEN": page.props.csrfToken as string
            },
            body: JSON.stringify({ password: pw })
        }).catch(() => null);
        if (!response?.ok) {
            // A non-JSON error body (an HTML error page, a 419) or no answer
            // must still resolve to `false`; every caller treats a rejection
            // as fatal and leaves `processing` stuck on.
            const data = response
                ? ((await response.json().catch(() => ({}))) as { errors?: Record<string, unknown> })
                : {};
            validationErrors.value = Object.fromEntries(
                Object.entries(data.errors ?? {}).map(([key, msgs]) => [key, Array.isArray(msgs) ? msgs[0] : msgs])
            );
            if (Object.keys(validationErrors.value).length === 0) {
                toastRequestFailure(response?.status ?? 0);
            }
            return false;
        }
        return true;
    };

    /**
     * Orchestrates the two-factor authentication enable flow.
     *
     * When `confirmPassword` is enabled in the Fortify config, the user's
     * password is validated first via {@link confirmPassword} to satisfy
     * Fortify's `password.confirm` middleware. Once confirmed (or skipped
     * when not required), an Inertia POST to Fortify's 2FA endpoint enables
     * TOTP for the authenticated user and opens the setup modal on success.
     */
    const enableTwoFactor = async (pw: string): Promise<void> => {
        processing.value = true;
        validationErrors.value = {};

        if (requiresPasswordConfirmation.value) {
            const confirmed = await confirmPassword(pw);
            if (!confirmed) {
                processing.value = false;
                return;
            }
        }

        router.post(
            "/user/two-factor-authentication",
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    showSetupModal.value = true;
                },
                onFinish: () => {
                    processing.value = false;
                }
            }
        );
    };

    /**
     * Orchestrates the two-factor authentication disable flow.
     *
     * Mirrors {@link enableTwoFactor}: when `confirmPassword` is active in the
     * Fortify config, the user's password is validated first via
     * {@link confirmPassword} so Fortify's `password.confirm` middleware passes
     * on the subsequent DELETE request. Using `router.delete` (not Inertia's
     * `<Form>`) avoids the 405 that occurs when Fortify's middleware tries to
     * redirect to the GET `password.confirm` route before the session is set.
     */
    const disableTwoFactor = async (pw: string): Promise<void> => {
        processing.value = true;
        validationErrors.value = {};
        showSetupModal.value = false;

        if (requiresPasswordConfirmation.value) {
            const confirmed = await confirmPassword(pw);
            if (!confirmed) {
                processing.value = false;
                return;
            }
        }

        router.delete("/user/two-factor-authentication", {
            preserveScroll: true,
            onSuccess: () => {
                clearTwoFactorAuthData();
            },
            onFinish: () => {
                processing.value = false;
            }
        });
    };

    /**
     * Fetch and reveal the current recovery codes for the authenticated user.
     *
     * Mirrors the same password-confirmation flow used by enabling 2FA: when
     * `confirmPassword` is active, this first confirms the password to satisfy
     * Fortify's `password.confirm` middleware, then requests recovery codes.
     * On success, recovery codes are marked as visible in the UI.
     */
    const handleShowRecoveryCodes = async (pw: string): Promise<void> => {
        processing.value = true;
        validationErrors.value = {};

        if (requiresPasswordConfirmation.value) {
            const confirmed = await confirmPassword(pw);
            if (!confirmed) {
                processing.value = false;
                return;
            }
        }

        await fetchRecoveryCodes();
        isRecoveryCodesVisible.value = recoveryCodesList.value.length > 0;
        processing.value = false;
    };

    /**
     * Generate a fresh set of recovery codes and refresh the displayed list.
     *
     * Uses the same password-confirmation guard as other 2FA-sensitive actions.
     * The regenerate endpoint is called as JSON to avoid Fortify's default
     * redirect response, then recovery codes are fetched again for display.
     */
    const handleRegenerateRecoveryCodes = async (pw: string): Promise<void> => {
        processing.value = true;
        validationErrors.value = {};
        const postRegenerate = async (): Promise<Response | null> =>
            fetch("/user/two-factor-recovery-codes", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN": page.props.csrfToken as string
                },
                body: JSON.stringify({})
            }).catch(() => null);

        let response = await postRegenerate();

        // Only ask for password again when the session confirmation has expired.
        if (response?.status === 423 && requiresPasswordConfirmation.value) {
            const confirmed = await confirmPassword(pw);
            if (!confirmed) {
                processing.value = false;
                return;
            }
            response = await postRegenerate();
        }

        if (!response?.ok) {
            toastRequestFailure(response?.status ?? 0);
            processing.value = false;
            return;
        }

        await fetchRecoveryCodes();
        isRecoveryCodesVisible.value = recoveryCodesList.value.length > 0;
        processing.value = false;
    };

    return {
        qrCodeSvg,
        manualSetupKey,
        recoveryCodesList,
        validationErrors,
        processing,
        isRecoveryCodesVisible,
        showSetupModal,
        requiresConfirmation,
        requiresPasswordConfirmation,
        twoFactorEnabled,
        hasSetupData,
        clearSetupData,
        clearErrors,
        clearTwoFactorAuthData,
        confirmPassword,
        enableTwoFactor,
        disableTwoFactor,
        handleShowRecoveryCodes,
        handleRegenerateRecoveryCodes,
        fetchSetupData,
        fetchRecoveryCodes
    };
};
