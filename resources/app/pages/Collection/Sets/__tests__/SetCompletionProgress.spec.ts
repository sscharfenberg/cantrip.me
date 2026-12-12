import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import SetCompletionProgress from "@/pages/Collection/Sets/SetCompletionProgress.vue";
import { setTestMessages } from "@/test/i18n.ts";

describe("SetCompletionProgress", () => {
    it("shows the percentage, the cards owned and the cards missing", () => {
        setTestMessages({
            de: {
                pages: {
                    sets: {
                        summary: {
                            label: "Vollständigkeit",
                            percent: "{percent} %",
                            owned: "{owned} von {total} Karten im Besitz",
                            missing: "{count} fehlt | {count} fehlen"
                        }
                    }
                }
            }
        });
        const wrapper = mount(SetCompletionProgress, { props: { progress: { owned: 1, total: 8 } } });

        expect(wrapper.find(".set-progress__percent").text()).toBe("12 %");
        expect(wrapper.find(".set-progress__counts").text()).toBe("1 von 8 Karten im Besitz · 7 fehlen");
        expect(wrapper.find<HTMLElement>(".set-progress__bar").element.style.width).toBe("12.5%");
        expect(wrapper.find(".set-progress--complete").exists()).toBe(false);
    });

    it("marks a complete set and names nothing missing", () => {
        const wrapper = mount(SetCompletionProgress, { props: { progress: { owned: 3, total: 3 } } });

        expect(wrapper.find(".set-progress--complete").exists()).toBe(true);
        expect(wrapper.find(".set-progress__percent svg").exists()).toBe(true);
        expect(wrapper.find(".set-progress__counts").text()).not.toContain("pages.sets.summary.missing");
    });

    it("does not mark a set one card short", () => {
        const wrapper = mount(SetCompletionProgress, { props: { progress: { owned: 2, total: 3 } } });

        expect(wrapper.find(".set-progress--complete").exists()).toBe(false);
        expect(wrapper.find(".set-progress__percent svg").exists()).toBe(false);
    });
});
