import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeCommanderResult, makeParseResult } from "@/test/factories/deckList.ts";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import { setTestMessages } from "@/test/i18n.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import FileUpload from "Components/Form/FileUpload/FileUpload.vue";
import MonoSelect from "Components/Form/Select/MonoSelect.vue";
import ProgressSteps from "Components/UI/ProgressSteps.vue";
import DeckListReview from "../DeckListReview.vue";
import FileImportPage from "../FileImportPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

let http: FetchMock;

beforeEach(() => {
    setPageProps({ csrfToken: "csrf" });
    http = installFetchMock();
});

afterEach(() => {
    vi.useRealTimers();
});

const render = () =>
    mount(FileImportPage, {
        props: {
            maxUploadBytes: 2097152,
            allowedTypes: [".csv", ".txt"],
            sources: ["cantrip", "archidekt"],
            formats: ["commander", "legacy", "oathbreaker"],
            nameMax: 64,
            deckSites: ["Archidekt", "Deckbox", "Scryfall"]
        },
        global: { stubs: { FileUpload: true, MonoSelect: true, DeckListReview: true } }
    });
type Wrapper = ReturnType<typeof render>;
type Answer = {
    filename: string;
    kind: "csv" | "list";
    source: string | null;
    format: string | null;
    app?: string | null;
    hint?: string | null;
    site?: string | null;
    name?: string | null;
};

const uploaded = async (wrapper: Wrapper, answer: Answer) => {
    const upload = wrapper.findComponent(FileUpload);
    upload.vm.$emit("update:progress", 100);
    upload.vm.$emit("update:phase", "analysed");
    upload.vm.$emit("success", answer);
    await flushPromises();
};

const sourceSelect = (wrapper: Wrapper) => wrapper.findAllComponents(MonoSelect)[0];
const formatSelect = (wrapper: Wrapper) => wrapper.findAllComponents(MonoSelect)[1];
const steps = (wrapper: Wrapper) => wrapper.findComponent(ProgressSteps).props("steps");
const submitButton = (wrapper: Wrapper) => wrapper.find("button[type=submit]");
const submit = async (wrapper: Wrapper) => {
    await wrapper.find("form").trigger("submit");
    await flushPromises();
};

describe("Deck FileImportPage — the file first", () => {
    it("shows only the drop zone, and a way to paste a list instead", () => {
        const wrapper = render();

        expect(wrapper.findComponent(FileUpload).props("action")).toBe("/decks/import/upload");
        expect(wrapper.findAllComponents(MonoSelect)).toHaveLength(0);
        expect(wrapper.find("#deck_name").exists()).toBe(false);
        const paste = wrapper.find('a[href="/decks/import-list"]');
        expect(paste.classes()).toContain("btn-default");
        expect(paste.find("use").attributes("xlink:href")).toBe("#copy");
    });

    it("picks the recognised source and the format the file suggests", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", kind: "csv", source: "archidekt", format: "commander" });

        expect(sourceSelect(wrapper).props("selected")).toBe("archidekt");
        expect(formatSelect(wrapper).props("selected")).toBe("commander");
        expect(steps(wrapper)[1].detail).toBe("pages.deck_import.steps.detected_with_format");
        expect(submitButton(wrapper).text()).toContain("pages.deck_import.submit");
    });

    it("offers a deck list as a source of its own and checks it instead of importing", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: null });

        expect(
            sourceSelect(wrapper)
                .props("options")
                .map((o: { value: string }) => o.value)
        ).toEqual(["cantrip", "archidekt", "list"]);
        expect(sourceSelect(wrapper).props("selected")).toBe("list");
        expect(steps(wrapper)[1].detail).toBe("pages.deck_import.steps.detected");
        expect(steps(wrapper)[2].label).toBe("pages.deck_import.steps.check");
        expect(submitButton(wrapper).text()).toContain("pages.deck_import.check");
    });

    it("names the app whose deck table was read as a list, and passes on its hint", async () => {
        setTestMessages({
            de: {
                pages: {
                    deck_import: {
                        apps: { deckbox: "Deckbox-Export (als Deckliste gelesen)" },
                        steps: { detected: "Erkannt: {source}." },
                        hints: { deckbox_scryfall_id: "Mit Scryfall ID exportieren." }
                    }
                }
            }
        });
        const wrapper = render();

        await uploaded(wrapper, {
            filename: "f.csv",
            kind: "list",
            source: null,
            format: null,
            app: "deckbox",
            hint: "deckbox_scryfall_id"
        });

        expect(sourceSelect(wrapper).props("selected")).toBe("list");
        expect(steps(wrapper)[1].detail).toBe("Erkannt: Deckbox-Export (als Deckliste gelesen).");
        expect(wrapper.text()).toContain("Mit Scryfall ID exportieren.");

        sourceSelect(wrapper).vm.$emit("change", "archidekt");
        await flushPromises();
        expect(wrapper.text()).not.toContain("Mit Scryfall ID exportieren.");
    });

    it("shows no hint for a list that brings none", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: null });

        expect(wrapper.text()).not.toContain("pages.deck_import.hints");
    });

    it("needs a format before it goes on", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", kind: "csv", source: "cantrip", format: null });
        expect(submitButton(wrapper).attributes("disabled")).toBeDefined();

        formatSelect(wrapper).vm.$emit("change", "legacy");
        await flushPromises();
        expect(submitButton(wrapper).attributes("disabled")).toBeUndefined();
    });

    it("asks for the source of a table it did not recognise", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", kind: "csv", source: null, format: null });

        expect(sourceSelect(wrapper).props("selected")).toBe("");
        expect(steps(wrapper)[1].detail).toBe("pages.deck_import.steps.not_detected");
        expect(wrapper.text()).toContain("pages.deck_import.source_missing");
    });
});

