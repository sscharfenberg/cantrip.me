// @vitest-environment node
import { beforeEach, describe, expect, it, vi } from "vitest";

describe("useSetCompletionView", () => {
    beforeEach(() => {
        localStorage.clear();
        vi.resetModules();
    });

    const load = async () => (await import("Composables/useSetCompletionView.ts")).useSetCompletionView;

    it("starts on the set as printed, most complete first", async () => {
        const { view, sort } = (await load())();
        expect(view.value).toBe("set");
        expect(sort.value).toBe("completion");
    });

    it("restores the stored choices and ignores unknown ones", async () => {
        localStorage.setItem("cantrip:set-completion:view", "master");
        localStorage.setItem("cantrip:set-completion:sort", "price");
        const { view, sort } = (await load())();
        expect(view.value).toBe("master");
        expect(sort.value).toBe("completion");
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
