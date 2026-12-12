import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { SetCompletionRow } from "Types/setCompletion";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const row = (code: string, name: string): SetCompletionRow => ({
    code,
    name,
    path: null,
    set_type: "expansion",
    released_at: "2020-01-01",
    set: { owned: 1, total: 10 },
    master: { owned: 1, total: 20 },
    value: 0
});

const sets = [row("mh1", "Modern Horizons"), row("mh2", "Modern Horizons 2"), row("znr", "Zendikar Rising")];

const load = async () => (await import("@/pages/Collection/Sets/SetsPage.vue")).default;

const names = (wrapper: ReturnType<typeof mount>) => wrapper.findAll(".sets__link").map(link => link.text());

describe("SetsPage", () => {
    beforeEach(() => {
        vi.resetModules();
    });

    it("makes each row a link to its set's page", async () => {
        const wrapper = mount(await load(), { props: { sets } });

        const rows = wrapper.findAll(".sets__row");
        expect(rows).toHaveLength(3);
        for (const [index, set] of sets.entries()) {
            expect(rows[index].find("a.sets__link").attributes("href")).toBe(`/collection/sets/${set.code}`);
        }
    });

    it("lists only the sets the search finds, by name or code", async () => {
        const wrapper = mount(await load(), { props: { sets } });

        await wrapper.find(".sets-search input").setValue("horizons");
        expect(names(wrapper)).toEqual(["Modern Horizons", "Modern Horizons 2"]);

        await wrapper.find(".sets-search input").setValue("ZNR");
        expect(names(wrapper)).toEqual(["Zendikar Rising"]);
    });

    it("says so when no set matches", async () => {
        const wrapper = mount(await load(), { props: { sets } });

        await wrapper.find(".sets-search input").setValue("kamigawa");

        expect(wrapper.find(".sets").exists()).toBe(false);
        expect(wrapper.text()).toContain("pages.sets.search.none");
    });

    it("lists a set whose owned cards all lie outside its main set only in the master set view", async () => {
        const beyond: SetCompletionRow = { ...row("c21", "Commander 2021"), set: { owned: 0, total: 329 } };
        localStorage.setItem("cantrip:set-completion:view", "set");
        const wrapper = mount(await load(), { props: { sets: [...sets, beyond] } });
        expect(names(wrapper)).not.toContain("Commander 2021");

        await wrapper.find('input[name="set_completion_view"][value="master"]').setValue(true);

        expect(names(wrapper)).toContain("Commander 2021");
    });

    it("says where to look when no set has a card of its main set", async () => {
        const beyond: SetCompletionRow = { ...row("c21", "Commander 2021"), set: { owned: 0, total: 329 } };
        localStorage.setItem("cantrip:set-completion:view", "set");
        const wrapper = mount(await load(), { props: { sets: [beyond] } });

        expect(wrapper.find(".sets").exists()).toBe(false);
        expect(wrapper.text()).toContain("pages.sets.none_in_view");
        expect(wrapper.text()).not.toContain("pages.sets.search.none");
    });

    it("badges a set without a main set in the main set view, its tooltip explaining why", async () => {
        const promos: SetCompletionRow = { ...row("pmh2", "Modern Horizons 2 Promos"), set: null };
        localStorage.setItem("cantrip:set-completion:view", "set");
        const wrapper = mount(await load(), { props: { sets: [...sets, promos] } });

        const badges = wrapper.findAll(".sets__badge");
        expect(badges).toHaveLength(1);
        expect(badges[0].text()).toBe("pages.sets.master_only.label");
        expect(badges[0].attributes("data-tooltip")).toBe("pages.sets.master_only.explanation");
        expect(badges[0].attributes("tabindex")).toBe("0");
        const promosRow = wrapper.findAll(".sets__row").find(item => item.text().includes("Modern Horizons 2 Promos"));
        expect(promosRow?.find(".sets__badge").exists()).toBe(true);

        await wrapper.find('input[name="set_completion_view"][value="master"]').setValue(true);

        expect(wrapper.find(".sets__badge").exists()).toBe(false);
    });

    it("orders the list by the dropdown's pick and shows each set's value", async () => {
        localStorage.setItem("cantrip:set-completion:sort", "name");
        const priced = [
            { ...row("mh1", "Modern Horizons"), value: 1.5 },
            { ...row("mh2", "Modern Horizons 2"), value: 0 },
            { ...row("znr", "Zendikar Rising"), value: 20 }
        ];
        const wrapper = mount(await load(), { props: { sets: priced } });
        expect(names(wrapper)).toEqual(["Modern Horizons", "Modern Horizons 2", "Zendikar Rising"]);

        await wrapper.find(".sets-sort .form-select__button").trigger("click");
        const options = wrapper.findAll(".sets-sort .form-select__option");
        expect(options.map(option => option.attributes("data-value"))).toEqual([
            "completion",
            "owned",
            "released",
            "name",
            "value"
        ]);
        await options[4].trigger("click");

        expect(names(wrapper)).toEqual(["Zendikar Rising", "Modern Horizons", "Modern Horizons 2"]);
        expect(localStorage.getItem("cantrip:set-completion:sort")).toBe("value");
        // Intl puts a no-break space before the currency sign.
        const values = wrapper.findAll(".sets__value").map(value => value.text().replace(/\u00a0/g, " "));
        expect(values).toEqual(["· 20,00 €", "· 1,50 €"]);
    });

    it("keeps the search for the way back from a set's page", async () => {
        const SetsPage = await load();
        const first = mount(SetsPage, { props: { sets } });
        await first.find(".sets-search input").setValue("zendikar");
        first.unmount();

        const second = mount(SetsPage, { props: { sets } });

        expect((second.find(".sets-search input").element as HTMLInputElement).value).toBe("zendikar");
        expect(names(second)).toEqual(["Zendikar Rising"]);
    });
});
