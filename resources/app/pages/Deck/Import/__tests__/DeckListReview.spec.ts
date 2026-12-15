import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import {
    commanderRules,
    makeCommanderResult,
    makeDeckListCard,
    makeDeckListLine,
    makeParseResult
} from "@/test/factories/deckList.ts";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import { setTestMessages } from "@/test/i18n.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import type { DeckListParseResult } from "Types/deckListImport.ts";
import DeckListReview from "../DeckListReview.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

let http: FetchMock;

beforeEach(() => {
    setPageProps({ csrfToken: "csrf-token" });
    http = installFetchMock();
});

const render = (result: DeckListParseResult, deckName = "My Deck") =>
    mount(DeckListReview, {
        props: { result, format: result.rules.format, nameMax: 64, deckName, "onUpdate:deckName": () => {} },
        global: { stubs: { CommanderCommandZonePickerModal: true, OathbreakerCommandZonePickerModal: true } }
    });

const confirmButton = (wrapper: ReturnType<typeof render>) => wrapper.find(".deck-list-review__confirm button");

/** Click confirm and let the request settle. */
const confirm = async (wrapper: ReturnType<typeof render>) => {
    await confirmButton(wrapper).trigger("click");
    await flushPromises();
};

describe("DeckListReview — the lines", () => {
    it("shows each resolved line with its card and printing", () => {
        const line = makeDeckListLine(
            makeDeckListCard("Lightning Bolt", { set_code: "2x2", collector_number: "117" }),
            {
                quantity: 4
            }
        );

        const text = render(makeParseResult([line]))
            .find(".review-line")
            .text();

        expect(text).toContain("Lightning Bolt");
        expect(text).toContain("2X2 #117");
        expect(text).toContain("4×");
    });

    it("shows a thumbnail of the printing, and a placeholder for an unresolved line", () => {
        http.json("/api/decks/import-list/search", []);
        const wrapper = render(makeParseResult([makeDeckListLine(), makeDeckListLine(null)]));
        const [resolved, unresolved] = wrapper.findAll(".review-line");

        expect(resolved.find(".review-line__main img.card-thumb").attributes("src")).toBe(
            "/card-images/Lightning Bolt.jpg"
        );
        expect(unresolved.find(".review-line__main img").exists()).toBe(false);
    });

    it("previews the card image when the row is hovered", () => {
        const row = render(makeParseResult([makeDeckListLine()])).find(".review-line .card-preview__trigger");

        expect(row.find(".review-line__main").exists()).toBe(true);
    });

    it("heads each section with the cards it will import", () => {
        http.json("/api/decks/import-list/search", []);
        const result = makeParseResult([
            makeDeckListLine(undefined, { quantity: 4 }),
            makeDeckListLine(null, { quantity: 9 })
        ]);

        expect(render(result).find(".deck-list-review__section h3").text()).toBe(
            "pages.deck_list_import.review.untitled_section (4)"
        );
    });

    it("shows the availability badge only when the collection is visible", () => {
        const owned = makeDeckListLine(makeDeckListCard("Bolt"), {
            availability: { state: "partial", needed: 4, exact: 1, other: 2, blocked: 0 }
        });
        const hidden = makeDeckListLine(makeDeckListCard("Shock"));
        const lines = render(makeParseResult([owned, hidden])).findAll(".review-line");

        expect(lines[0].find(".collection-availability--partial").exists()).toBe(true);
        expect(lines[1].find(".collection-availability").exists()).toBe(false);
    });

    it("shows server notices and client warnings", () => {
        const line = makeDeckListLine(makeDeckListCard("Mana Drain", { is_legal: false }), {
            notices: ["printing_not_found"]
        });

        const text = render(makeParseResult([line])).text();

        expect(text).toContain("pages.deck_list_import.notices.printing_not_found");
        expect(text).toContain("pages.deck_list_import.warnings.not_legal");
    });

    it("says which card a flavor name named, and hands the printing's flavor name to its preview", async () => {
        setTestMessages({
            de: {
                pages: { deck_list_import: { notices: { flavor_name: '"{name}" ist der Flavor-Name von {card}.' } } }
            }
        });
        const line = makeDeckListLine(makeDeckListCard("Wedding Ring", { flavor_name: "Mermaid's Pendant" }), {
            name: "Mermaid's Pendant",
            notices: ["flavor_name"]
        });

        const wrapper = render(makeParseResult([line]));

        expect(wrapper.text()).toContain('"Mermaid\'s Pendant" ist der Flavor-Name von Wedding Ring.');
        expect(wrapper.findComponent({ name: "CardImagePreview" }).props("flavorName")).toBe("Mermaid's Pendant");
    });

    it("reports skipped maybeboard cards", () => {
        const text = render(makeParseResult([makeDeckListLine()], { dropped: 3 })).text();

        expect(text).toContain("pages.deck_list_import.review.dropped");
        expect(text).not.toContain("pages.deck_list_import.review.tokens");
    });

    it("reports skipped tokens apart from the maybeboard", () => {
        setTestMessages({
            de: {
                pages: {
                    deck_list_import: {
                        review: {
                            tokens: "{count} Token wurde übersprungen. | {count} Token wurden übersprungen."
                        }
                    }
                }
            }
        });

        const text = render(makeParseResult([makeDeckListLine()], { tokens: 3 })).text();

        expect(text).toContain("3 Token wurden übersprungen.");
        expect(text).not.toContain("pages.deck_list_import.review.dropped");
    });
});

