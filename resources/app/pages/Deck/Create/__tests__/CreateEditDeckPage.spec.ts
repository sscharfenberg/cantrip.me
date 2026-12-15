import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { makeCommanderResult } from "@/test/factories/deckList.ts";
import { setTestMessages } from "@/test/i18n.ts";
import { formMocks, setPageProps } from "@/test/inertia.ts";
import MonoSelect from "Components/Form/Select/MonoSelect.vue";
import type { BracketSuggestion } from "Types/deckPage.ts";
import CreateEditDeckPage from "../CreateEditDeckPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const existingDeck = {
    id: "deck-1",
    name: "Krenko",
    description: null,
    format: "legacy",
    visibility: "private" as const,
    container_id: "deckbox",
    bracket: null,
    suggestedBracket: null,
    commander: null,
    companion: null,
    signatureSpell: null,
    partnerSignatureSpell: null,
    cards: [],
    heroCard: null
};

beforeEach(() => {
    setPageProps({ csrfToken: "csrf-token" });
});

const render = () =>
    mount(CreateEditDeckPage, {
        props: {
            mode: "edit",
            formats: ["legacy"],
            capabilities: {},
            nameMax: 100,
            descriptionMax: 1000,
            existingDeck,
            containers: [
                { id: "deckbox", name: "Goblin Box", type: "deckbox", is_deckbox: true },
                { id: "binder", name: "Red Binder", type: "binder", is_deckbox: false }
            ]
        },
        global: { stubs: { CommandZoneField: true, DeckHeroImagePicker: true, DeckFormatCapabilities: true } }
    });

/** The `move_to` picker: the only select offering "unsorted". */
const moveToSelect = (wrapper: ReturnType<typeof render>) =>
    wrapper
        .findAllComponents(MonoSelect)
        .find(select => (select.props("options") as { value: string }[]).some(o => o.value === "unsorted"));

describe("CreateEditDeckPage — where the claimed copies of a card leaving the command zone go", () => {
    it("asks nothing until the server does", () => {
        const wrapper = render();

        expect(moveToSelect(wrapper)).toBeUndefined();
        expect(wrapper.find('input[name="move_to"]').exists()).toBe(false);
    });

    it("asks with the server's question, Unsorted preselected, the deckbox left out", async () => {
        const wrapper = render();
        formMocks[formMocks.length - 1].errors.move_to = "1× Krenko will leave the deck.";
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain("1× Krenko will leave the deck.");
        expect(moveToSelect(wrapper)!.props("options")).toEqual([
            { value: "unsorted", label: "pages.collection.unsorted" },
            { value: "binder", label: "Red Binder" }
        ]);
        expect((wrapper.find('input[name="move_to"]').element as HTMLInputElement).value).toBe("unsorted");
    });

    it("sends the container picked", async () => {
        const wrapper = render();
        formMocks[formMocks.length - 1].errors.move_to = "1× Krenko will leave the deck.";
        await wrapper.vm.$nextTick();

        moveToSelect(wrapper)!.vm.$emit("change", "binder");
        await wrapper.vm.$nextTick();

        expect((wrapper.find('input[name="move_to"]').element as HTMLInputElement).value).toBe("binder");
    });
});

describe("CreateEditDeckPage — an Oathbreaker deck with a partner", () => {
    const oathbreaker = {
        format: "oathbreaker",
        minDeckSize: 60,
        maxDeckSize: 60,
        maxSideboardSize: 0,
        maxCopies: 1,
        isSingleton: true,
        requiresCommander: true,
        maxCommanders: 2,
        enforcesColorIdentity: true,
        hasSignatureSpell: true,
        companionPlacement: "outside" as const,
        usesGameChangerList: false
    };
    const card = (name: string) => makeCommanderResult(name);
    const renderOathbreaker = (partnerSignatureSpell: ReturnType<typeof card> | null) =>
        mount(CreateEditDeckPage, {
            props: {
                mode: "edit",
                formats: ["oathbreaker"],
                capabilities: { oathbreaker },
                nameMax: 100,
                descriptionMax: 1000,
                existingDeck: {
                    ...existingDeck,
                    format: "oathbreaker",
                    commander: card("Will Kenrith"),
                    signatureSpell: card("Brainstorm"),
                    companion: card("Rowan Kenrith"),
                    partnerSignatureSpell
                }
            },
            global: { stubs: { CommandZoneField: true, DeckHeroImagePicker: true, DeckFormatCapabilities: true } }
        });

    it("cannot be saved while the partner has no signature spell of its own", () => {
        const submit = (partnerSpell: ReturnType<typeof card> | null) =>
            renderOathbreaker(partnerSpell).find("button[type=submit]").attributes("disabled");

        expect(submit(null)).toBeDefined();
        expect(submit(card("Lightning Bolt"))).toBeUndefined();
    });

    it("hands the partner's spell to the command zone field", () => {
        const bolt = card("Lightning Bolt");
        const field = renderOathbreaker(bolt).findComponent({ name: "CommandZoneField" });

        expect(field.props("partnerSignatureSpell")).toEqual(bolt);
        expect(field.props("companion")).toEqual(card("Rowan Kenrith"));
    });
});

describe("CreateEditDeckPage — the bracket field of a Commander deck", () => {
    const commander = {
        format: "commander",
        minDeckSize: 100,
        maxDeckSize: 100,
        maxSideboardSize: 0,
        maxCopies: 1,
        isSingleton: true,
        requiresCommander: true,
        maxCommanders: 2,
        enforcesColorIdentity: true,
        hasSignatureSpell: false,
        companionPlacement: "outside" as const,
        usesGameChangerList: true
    };
    const renderCommander = (suggestedBracket: BracketSuggestion | null) =>
        mount(CreateEditDeckPage, {
            props: {
                mode: "edit",
                formats: ["commander"],
                capabilities: { commander },
                nameMax: 100,
                descriptionMax: 1000,
                existingDeck: { ...existingDeck, format: "commander", suggestedBracket }
            },
            global: { stubs: { CommandZoneField: true, DeckHeroImagePicker: true, DeckFormatCapabilities: true } }
        });

    it("links to the help page that tells the brackets apart", () => {
        const link = renderCommander(null).find('a[href="/help/brackets"]');

        expect(link.exists()).toBe(true);
        expect(link.attributes("target")).toBe("_blank");
    });

    it("names the fast-mana Game Changers when they set the suggestion", () => {
        setTestMessages({
            de: { form: { fields: { deck_bracket_suggested_fast_mana: "Bracket {minimum}: {count} Fast Mana" } } }
        });
        const wrapper = renderCommander({ minimum: 4, reason: "fast_mana", game_changers: 2, fast_mana: 1, mld: 0 });

        expect(wrapper.text()).toContain("Bracket 4: 1 Fast Mana");
    });
});
