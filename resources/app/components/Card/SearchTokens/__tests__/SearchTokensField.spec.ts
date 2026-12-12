import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import SearchTokensField from "../SearchTokensField.vue";

describe("SearchTokensField", () => {
    function mountField() {
        return mount(
            {
                components: { SearchTokensField },
                template: `<form @submit.prevent="submitted = true">
                    <search-tokens-field><input class="form-input" /></search-tokens-field>
                </form>`,
                data: () => ({ submitted: false })
            },
            { attachTo: document.body }
        );
    }

    it("puts the (i) button beside the input, inside one field", () => {
        const wrapper = mountField();
        const field = wrapper.find(".search-tokens-field");

        expect(field.find("input.form-input").exists()).toBe(true);
        expect(field.find("button").attributes("aria-label")).toBe("card.search.tokens.open");
    });

    it("never submits the form it sits in, so Enter in the input still searches", () => {
        const wrapper = mountField();

        expect(wrapper.find("button").attributes("type")).toBe("button");
    });

    it("opens a popup explaining every token", async () => {
        const wrapper = mountField();
        const popup = wrapper.find("dialog[popover]");
        const toggle = vi.spyOn(popup.element as HTMLElement, "togglePopover");

        await wrapper.find("button").trigger("click");

        expect(toggle).toHaveBeenCalled();
        const text = popup.text();
        for (const token of ["t:", "o:", "mv", "r:", "c:", "id:", "set:", "cn:", "-"]) {
            expect(text).toContain(token);
        }
        for (const row of ["name", "type", "oracle", "mv", "rarity", "color", "identity", "set", "number", "negate"]) {
            expect(text).toContain(`card.search.tokens.rows.${row}`);
        }
        expect(wrapper.vm.submitted).toBe(false);
    });
});