describe("DeckListReview — what blocks the confirm", () => {
    it("is blocked by an unresolved line and released by picking a search result", async () => {
        http.json("/api/decks/import-list/search", [{ card: makeDeckListCard("Lightning Bolt"), availability: null }]);
        const unresolved = makeDeckListLine(null, { raw: "4 Lightnig Bolt", name: "Lightnig Bolt", quantity: 4 });
        const wrapper = render(makeParseResult([unresolved]));
        await flushPromises();

        expect(confirmButton(wrapper).attributes("disabled")).toBeDefined();
        expect(wrapper.text()).toContain("pages.deck_list_import.review.unresolved");
        // The search opened pre-filled with the pasted name and already ran.
        expect(http.lastCall("/api/decks/import-list/search")?.url).toBe(
            "/api/decks/import-list/search?format=legacy&q=Lightnig+Bolt&quantity=4"
        );

        await wrapper.find(".review-line__fix .candidate-list__row").trigger("click");

        expect(confirmButton(wrapper).attributes("disabled")).toBeUndefined();
        expect(wrapper.find(".review-line").text()).toContain("Lightning Bolt");
    });

    it("offers undo right beside the replacement notice, and undoing blocks again", async () => {
        http.json("/api/decks/import-list/search", [{ card: makeDeckListCard("Lightning Bolt"), availability: null }]);
        const wrapper = render(makeParseResult([makeDeckListLine(null)]));
        await flushPromises();
        await wrapper.find(".review-line__fix .candidate-list__row").trigger("click");

        const replaced = wrapper.find(".review-line__replaced");
        expect(replaced.find(".review-line__message--info").text()).toContain("pages.deck_list_import.line.replaced");
        await replaced.find("button").trigger("click");

        expect(wrapper.find(".review-line__replaced").exists()).toBe(false);
        expect(confirmButton(wrapper).attributes("disabled")).toBeDefined();
    });

    it("is released by leaving the unresolved line out", async () => {
        http.json("/api/decks/import-list/search", []);
        const wrapper = render(makeParseResult([makeDeckListLine(null), makeDeckListLine()]));

        await wrapper.find(".review-line input[type=checkbox]").setValue(false);

        expect(confirmButton(wrapper).attributes("disabled")).toBeUndefined();
    });

    it("is blocked while the deck has no name", () => {
        expect(confirmButton(render(makeParseResult([makeDeckListLine()]), "  ")).attributes("disabled")).toBeDefined();
    });

    it("is blocked while a commander format has no commander", () => {
        const wrapper = render(makeParseResult([makeDeckListLine()], { rules: commanderRules() }));

        expect(confirmButton(wrapper).attributes("disabled")).toBeDefined();
        expect(wrapper.text()).toContain("pages.deck_list_import.review.command_zone_missing");
    });

    it("is blocked while an Oathbreaker deck has no signature spell, and sends both once it has", async () => {
        http.json("/decks/import-list", { redirect: "/decks/x" });
        const rules = commanderRules({ format: "oathbreaker", hasSignatureSpell: true });
        const walker = makeCommanderResult("Chandra, Fire Artisan");
        const spell = makeCommanderResult("Lightning Bolt");

        const missing = render(
            makeParseResult([makeDeckListLine()], {
                rules,
                command_zone: {
                    commander: walker,
                    partner: null,
                    signature_spell: null,
                    partner_signature_spell: null,
                    printings: {},
                    finishes: {}
                }
            })
        );
        const complete = render(
            makeParseResult([makeDeckListLine()], {
                rules,
                command_zone: {
                    commander: walker,
                    partner: null,
                    signature_spell: spell,
                    partner_signature_spell: null,
                    printings: {},
                    finishes: {}
                }
            })
        );

        expect(confirmButton(missing).attributes("disabled")).toBeDefined();
        await confirm(complete);
        expect(http.lastCall("/decks/import-list")?.body).toMatchObject({
            commander_id: walker.id,
            companion_id: null,
            signature_spell_id: spell.id
        });
    });

    it("is blocked while a partner Oathbreaker has no spell of its own, and sends all four once it has", async () => {
        http.json("/decks/import-list", { redirect: "/decks/x" });
        const rules = commanderRules({ format: "oathbreaker", hasSignatureSpell: true });
        const will = makeCommanderResult("Will Kenrith");
        const rowan = makeCommanderResult("Rowan Kenrith");
        const brainstorm = makeCommanderResult("Brainstorm");
        const bolt = makeCommanderResult("Lightning Bolt");
        const zone = { commander: will, partner: rowan, signature_spell: brainstorm, printings: {}, finishes: {} };

        const missing = render(
            makeParseResult([makeDeckListLine()], { rules, command_zone: { ...zone, partner_signature_spell: null } })
        );
        const complete = render(
            makeParseResult([makeDeckListLine()], { rules, command_zone: { ...zone, partner_signature_spell: bolt } })
        );

        expect(confirmButton(missing).attributes("disabled")).toBeDefined();
        await confirm(complete);
        expect(http.lastCall("/decks/import-list")?.body).toMatchObject({
            commander_id: will.id,
            companion_id: rowan.id,
            signature_spell_id: brainstorm.id,
            partner_signature_spell_id: bolt.id
        });
    });

    it("is not blocked when the paste pre-filled the commander", () => {
        const result = makeParseResult([makeDeckListLine()], {
            rules: commanderRules(),
            command_zone: {
                commander: makeCommanderResult(),
                partner: null,
                signature_spell: null,
                partner_signature_spell: null,
                printings: {},
                finishes: {}
            }
        });

        expect(confirmButton(render(result)).attributes("disabled")).toBeUndefined();
    });
});

