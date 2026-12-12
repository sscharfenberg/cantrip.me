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
    owned: 0,
    proxies: 0,
    in_set: true,
    missing_in_set: false,
    ...overrides
});

/** #1 owned, #2 missing, #3a/#3b one number with #3b owned, #4 beyond the printed size. */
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
        released_at: "2020-01-01",
        printed_size: 3
    },
    progress: { set: { owned: 2, total: 3 }, master: { owned: 2, total: 5 } },
    printings: [
        printing("1", { owned: 2 }),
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

/** A set Scryfall knows no printed size of: no printing is part of a set as printed. */
const unsized: Props = {
    set: { ...props.set, printed_size: null },
    progress: { set: null, master: { owned: 1, total: 2 } },
    printings: [printing("1", { owned: 1, in_set: false }), printing("2", { in_set: false })]
};

const numbers = (wrapper: Awaited<ReturnType<typeof mountPage>>, selector = ".printing") =>
    wrapper.findAll(selector).map(item => item.find(".printing__number").text());

describe("SetPage", () => {
    beforeEach(() => localStorage.clear());

    it("shows the set as printed, its unfilled numbers marked missing", async () => {
        const wrapper = await mountPage("set");
        expect(numbers(wrapper)).toEqual(["#1", "#2", "#3a", "#3b"]);
        expect(numbers(wrapper, ".printing--missing")).toEqual(["#2"]);
        expect(wrapper.text()).toContain("pages.sets.progress");
    });

    it("shows every printing in the master set, each unowned one missing", async () => {
        const wrapper = await mountPage("master");
        expect(numbers(wrapper)).toEqual(["#1", "#2", "#3a", "#3b", "#4"]);
        expect(numbers(wrapper, ".printing--missing")).toEqual(["#2", "#3a", "#4"]);
    });

    it("narrows to the missing cards on request", async () => {
        const wrapper = await mountPage("master");
        await wrapper.find("#set_completion_only_missing").setValue(true);
        expect(numbers(wrapper)).toEqual(["#2", "#3a", "#4"]);
    });

    it("downloads the missing cards of the view shown", async () => {
        const set = await mountPage("set");
        expect(set.find("a[download]").attributes("href")).toBe("/collection/sets/tst/missing?view=set");
        const master = await mountPage("master");
        expect(master.find("a[download]").attributes("href")).toBe("/collection/sets/tst/missing?view=master");
    });

    it("shows the master set in the set view of a set without a printed size", async () => {
        const wrapper = await mountPage("set", unsized);
        expect(numbers(wrapper)).toEqual(["#1", "#2"]);
        expect(numbers(wrapper, ".printing--missing")).toEqual(["#2"]);
        expect(wrapper.find("a[download]").attributes("href")).toBe("/collection/sets/tst/missing?view=master");
        expect(wrapper.text()).toContain("pages.sets.master_only_explanation");
    });

    it("opens the preview of a clicked printing", async () => {
        const wrapper = await mountPage("set");
        await wrapper.findAll(".printing__card")[1].trigger("click");
        expect(wrapper.find("card-preview-modal-stub").attributes("previewurl")).toBe("/cards/id-2/preview");
    });
});