describe("Deck FileImportPage — a deck CSV", () => {
    it("imports it into a new deck, shows it done, then opens the report", async () => {
        vi.useFakeTimers();
        http.json("/decks/import", { redirect: "/decks/import/report" });
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "csv", source: "cantrip", format: "commander" });
        await wrapper.find("#deck_name").setValue("  Atraxa  ");

        await submit(wrapper);

        expect(http.lastCall("/decks/import")?.body).toEqual({
            source: "cantrip",
            format: "commander",
            deck_name: "Atraxa",
            filename: "f.csv"
        });
        expect(steps(wrapper)[2]).toMatchObject({ state: "done", detail: "pages.deck_import.steps.done" });
        vi.advanceTimersByTime(800);
        expect(routerMock.visit).toHaveBeenCalledWith("/decks/import/report");
    });

    it("shows a refusal on the step and keeps the form for another try", async () => {
        http.json("/decks/import", { errors: { filename: ["The file misses the columns role."] } }, 422);
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "csv", source: "archidekt", format: "legacy" });

        await submit(wrapper);

        expect(steps(wrapper)[2]).toMatchObject({ state: "failed", detail: "The file misses the columns role." });
        expect(submitButton(wrapper).attributes("disabled")).toBeUndefined();
    });
});

describe("Deck FileImportPage — a deck list file", () => {
    const listWithCommander = () =>
        makeParseResult([], {
            command_zone: {
                commander: makeCommanderResult("Krenko, Mob Boss"),
                partner: null,
                signature_spell: null,
                partner_signature_spell: null,
                printings: {},
                finishes: {}
            }
        });

    it("checks the uploaded list and shows its review, named after the commander", async () => {
        http.json("/api/decks/import-list/parse", listWithCommander());
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: "commander" });

        await submit(wrapper);

        expect(http.lastCall("/api/decks/import-list/parse")?.body).toEqual({ format: "commander", filename: "f.csv" });
        expect(http.callsTo("/decks/import")).toHaveLength(0);
        const review = wrapper.findComponent(DeckListReview);
        expect(review.props("format")).toBe("commander");
        expect(review.props("deckName")).toBe("Krenko, Mob Boss");
        expect(wrapper.find("form").attributes("style")).toContain("display: none");
    });

    it("goes back from the review to the form, its drop zone still holding the file", async () => {
        http.json("/api/decks/import-list/parse", listWithCommander());
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: "commander" });
        await submit(wrapper);

        const dropZone = wrapper.findComponent(FileUpload).vm;

        wrapper.findComponent(DeckListReview).vm.$emit("back");
        await flushPromises();

        expect(wrapper.findComponent(DeckListReview).exists()).toBe(false);
        expect(wrapper.find("form").attributes("style") ?? "").not.toContain("display: none");
        expect(wrapper.findComponent(FileUpload).vm).toBe(dropZone);
        expect(sourceSelect(wrapper).props("selected")).toBe("list");
        expect(submitButton(wrapper).attributes("disabled")).toBeUndefined();
    });

    it("shows why the list could not be checked", async () => {
        http.json(
            "/api/decks/import-list/parse",
            { errors: { filename: ["The deck list must not have more than 500 lines."] } },
            422
        );
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: "legacy" });

        await submit(wrapper);

        expect(steps(wrapper)[2]).toMatchObject({
            state: "failed",
            detail: "The deck list must not have more than 500 lines."
        });
        expect(wrapper.findComponent(DeckListReview).exists()).toBe(false);
    });

    it("reports a failed check without errors in words of its own", async () => {
        http.status("/api/decks/import-list/parse", 500);
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: "legacy" });

        await submit(wrapper);

        expect(steps(wrapper)[2]).toMatchObject({ state: "failed", detail: "pages.deck_list_import.paste.failed" });
    });
});

