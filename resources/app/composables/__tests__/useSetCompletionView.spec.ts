// @vitest-environment node
import { beforeEach, describe, expect, it, vi } from "vitest";

describe("useSetCompletionView", () => {
    beforeEach(() => {
        localStorage.clear();
        vi.resetModules();
    });

    const load = async () => (await import("Composables/useSetCompletionView.ts")).useSetCompletionView;

    it("starts on the main set, most unique cards owned first", async () => {
        const { view, sort } = (await load())();
        expect(view.value).toBe("set");
        expect(sort.value).toBe("owned");
    });

    it("restores the stored choices and ignores unknown ones", async () => {
        localStorage.setItem("cantrip:set-completion:view", "master");
        localStorage.setItem("cantrip:set-completion:sort", "price");
        const { view, sort } = (await load())();
        expect(view.value).toBe("master");
        expect(sort.value).toBe("owned");
    });

    it("restores each order the dropdown offers", async () => {
        for (const stored of ["completion", "value"]) {
            localStorage.setItem("cantrip:set-completion:sort", stored);
            vi.resetModules();
            const { sort } = (await load())();
            expect(sort.value).toBe(stored);
        }
    });

    it("shares one state between callers and stores each change", async () => {
        const useSetCompletionView = await load();
        const list = useSetCompletionView();
        const page = useSetCompletionView();
        list.setView("master");
        list.setSort("released");
        expect(page.view.value).toBe("master");
        expect(page.sort.value).toBe("released");
        expect(localStorage.getItem("cantrip:set-completion:view")).toBe("master");
        expect(localStorage.getItem("cantrip:set-completion:sort")).toBe("released");
    });
});