describe("DeckListReview — confirm", () => {
    it("sends the deck, the command zone and the rows, then visits the new deck", async () => {
        http.json("/decks/import-list", { redirect: "/decks/new-deck" });
        const krenko = makeDeckListCard("Krenko, Mob Boss");
        const result = makeParseResult(
            [
                makeDeckListLine(krenko),
                makeDeckListLine(makeDeckListCard("Sol Ring", { color_identity: null }), { category: "Ramp" }),
                makeDeckListLine(makeDeckListCard("Pyroblast"), { zone: "side", quantity: 2, finish: "etched" })
            ],
            {
                rules: commanderRules(),
                command_zone: {
                    commander: makeCommanderResult("Krenko, Mob Boss"),
                    partner: makeCommanderResult("Partner"),
                    signature_spell: null,
                    partner_signature_spell: null,
                    // The partner was picked, not pasted — it has no printing.
                    printings: { "oracle-Krenko, Mob Boss": "printing-ddt-52", "oracle-Somebody Else": "printing-x" },
                    finishes: { "oracle-Krenko, Mob Boss": "foil", "oracle-Somebody Else": "etched" }
                }
            }
        );

        await confirm(render(result, " Krenko Goblins "));

        expect(http.lastCall("/decks/import-list")?.body).toEqual({
            format: "commander",
            deck_name: "Krenko Goblins",
            commander_id: "oracle-Krenko, Mob Boss",
            companion_id: "oracle-Partner",
            signature_spell_id: null,
            partner_signature_spell_id: null,
            command_zone_printings: { "oracle-Krenko, Mob Boss": "printing-ddt-52" },
            command_zone_finishes: { "oracle-Krenko, Mob Boss": "foil" },
            rows: [
                {
                    oracle_card_id: "oracle-Sol Ring",
                    default_card_id: "printing-Sol Ring",
                    quantity: 1,
                    zone: "main",
                    category: "Ramp",
                    finish: null
                },
                {
                    oracle_card_id: "oracle-Pyroblast",
                    default_card_id: "printing-Pyroblast",
                    quantity: 2,
                    zone: "side",
                    category: null,
                    finish: "etched"
                }
            ]
        });
        expect(routerMock.visit).toHaveBeenCalledWith("/decks/new-deck");
    });

    it("sends the zone chosen for a guessed section", async () => {
        http.json("/decks/import-list", { redirect: "/decks/x" });
        const guessed = makeDeckListLine(makeDeckListCard("Pyroblast"), {
            section: 1,
            zone: "side",
            zone_guessed: true
        });
        const result = makeParseResult([makeDeckListLine(), guessed]);
        result.sections[1] = { index: 1, label: null, zone: "side", zone_guessed: true };
        const wrapper = render(result);

        wrapper.findComponent({ name: "MonoSelect" }).vm.$emit("change", "main");
        await confirm(wrapper);

        const rows = (http.lastCall("/decks/import-list")?.body as { rows: Array<{ zone: string }> }).rows;
        expect(rows.map(row => row.zone)).toEqual(["main", "main"]);
    });

    it("gives a commander picked from the list the printing and finish of its line", async () => {
        http.json("/decks/import-list", { redirect: "/decks/x" });
        const marchesa = makeDeckListCard("Queen Marchesa", { default_card_id: "printing-cmr-531" });
        const result = makeParseResult(
            [makeDeckListLine(marchesa, { finish: "etched" }), makeDeckListLine(makeDeckListCard("Sol Ring"))],
            { rules: commanderRules() }
        );
        const wrapper = render(result);

        wrapper
            .findComponent({ name: "CommandZoneField" })
            .vm.$emit("update:commander", makeCommanderResult("Queen Marchesa"));
        await flushPromises();
        await confirm(wrapper);

        expect(http.lastCall("/decks/import-list")?.body).toMatchObject({
            commander_id: "oracle-Queen Marchesa",
            command_zone_printings: { "oracle-Queen Marchesa": "printing-cmr-531" },
            command_zone_finishes: { "oracle-Queen Marchesa": "etched" },
            rows: [expect.objectContaining({ oracle_card_id: "oracle-Sol Ring" })]
        });
    });

    it("shows a spinner in the button while the deck is being created", async () => {
        http.hang("/decks/import-list");
        const wrapper = render(makeParseResult([makeDeckListLine()]));

        await confirmButton(wrapper).trigger("click");
        await flushPromises();

        expect(confirmButton(wrapper).find(".loading-spinner").exists()).toBe(true);
        expect(confirmButton(wrapper).attributes("disabled")).toBeDefined();
    });

    it("shows validation errors and stays on the page", async () => {
        http.json("/decks/import-list", { errors: { deck_name: ["Name taken."], "rows.0.zone": ["Bad zone."] } }, 422);
        const wrapper = render(makeParseResult([makeDeckListLine()]));

        await confirm(wrapper);

        expect(wrapper.text()).toContain("Name taken.");
        expect(wrapper.text()).toContain("Bad zone.");
        expect(routerMock.visit).not.toHaveBeenCalled();
    });

    it("says so when the server fails", async () => {
        http.status("/decks/import-list", 500);
        const wrapper = render(makeParseResult([makeDeckListLine()]));

        await confirm(wrapper);

        expect(wrapper.text()).toContain("pages.deck_list_import.review.failed");
    });

    it("goes back to the paste form", async () => {
        const wrapper = render(makeParseResult([makeDeckListLine()]));

        await wrapper.find(".deck-list-review__actions button").trigger("click");

        expect(wrapper.emitted("back")).toHaveLength(1);
    });
});

