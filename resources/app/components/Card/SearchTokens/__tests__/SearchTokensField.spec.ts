import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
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

    it("steps the (i) aside while a search is busy, keeping its open help open", async () => {
        const wrapper = mount(SearchTokensField, {
            props: { busy: false },
            slots: { default: '<input class="form-input" />' },
            attachTo: document.body
        });
        const help = () => wrapper.find(".search-tokens-field__help");
        expect(help().classes()).not.toContain("search-tokens-field__help--hidden");
        await wrapper.find("button").trigger("click");

        await wrapper.setProps({ busy: true });

        expect(help().classes()).toContain("search-tokens-field__help--hidden");
        expect(document.querySelector("dialog.modal-dialog")).not.toBeNull();

        await wrapper.setProps({ busy: false });
        expect(help().classes()).not.toContain("search-tokens-field__help--hidden");
    });

    it("never submits the form it sits in, so Enter in the input still searches", () => {
        const wrapper = mountField();

        expect(wrapper.find("button").attributes("type")).toBe("button");
    });

    it("opens a modal explaining every token", async () => {
        const wrapper = mountField();
        expect(document.querySelector("dialog.modal-dialog")).toBeNull();

        await wrapper.find("button").trigger("click");

        const modal = document.querySelector<HTMLDialogElement>("dialog.modal-dialog");
        expect(modal?.open).toBe(true);
        expect(modal?.querySelector(".modal-dialog__title")?.textContent).toContain("card.search.tokens.title");
        const text = modal?.textContent ?? "";
        for (const token of ["t:", "o:", "mv", "r:", "c:", "id:", "set:", "cn:", "-"]) {
            expect(text).toContain(token);
        }
        for (const row of ["name", "type", "oracle", "mv", "rarity", "color", "identity", "set", "number", "negate"]) {
            expect(text).toContain(`card.search.tokens.rows.${row}`);
        }
        expect(wrapper.vm.submitted).toBe(false);
    });

    it("removes the modal once it closes", async () => {
        vi.stubGlobal("matchMedia", () => ({ matches: true, media: "", addEventListener: () => {} }));
        const wrapper = mountField();
        await wrapper.find("button").trigger("click");

        document.querySelector<HTMLButtonElement>("dialog.modal-dialog .btn-close")?.click();
        await nextTick();

        expect(document.querySelector("dialog.modal-dialog")).toBeNull();
    });
});
