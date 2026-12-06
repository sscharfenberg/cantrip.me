import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeCommanderResult } from "@/test/factories/deckList.ts";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import type { CommanderResult } from "Components/Deck/ShowCommanderOverview.vue";
import OathbreakerCommandZonePickerModal from "../OathbreakerCommandZonePickerModal.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const will = makeCommanderResult("Will Kenrith", {
    color_identity: "U",
    companion_type: "partner_with",
    partner_with_name: "Rowan Kenrith"
});
const rowan = makeCommanderResult("Rowan Kenrith", {
    color_identity: "R",
    companion_type: "partner_with",
    partner_with_name: "Will Kenrith"
});
const chandra = makeCommanderResult("Chandra, Torch of Defiance");
const brainstorm = makeCommanderResult("Brainstorm", { color_identity: "U" });
const bolt = makeCommanderResult("Lightning Bolt");

let http: FetchMock;

/** The search endpoint: planeswalkers by name, the partner step by `partner_of`, spells by colour. */
const serve = (walkers: CommanderResult[], partners: CommanderResult[]) =>
    http.on("/api/oathbreaker", call => {
        const query = new URL(call.url, "https://cantrip.test").searchParams;
        if (query.get("type") === "planeswalker") {
            return Response.json(query.has("partner_of") ? partners : walkers);
        }
        return Response.json([brainstorm, bolt].filter(spell => query.get("ci")?.includes(spell.color_identity ?? "")));
    });

beforeEach(() => {
    vi.useFakeTimers();
    http = installFetchMock();
});

afterEach(() => {
    vi.useRealTimers();
});

const render = () => mount(OathbreakerCommandZonePickerModal, { props: { format: "oathbreaker" }, attachTo: document.body });

/** Type into a search input of the (teleported) modal and let the debounced search answer. */
const search = async (inputId: string, text: string) => {
    const input = document.getElementById(inputId) as HTMLInputElement;
    input.value = text;
    input.dispatchEvent(new Event("input"));
    await vi.advanceTimersByTimeAsync(750);
    await flushPromises();
};

/** Click the listed card of that name. */
const pick = async (name: string) => {
    const button = [...document.querySelectorAll<HTMLButtonElement>("button.commander-picker__commander")].find(
        element => element.textContent?.includes(name)
    );
    if (!button) throw new Error(`${name} is not listed`);
    button.click();
    await flushPromises();
};

const confirmButton = () => document.querySelector<HTMLButtonElement>(".btn-primary")!;

/** The query of a search. */
const queryOf = (url: string) => Object.fromEntries(new URL(url, "https://cantrip.test").searchParams);
/** The query of each search sent so far. */
const queries = () => http.calls.map(call => queryOf(call.url));
/** The query of the latest search. */
const lastQuery = () => queryOf(http.lastCall()!.url);

