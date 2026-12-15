import { mount } from "@vue/test-utils";
import { afterEach, describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import StickyNav from "Components/UI/StickyNav.vue";
import ImportHelp from "../ImportHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const column = (header: string, field: string, required: boolean) => ({ header, field, required });
const render = (attachTo?: HTMLElement) =>
    mount(ImportHelp, {
        attachTo,
        props: {
            collectionSources: [
                {
                    source: "cantrip",
                    columns: [column("scryfall id", "scryfall_id", true), column("container id", "container", false)]
                },
                {
                    source: "deckbox",
                    columns: [column("count", "quantity", true), column("printing note", "finish_note", false)]
                }
            ],
            deckSources: [
                { source: "cantrip", columns: [column("role", "role", true)] },
                { source: "archidekt", columns: [column("category", "category_zone", false)] }
            ],
            deckSites: ["Archidekt", "Scryfall"],
            refusedSites: ["Deckstats", "TappedOut"],
            values: {
                condition: ["mint", "poor"],
                language: ["en", "de"],
                finish: ["nonfoil", "foil", "etched"],
                role: ["card", "commander"],
                zone: ["main", "side", "maybe"]
            },
            maxUploadBytes: 2097152,
            maxLines: 500,
            maxChars: 20000
        }
    });
type Wrapper = ReturnType<typeof render>;

/** Each row of a section's columns table: header, required, what it becomes. */
const columnRows = (wrapper: Wrapper, id: string) =>
    wrapper.findAll(`#${id} tbody tr`).map(row => row.findAll("td").map(cell => cell.text()));

afterEach(() => {
    window.location.hash = "";
});

describe("ImportHelp", () => {
    it("scrolls to the section the address names once the page is rendered", () => {
        window.location.hash = "#deck-tables";
        const scrolled: string[] = [];
        const spy = vi.spyOn(Element.prototype, "scrollIntoView").mockImplementation(function (this: Element) {
            scrolled.push(this.id);
        });

        render(document.body);

        expect(scrolled).toEqual(["deck-tables"]);
        spy.mockRestore();
    });

    it("gives each origin a section the import pages can link to, and the contents link every part", () => {
        const wrapper = render();

        for (const id of ["collection-cantrip", "collection-deckbox", "deck-archidekt", "deck-lists", "deck-tables"]) {
            expect(wrapper.find(`#${id}`).exists(), id).toBe(true);
        }
        const anchors = wrapper.findAll("nav a").map(link => link.attributes("href")!.slice(1));
        expect(anchors.length).toBeGreaterThan(0);
        for (const anchor of anchors) expect(wrapper.find(`#${anchor}`).exists(), anchor).toBe(true);
    });

    it("lists the contents in the sticky navigation, named by their headlines", () => {
        const nav = render().findComponent(StickyNav);

        expect(nav.props("label")).toBe("pages.help.import.contents");
        expect(nav.props("items")).toContainEqual({ id: "deck-tables", label: "pages.help.import.toc.deck-tables" });
        expect(nav.findAll("a").map(link => link.attributes("href"))).toContain("#grammar");
    });

    it("lists the columns each import reads, as the server names them", () => {
        const wrapper = render();

        expect(columnRows(wrapper, "collection-deckbox")).toEqual([
            ["count", "pages.help.import.table.yes", "pages.help.import.fields.quantity"],
            ["printing note", "pages.help.import.table.no", "pages.help.import.fields.finish_note"]
        ]);
        expect(columnRows(wrapper, "deck-archidekt")).toEqual([
            ["category", "pages.help.import.table.no", "pages.help.import.fields.category_zone"]
        ]);
    });

    it("names the values a cantrip.me file takes, the deck sites and the limits it was given", () => {
        setTestMessages({
            de: {
                pages: {
                    help: {
                        import: {
                            values: { condition: "Zustand: {values}." },
                            decks: { address: "Von {sites}.", address_refused: "Nicht {sites}." },
                            problems: { limits: "{size} MB, {lines} Zeilen, {chars} Zeichen." }
                        }
                    }
                }
            }
        });
        const text = render().text();

        expect(text).toContain("Zustand: mint, poor.");
        expect(text).toContain("Von Archidekt, Scryfall.");
        expect(text).toContain("Nicht Deckstats, TappedOut.");
        expect(text).toContain("2 MB, 500 Zeilen, 20000 Zeichen.");
    });

    it("says why Moxfield's decks do not load from their address, apart from the sites that answer no server", () => {
        const paragraphs = render()
            .findAll("#deck-address p")
            .map(paragraph => paragraph.text());

        expect(paragraphs).toEqual([
            "pages.help.import.decks.address",
            "pages.help.import.decks.address_moxfield",
            "pages.help.import.decks.address_refused"
        ]);
    });

    it("gives every row of its CSV examples a printing the import finds: a Scryfall ID, or a set and number", () => {
        const wrapper = render();
        /** A CSV line's cells, a quoted cell keeping its commas. */
        const cells = (line: string) => {
            const out = [""];
            let quoted = false;
            for (const char of line) {
                if (char === '"') quoted = !quoted;
                else if (char === "," && !quoted) out.push("");
                else out[out.length - 1] += char;
            }
            return out;
        };

        for (const id of ["collection-cantrip", "deck-cantrip"]) {
            const [header, ...rows] = wrapper.find(`#${id} .code-block`).text().split("\n").map(cells);
            const at = (row: string[], name: string) => row[header.indexOf(name)] ?? "";
            expect(rows.length, id).toBeGreaterThan(1);
            for (const row of rows) {
                expect(row.length, `${id}: ${row.join(",")}`).toBe(header.length);
                const found =
                    at(row, "Scryfall ID") !== "" || (at(row, "Edition") !== "" && at(row, "Collector Number") !== "");
                expect(found, `${id}: ${row.join(",")}`).toBe(true);
            }
        }
    });

    it("shows the hand-made file's values and example under cantrip.me only", () => {
        const wrapper = render();

        expect(wrapper.find("#collection-cantrip .code-block").text()).toContain("Scryfall ID,Count,Name,Edition");
        expect(wrapper.find("#collection-deckbox .code-block").exists()).toBe(false);
    });
});
