import { shallowMount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia.ts";
import { useTwoFactorAuth } from "Composables/useTwoFactorAuth.ts";
import TwoFactor from "../TwoFactor.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

describe("TwoFactor", () => {
    it("leaves no recovery codes or setup secrets behind when the page goes", () => {
        setPageProps({ csrfToken: "csrf", twoFactorEnabled: true, requiresConfirmation: true });
        const auth = useTwoFactorAuth();
        auth.recoveryCodesList.value = ["code-1", "code-2"];
        auth.isRecoveryCodesVisible.value = true;
        auth.manualSetupKey.value = "SECRET";
        const wrapper = shallowMount(TwoFactor);

        wrapper.unmount();

        expect(auth.recoveryCodesList.value).toEqual([]);
        expect(auth.isRecoveryCodesVisible.value).toBe(false);
        expect(auth.manualSetupKey.value).toBeNull();
    });
});
