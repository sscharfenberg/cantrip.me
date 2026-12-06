import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { nextTick } from "vue";
import { intersectionObservers } from "@/test/observers.ts";
import FaceImageLazy from "../FaceImageLazy.vue";

/** Mount a double-faced card and scroll it into view, so its images render. */
const visibleCard = async () => {
    const wrapper = mount(FaceImageLazy, {
        props: { cardImage0: "/front.jpg", cardImage1: "/back.jpg", name: "Delver of Secrets" }
    });
    intersectionObservers[intersectionObservers.length - 1].trigger([{ target: wrapper.element, isIntersecting: true }]);
    await nextTick();
    return wrapper;
};

describe("FaceImageLazy — keyboard", () => {
    it("opens the preview from the visible face with Enter or Space", async () => {
        const wrapper = await visibleCard();
        const front = wrapper.find(".face-image__front");

        await front.trigger("keydown", { key: "Enter" });
        await front.trigger("keydown", { key: " " });

        expect(front.attributes("role")).toBe("button");
        expect(front.attributes("aria-label")).toBe("Delver of Secrets");
        expect(wrapper.emitted("preview")).toHaveLength(2);
    });

    it("puts only the visible face in the tab order", async () => {
        const wrapper = await visibleCard();

        expect(wrapper.find(".face-image__front").attributes("tabindex")).toBe("0");
        expect(wrapper.find(".face-image__back").attributes("tabindex")).toBe("-1");
    });

    it("names the flip button", async () => {
        const wrapper = await visibleCard();

        expect(wrapper.find(".face-image__flip").attributes("aria-label")).toBe("components.card_face_image.flip");
    });
});
