import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { SetCompletionPrinting, SetCompletionSet, SetProgress } from "Types/setCompletion";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const printing = (number: string, overrides: Partial<SetCompletionPrinting> = {}): SetCompletionPrinting => ({
    id: `id-${number}`,
    name: `Card ${number}`,
    collector_number: number,
    rarity: "common",
    image: `/img/${number}.webp`,
    image_back: null,
    owned: 0,
    proxies: 0,
    in_set: true,
    missing_in_set: false,
    ...overrides
});

/** #1 owned and double-faced, #2 missing, #3a/#3b one number with #3b owned, #4 a special version outside the main set. */
type Props = {
    set: SetCompletionSet;
    progress: { set: SetProgress | null; master: SetProgress };
    printings: SetCompletionPrinting[];
};

const props: Props = {
    set: {
        code: "tst",
        name: "Test Set",
        path: null,
        set_type: "expansion",
        released_at: "2020-01-01"
    },
    progress: { set: { owned: 2, total: 3 }, master: { owned: 2, total: 5 } },
    printings: [
        printing("1", { owned: 2, image_back: "/img/1-back.webp" }),
        printing("2", { missing_in_set: true }),
        printing("3a"),
        printing("3b", { owned: 1 }),
        printing("4", { in_set: false, proxies: 1 })
    ]
};

const mountPage = async (view: "set" | "master", overrides: Partial<Props> = {}) => {
    localStorage.setItem("cantrip:set-completion:view", view);
    vi.resetModules();
    const SetPage = (await import("@/pages/Collection/Sets/SetPage.vue")).default;
    return mount(SetPage, { props: { ...props, ...overrides }, global: { stubs: { CardPreviewModal: true } } });
};

/** A set without a main set: no printing is a regular card of it. */
const unsized: Props = {
    set: props.set,
    progress: { set: null, master: { owned: 1, total: 2 } },
    printings: [printing("1", { owned: 1, in_set: false }), printing("2", { in_set: false })]
};

const numbers = (wrapper: Awaited<ReturnType<typeof mountPage>>, selector = ".printing") =>
    wrapper.findAll(selector).map(item => item.find(".printing__number").text());

describe("SetPage", () => {
    beforeEach(() => localStorage.clear());

    it("shows the main set, its unfilled numbers marked missing", async () => {
        const wrapper = await mountPage("set");
        expect(numbers(wrapper)).toEqual(["#1", "#2", "#3a", "#3b"]);
        expect(numbers(wrapper, ".printing--missing")).toEqual(["#2"]);
        expect(wrapper.text()).toContain("pages.sets.summary.owned");
    });

    it("shows every printing in the master set, each unowned one missing", async () => {
        const wrapper = await mountPage("master");
        expect(numbers(wrapper)).toEqual(["#1", "#2", "#3a", "#3b", "#4"]);
        expect(numbers(wrapper, ".printing--missing")).toEqual(["#2", "#3a", "#4"]);
    });

    it("shows all cards until a filter is picked", async () => {
        const wrapper = await mountPage("master");
        const checked = wrapper.find<HTMLInputElement>('input[name="set_completion_filter"]:checked');
        expect(checked.element.value).toBe("all");
    });

    it("narrows to the missing cards on request", async () => {
        const wrapper = await mountPage("master");
        await wrapper.find('input[name="set_completion_filter"][value="missing"]').setValue(true);
        expect(numbers(wrapper)).toEqual(["#2", "#3a", "#4"]);

        await wrapper.find('input[name="set_completion_filter"][value="all"]').setValue(true);
        expect(numbers(wrapper)).toEqual(["#1", "#2", "#3a", "#3b", "#4"]);
    });

    it("narrows to the collected cards on request, proxies not counted", async () => {
        const wrapper = await mountPage("set");
        await wrapper.find('input[name="set_completion_filter"][value="collected"]').setValue(true);
        expect(numbers(wrapper)).toEqual(["#1", "#3b"]);

        const master = await mountPage("master");
        await master.find('input[name="set_completion_filter"][value="collected"]').setValue(true);
        expect(numbers(master)).toEqual(["#1", "#3b"]);
    });

    it("says so when no card is collected or none is missing", async () => {
        const nothingOwned: Props = {
            ...props,
            printings: props.printings.map(item => ({ ...item, owned: 0, missing_in_set: item.in_set }))
        };
        const wrapper = await mountPage("set", nothingOwned);
        await wrapper.find('input[name="set_completion_filter"][value="collected"]').setValue(true);
        expect(wrapper.find(".printings").exists()).toBe(false);
        expect(wrapper.text()).toContain("pages.sets.none_collected");
        expect(wrapper.text()).not.toContain("pages.sets.complete");

        const complete: Props = {
            ...props,
            printings: props.printings.map(item => ({ ...item, owned: 1, missing_in_set: false }))
        };
        const done = await mountPage("set", complete);
        await done.find('input[name="set_completion_filter"][value="missing"]').setValue(true);
        expect(done.text()).toContain("pages.sets.complete");
        expect(done.text()).not.toContain("pages.sets.none_collected");
    });

    it("downloads the missing cards of the view shown", async () => {
        const set = await mountPage("set");
        expect(set.find("a[download]").attributes("href")).toBe("/collection/sets/tst/missing?view=set");
        const master = await mountPage("master");
        expect(master.find("a[download]").attributes("href")).toBe("/collection/sets/tst/missing?view=master");
    });

    it("shows the master set in the main set view of a set without one", async () => {
        const wrapper = await mountPage("set", unsized);
        expect(numbers(wrapper)).toEqual(["#1", "#2"]);
        expect(numbers(wrapper, ".printing--missing")).toEqual(["#2"]);
        expect(wrapper.find("a[download]").attributes("href")).toBe("/collection/sets/tst/missing?view=master");
        expect(wrapper.text()).toContain("pages.sets.master_only.explanation");
    });

    it("opens the preview of a clicked printing", async () => {
        const wrapper = await mountPage("set");
        await wrapper.findAll(".printing-image__card")[1].trigger("click");
        expect(wrapper.find("card-preview-modal-stub").attributes("previewurl")).toBe("/cards/id-2/preview");
    });

    it("badges a missing printing in red", async () => {
        const wrapper = await mountPage("set");
        const badges = wrapper.findAll(".printing__missing");
        expect(badges).toHaveLength(1);
        expect(badges[0].classes()).toContain("error");
        expect(badges[0].find("svg").exists()).toBe(true);
        expect(badges[0].text()).toBe("pages.sets.missing");
        expect(wrapper.findAll(".printing")[1].find(".printing__missing").exists()).toBe(true);
    });

    it("turns a double-faced card without opening its preview", async () => {
        const wrapper = await mountPage("set");
        const [doubleFaced, singleFaced] = wrapper.findAll(".printing-image");
        expect(singleFaced.find(".face-image__flip").exists()).toBe(false);
        expect(doubleFaced.find(".face-image__back").attributes("src")).toBe("/img/1-back.webp");

        await doubleFaced.find(".face-image__flip").trigger("click");
        expect(doubleFaced.classes()).toContain("face-image--flipped");
        expect(wrapper.find("card-preview-modal-stub").exists()).toBe(false);

        await doubleFaced.trigger("transitionend");
        await doubleFaced.find(".face-image__flip").trigger("click");
        expect(doubleFaced.classes()).not.toContain("face-image--flipped");
    });
});