describe("Deck FileImportPage — a deck's address instead of a file", () => {
    const loadButton = (wrapper: Wrapper) => wrapper.findAll("button").find(b => b.text().includes("address.load"))!;
    const load = async (wrapper: Wrapper, address: string) => {
        await wrapper.find("#deck_address").setValue(address);
        await loadButton(wrapper).trigger("click");
        await flushPromises();
    };
    const archidekt = {
        filename: "a.csv",
        kind: "list" as const,
        source: null,
        format: "commander",
        app: null,
        hint: null,
        site: "archidekt",
        name: "Shrines!!!"
    };

    it("names the sites it loads from, as alternatives", () => {
        setTestMessages({
            de: { pages: { deck_import: { address: { or: "oder", sites: "Ein Deck auf {sites}." } } } }
        });

        expect(render().find(".address-sites").text()).toBe("Ein Deck auf Archidekt, Deckbox oder Scryfall.");
    });

    it("loads the deck like an upload: the site, its format and its name follow", async () => {
        setTestMessages({
            de: {
                pages: {
                    deck_import: {
                        sites: { archidekt: "Archidekt-Deck" },
                        steps: { detected_with_format: "{source}, {format}" }
                    }
                },
                enums: { card_formats: { commander: "Commander" } }
            }
        });
        http.json("/decks/import/address", archidekt);
        const wrapper = render();

        expect(loadButton(wrapper).attributes("disabled")).toBeDefined();
        await load(wrapper, "  https://archidekt.com/decks/10355212/shrines  ");

        expect(http.lastCall("/decks/import/address")?.body).toEqual({
            address: "https://archidekt.com/decks/10355212/shrines"
        });
        expect(sourceSelect(wrapper).props("selected")).toBe("list");
        expect(formatSelect(wrapper).props("selected")).toBe("commander");
        expect((wrapper.find("#deck_name").element as HTMLInputElement).value).toBe("Shrines!!!");
        expect(steps(wrapper)[0]).toMatchObject({ label: "pages.deck_import.steps.load", state: "done" });
        expect(steps(wrapper)[1]).toMatchObject({
            label: "pages.deck_import.steps.read",
            state: "done",
            detail: "Archidekt-Deck, Commander"
        });
    });

    it("goes on to the list's check with the loaded deck", async () => {
        http.json("/decks/import/address", archidekt);
        http.json("/api/decks/import-list/parse", makeParseResult([]));
        const wrapper = render();
        await load(wrapper, "archidekt.com/decks/10355212");

        await submit(wrapper);

        expect(http.lastCall("/api/decks/import-list/parse")?.body).toEqual({ format: "commander", filename: "a.csv" });
    });

    it("keeps a deck name the user typed", async () => {
        http.json("/decks/import/address", archidekt);
        const wrapper = render();
        await load(wrapper, "archidekt.com/decks/1");
        await wrapper.find("#deck_name").setValue("Mine");

        await load(wrapper, "archidekt.com/decks/2");

        expect((wrapper.find("#deck_name").element as HTMLInputElement).value).toBe("Mine");
    });

    it("replaces the name it filled in with the next deck's, or clears it for a file", async () => {
        const nameField = (wrapper: Wrapper) => wrapper.find("#deck_name").element as HTMLInputElement;
        http.json("/decks/import/address", archidekt);
        const wrapper = render();
        await load(wrapper, "archidekt.com/decks/1");
        expect(nameField(wrapper).value).toBe("Shrines!!!");

        http.json("/decks/import/address", { ...archidekt, site: "mtggoldfish", name: null });
        await load(wrapper, "mtggoldfish.com/deck/2");
        expect(nameField(wrapper).value).toBe("");

        http.json("/decks/import/address", archidekt);
        await load(wrapper, "archidekt.com/decks/1");
        wrapper.findComponent(FileUpload).vm.$emit("update:phase", "uploading");
        await flushPromises();
        await uploaded(wrapper, { filename: "f.csv", kind: "list", source: null, format: "commander" });
        expect(nameField(wrapper).value).toBe("");
    });

    it("says why an address is refused, on the field and in the steps", async () => {
        http.json(
            "/decks/import/address",
            {
                errors: {
                    address: ["Moxfield does not let sites with a deck builder, such as cantrip.me, load its decks."]
                }
            },
            422
        );
        const wrapper = render();

        await load(wrapper, "https://moxfield.com/decks/abc");

        expect(steps(wrapper)[0]).toMatchObject({
            state: "failed",
            detail: "Moxfield does not let sites with a deck builder, such as cantrip.me, load its decks."
        });
        expect(wrapper.text()).toContain(
            "Moxfield does not let sites with a deck builder, such as cantrip.me, load its decks."
        );
        expect(wrapper.findAllComponents(MonoSelect)).toHaveLength(0);
    });

    it("drops a file picked before, and gives way to a file picked after", async () => {
        http.json("/decks/import/address", archidekt);
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", kind: "csv", source: "archidekt", format: "legacy" });
        const before = wrapper.findComponent(FileUpload).vm;

        await load(wrapper, "archidekt.com/decks/1");

        expect(wrapper.findComponent(FileUpload).vm).not.toBe(before);
        expect(steps(wrapper)[0].label).toBe("pages.deck_import.steps.load");

        wrapper.findComponent(FileUpload).vm.$emit("update:phase", "uploading");
        await flushPromises();

        expect(steps(wrapper)[0].label).toBe("pages.deck_import.steps.upload");
        expect(wrapper.findAllComponents(MonoSelect)).toHaveLength(0);
    });
});

