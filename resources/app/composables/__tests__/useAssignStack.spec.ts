import { beforeEach, describe, expect, it, vi } from "vitest";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import { createTestI18n } from "@/test/i18n.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { withSetup } from "@/test/withSetup.ts";
import { useAssignStack } from "../useAssignStack.ts";
import { useToast } from "../useToast.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const URL = "/api/decks/d1/cards/c1/assigned-stacks";
const RELOAD = ["cards", "deck", "hasUnclaimedCards"];

let http: FetchMock;

beforeEach(() => {
    setPageProps({ csrfToken: "csrf-token" });
    http = installFetchMock();
    const { activeToasts, removeToast } = useToast();
    [...activeToasts.value].forEach(toast => removeToast(toast.id));
});

const assign = (stackId: string | null) =>
    withSetup(() => useAssignStack(), [createTestI18n()])[0].assignStack("d1", "c1", stackId, RELOAD);
const toastMessages = (): string[] => useToast().activeToasts.value.map(toast => toast.message);

describe("useAssignStack", () => {
    it("claims the stack and reloads what shows it", async () => {
        http.json(URL, {});

        await assign("s1");

        expect(http.lastCall(URL)).toMatchObject({
            method: "PATCH",
            headers: { "X-CSRF-TOKEN": "csrf-token" },
            body: { card_stack_id: "s1" }
        });
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({ only: RELOAD });
    });

    it("sends null to clear the claim", async () => {
        http.json(URL, {});

        await assign(null);

        expect(http.lastCall(URL)?.body).toEqual({ card_stack_id: null });
    });

    it("reloads nothing and says why when the server refuses", async () => {
        http.json(URL, { message: "That stack is claimed by another deck.", errors: {} }, 422);

        await assign("s1");

        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["That stack is claimed by another deck."]);
    });

    it("says so when no answer arrives", async () => {
        http.reject(URL);

        await assign("s1");

        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });
});
