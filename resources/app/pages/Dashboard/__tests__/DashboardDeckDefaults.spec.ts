import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia.ts";
import { clearAllDeckSortOverrides, useDeckSort } from "Composables/useDeckSort.ts";
import { clearAllDeckViewOverrides, useDeckView } from "Composables/useDeckView.ts";
import DashboardDeckSort from "../DashboardDeckSort.vue";
import DashboardDeckView from "../DashboardDeckView.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const signIn = (user: Record<string, string>) => setPageProps({ auth: { user } });

describe("Saving a new deck default on the dashboard", () => {
    it("reaches a deck already shown with the old sort default", async () => {
        clearAllDeckSortOverrides();
        signIn({ deck_sort_default: "mana" });
        expect(useDeckSort("deck-1").sortMode.value).toBe("mana");
        const wrapper = mount(DashboardDeckSort);

        signIn({ deck_sort_default: "name" });
        wrapper.findComponent({ name: "Form" }).vm.$emit("success");

        expect(useDeckSort("deck-1").sortMode.value).toBe("name");
    });

    it("reaches a deck already shown with the old view default", async () => {
        clearAllDeckViewOverrides();
        signIn({ deck_view_default: "text" });
        expect(useDeckView("deck-1").viewMode.value).toBe("text");
        const wrapper = mount(DashboardDeckView);

        signIn({ deck_view_default: "cards" });
        wrapper.findComponent({ name: "Form" }).vm.$emit("success");

        expect(useDeckView("deck-1").viewMode.value).toBe("cards");
    });
});