describe("DeckListReview — suggested commanders", () => {
    const akiri = makeCommanderResult("Akiri", { color_identity: "RW", companion_type: "partner" });
    const ardenn = makeCommanderResult("Ardenn", { color_identity: "W", companion_type: "partner" });
    const wyleth = makeCommanderResult("Wyleth", { color_identity: "RW" });
    const listed = () =>
        makeParseResult(
            [
                makeDeckListLine(makeDeckListCard("Akiri", { default_card_id: "printing-akiri-cmr" }), {
                    finish: "foil"
                }),
                makeDeckListLine(makeDeckListCard("Ardenn")),
                makeDeckListLine(makeDeckListCard("Wyleth")),
                makeDeckListLine(makeDeckListCard("Sol Ring"))
            ],
            {
                rules: commanderRules(),
                commander_suggestions: [
                    { commander: akiri, partner: null },
                    { commander: wyleth, partner: null },
                    { commander: akiri, partner: ardenn }
                ]
            }
        );
    const badges = (wrapper: ReturnType<typeof render>) => wrapper.findAll(".deck-list-review__suggestion");

    it("offers the deck's own commanders as badges while none is picked", () => {
        const wrapper = render(listed());

        expect(wrapper.find(".deck-list-review__suggestions").text()).toContain(
            "pages.deck_list_import.review.suggestions.commander"
        );
        expect(badges(wrapper).map(badge => badge.text())).toEqual(["Akiri", "Wyleth", "Akiri + Ardenn"]);
    });

    it("puts a pair in the command zone, each card taking its copy, printing and finish from its line", async () => {
        http.json("/decks/import-list", { redirect: "/decks/x" });
        const wrapper = render(listed(), "");

        await badges(wrapper)[2].trigger("click");

        const field = wrapper.findComponent({ name: "CommandZoneField" });
        expect([field.props("commander"), field.props("companion")]).toEqual([akiri, ardenn]);
        expect(wrapper.find(".deck-list-review__suggestions").exists()).toBe(false);
        const named = wrapper.emitted("update:deckName") ?? [];
        expect(named[named.length - 1]).toEqual(["Akiri"]);

        await wrapper.setProps({ deckName: "Akiri" });
        await confirm(wrapper);
        expect(http.lastCall("/decks/import-list")?.body).toMatchObject({
            commander_id: "oracle-Akiri",
            companion_id: "oracle-Ardenn",
            command_zone_printings: { "oracle-Akiri": "printing-akiri-cmr", "oracle-Ardenn": "printing-Ardenn" },
            command_zone_finishes: { "oracle-Akiri": "foil" },
            rows: [
                expect.objectContaining({ oracle_card_id: "oracle-Wyleth" }),
                expect.objectContaining({ oracle_card_id: "oracle-Sol Ring" })
            ]
        });
    });

    it("comes back when the commander is cleared, and speaks of an Oathbreaker in Oathbreaker", async () => {
        const wrapper = render(listed());
        await badges(wrapper)[1].trigger("click");
        expect(wrapper.find(".deck-list-review__suggestions").exists()).toBe(false);

        wrapper.findComponent({ name: "CommandZoneField" }).vm.$emit("update:commander", null);
        await flushPromises();
        expect(badges(wrapper)).toHaveLength(3);

        const oathbreaker = render({ ...listed(), rules: commanderRules({ hasSignatureSpell: true }) });
        expect(oathbreaker.find(".deck-list-review__suggestions").text()).toContain(
            "pages.deck_list_import.review.suggestions.oathbreaker"
        );
    });

    it("shows no box when the list named its commander or nothing could lead it", () => {
        expect(
            render({ ...listed(), commander_suggestions: [] })
                .find(".deck-list-review__suggestions")
                .exists()
        ).toBe(false);
        const named = listed();
        named.command_zone.commander = wyleth;
        expect(render(named).find(".deck-list-review__suggestions").exists()).toBe(false);
    });
});