describe("Deck FileImportPage — the import help", () => {
    const helpLink = (wrapper: Wrapper) => wrapper.find('a[href^="/help/import"]').attributes("href");

    it("links the help page's section about where the deck comes from", async () => {
        const wrapper = render();
        expect(helpLink(wrapper)).toBe("/help/import#deck-files");
        expect(wrapper.find('a[href^="/help/import"]').attributes("target")).toBe("_blank");
        expect(wrapper.find('a[href^="/help/import"]').classes()).toContain("btn-default");

        await uploaded(wrapper, { filename: "a.csv", kind: "csv", source: "archidekt", format: null });
        expect(helpLink(wrapper)).toBe("/help/import#deck-archidekt");

        await uploaded(wrapper, { filename: "b.csv", kind: "list", source: null, format: null, app: "deckbox" });
        expect(helpLink(wrapper)).toBe("/help/import#deck-tables");

        await uploaded(wrapper, { filename: "c.txt", kind: "list", source: null, format: null });
        expect(helpLink(wrapper)).toBe("/help/import#deck-lists");

        http.json("/decks/import/address", {
            filename: "d",
            kind: "list",
            source: null,
            format: null,
            site: "scryfall"
        });
        await wrapper.find("#deck_address").setValue("https://scryfall.com/@a/decks/1");
        await wrapper
            .findAll("button")
            .find(b => b.text().includes("address.load"))!
            .trigger("click");
        await flushPromises();
        expect(helpLink(wrapper)).toBe("/help/import#deck-address");
    });
});
