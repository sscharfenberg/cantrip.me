import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { defineComponent, h, nextTick } from "vue";
import { makeCompanion } from "@/test/factories/deckCard.ts";
import { type DeckHighlightApi, provideDeckHighlight } from "Composables/useDeckHighlight.ts";
import DeckCompanionSection from "../DeckCompanionSection.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

/** Render the section under a highlight provider, as the deck page does. */
const render = (variant: "image" | "text", companion = makeCompanion({ cmc: 3 })) => {
    let api!: DeckHighlightApi;
    const Host = defineComponent({
        setup() {
            api = provideDeckHighlight(() => []);
            return () =>
                h(DeckCompanionSection, {
                    deckId: "d1",
                    companion,
                    variant,
                    isOwner: false,
                    heroCardId: null,
                    collectionMode: "A"
                });
        }
    });
    return { wrapper: mount(Host), api: () => api };
};

describe.each(["image", "text"] as const)("DeckCompanionSection — %s view", variant => {
    const tile = (wrapper: ReturnType<typeof render>["wrapper"]) =>
        wrapper.find(variant === "image" ? ".face-image" : "li.card");

    it("highlights the companion when a deck-stats selection matches it", async () => {
        const { wrapper, api } = render(variant);

        api().setManaValue(3);
        await nextTick();

        expect(tile(wrapper).classes()).toContain("highlighted");
    });

    it("leaves it alone when the selection does not match", async () => {
        const { wrapper, api } = render(variant);

        api().setManaValue(2);
        await nextTick();

        expect(tile(wrapper).classes()).not.toContain("highlighted");
    });
});

describe("DeckCompanionSection — the text view's hover preview", () => {
    it("hands the printing's flavor name to it", () => {
        const companion = makeCompanion();
        companion.default_card.flavor_name = "Mermaid's Pendant";

        const { wrapper } = render("text", companion);

        expect(wrapper.findComponent({ name: "CardImagePreview" }).props("flavorName")).toBe("Mermaid's Pendant");
    });
});