describe("OathbreakerCommandZonePickerModal — partner Oathbreakers", () => {
    it("lists the partners, then asks a spell for each Oathbreaker inside its own colours", async () => {
        serve([will], [rowan]);
        const wrapper = render();

        await search("oathbreaker_pw", "will");
        await pick("Will Kenrith");
        expect(lastQuery()).toMatchObject({ type: "planeswalker", partner_of: will.id, exclude: will.id });
        expect(lastQuery()).not.toHaveProperty("q");

        await search("oathbreaker_spell", "storm");
        expect(lastQuery()).toMatchObject({ type: "spell", ci: "U", exclude: will.id });
        await pick("Brainstorm");
        await pick("Rowan Kenrith");
        expect(confirmButton().disabled).toBe(true);
        expect(document.body.textContent).toContain("components.oathbreaker_picker.search_partner_spell");

        await search("oathbreaker_partner_spell", "bolt");
        expect(lastQuery()).toMatchObject({ type: "spell", ci: "R", exclude: rowan.id });
        await pick("Lightning Bolt");
        confirmButton().click();

        expect(wrapper.emitted("confirm")).toEqual([[will, brainstorm, rowan, bolt]]);
    });

    it("lets the partner go again, its spell with it — a partner picked again starts without one", async () => {
        serve([will], [rowan]);
        const wrapper = render();
        await search("oathbreaker_pw", "will");
        await pick("Will Kenrith");
        await search("oathbreaker_spell", "storm");
        await pick("Brainstorm");
        await pick("Rowan Kenrith");
        await search("oathbreaker_partner_spell", "bolt");
        await pick("Lightning Bolt");

        const change = [...document.querySelectorAll<HTMLButtonElement>("button.btn-default")].find(button =>
            button.textContent?.includes("components.oathbreaker_picker.change_partner")
        )!;
        change.click();
        await flushPromises();
        expect(document.getElementById("oathbreaker_partner_spell")).toBeNull();
        confirmButton().click();

        expect(wrapper.emitted("confirm")).toEqual([[will, brainstorm, null, null]]);

        await pick("Rowan Kenrith");
        expect(document.getElementById("oathbreaker_partner_spell")).not.toBeNull();
        expect(confirmButton().disabled).toBe(true);
    });

    it("never offers the spell the other Oathbreaker took", async () => {
        const ghostfire = makeCommanderResult("Ghostfire", { color_identity: "" });
        http.on("/api/oathbreaker", call => {
            const query = new URL(call.url, "https://cantrip.test").searchParams;
            if (query.get("type") === "planeswalker") return Response.json(query.has("partner_of") ? [rowan] : [will]);
            return Response.json([ghostfire, brainstorm, bolt]);
        });
        render();
        await search("oathbreaker_pw", "will");
        await pick("Will Kenrith");
        await search("oathbreaker_spell", "fire");
        await pick("Ghostfire");
        await pick("Rowan Kenrith");

        await search("oathbreaker_partner_spell", "fire");

        const listed = [...document.querySelectorAll("button.commander-picker__commander")].map(b => b.textContent);
        expect(listed.some(text => text?.includes("Ghostfire"))).toBe(false);
        expect(listed.some(text => text?.includes("Lightning Bolt"))).toBe(true);
    });

    it("drops the partners of an Oathbreaker replaced while they were loading", async () => {
        const tamiyo = makeCommanderResult("Tamiyo, Seasoned Scholar", { color_identity: "U", companion_type: "partner" });
        const kasmina = makeCommanderResult("Kasmina, Enigma Sage", { color_identity: "U", companion_type: "partner" });
        let answerWill: (response: Response) => void = () => {};
        http.on("/api/oathbreaker", call => {
            const query = new URL(call.url, "https://cantrip.test").searchParams;
            if (query.get("partner_of") === will.id) return new Promise<Response>(resolve => (answerWill = resolve));
            if (query.get("partner_of") === tamiyo.id) return Response.json([kasmina]);
            return Response.json([will, tamiyo]);
        });
        render();
        await search("oathbreaker_pw", "planeswalker");
        await pick("Will Kenrith");
        const change = [...document.querySelectorAll<HTMLButtonElement>("button.btn-default")].find(button =>
            button.textContent?.includes("components.oathbreaker_picker.change_planeswalker")
        )!;
        change.click();
        await flushPromises();
        await search("oathbreaker_pw", "planeswalker");
        await pick("Tamiyo, Seasoned Scholar");

        answerWill(Response.json([rowan]));
        await flushPromises();

        const listed = [...document.querySelectorAll("button.commander-picker__commander")].map(b => b.textContent);
        expect(listed.some(text => text?.includes("Kasmina"))).toBe(true);
        expect(listed.some(text => text?.includes("Rowan Kenrith"))).toBe(false);
    });

    it("offers no partner step to a planeswalker without a partner ability", async () => {
        serve([chandra], [rowan]);
        const wrapper = render();

        await search("oathbreaker_pw", "chandra");
        await pick("Chandra, Torch of Defiance");
        await search("oathbreaker_spell", "bolt");
        await pick("Lightning Bolt");

        expect(queries().some(query => "partner_of" in query)).toBe(false);
        expect(document.body.textContent).not.toContain("components.oathbreaker_picker.partner_select");
        expect(document.body.textContent).not.toContain("components.oathbreaker_picker.no_partners");
        confirmButton().click();
        expect(wrapper.emitted("confirm")).toEqual([[chandra, bolt, null, null]]);
    });

    it("says so when no planeswalker can be the partner", async () => {
        serve([will], []);
        render();

        await search("oathbreaker_pw", "will");
        await pick("Will Kenrith");

        expect(document.body.textContent).toContain("components.oathbreaker_picker.no_partners");
    });
});
