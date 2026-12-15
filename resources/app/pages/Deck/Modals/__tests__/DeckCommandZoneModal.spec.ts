import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import CommanderCommandZonePickerModal from "@/pages/Deck/Create/CommanderCommandZonePickerModal.vue";
import OathbreakerCommandZonePickerModal from "@/pages/Deck/Create/OathbreakerCommandZonePickerModal.vue";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import DeckCardFreedCopiesModal from "../DeckCardFreedCopiesModal.vue";
import DeckCommandZoneModal from "../DeckCommandZoneModal.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const ENDPOINT = "/api/decks/d1/commander";
const RELOAD = { only: ["deck", "commanders", "cards", "violations", "tokens", "hasUnclaimedCards", "rulebreaker"] };

const card = (id: string) => ({ id, name: id }) as never;

let http: FetchMock;

/** Messages of the toasts on screen; the toast list is module state, so emptied after reading. */
const toastMessages = (): string[] => {
    const { activeToasts, removeToast } = useToast();
    const messages = activeToasts.value.map(toast => toast.message);
    [...activeToasts.value].forEach(toast => removeToast(toast.id));
    return messages;
};

beforeEach(() => {
    http = installFetchMock();
    setPageProps({ csrfToken: "token" });
});

const render = (format: string) =>
    mount(DeckCommandZoneModal, {
        props: { deckId: "d1", format },
        global: {
            stubs: {
                CommanderCommandZonePickerModal: true,
                OathbreakerCommandZonePickerModal: true,
                DeckCardFreedCopiesModal: true
            }
        }
    });

describe("DeckCommandZoneModal", () => {
    it("opens the format's own picker", () => {
        expect(render("commander").findComponent(CommanderCommandZonePickerModal).exists()).toBe(true);
        expect(render("oathbreaker").findComponent(OathbreakerCommandZonePickerModal).exists()).toBe(true);
        expect(render("oathbreaker").findComponent(CommanderCommandZonePickerModal).exists()).toBe(false);
    });

    it("saves a commander and partner as the new command zone, then reloads what depends on it", async () => {
        http.status(ENDPOINT, 204, "PATCH");
        const wrapper = render("commander");

        wrapper.findComponent(CommanderCommandZonePickerModal).vm.$emit("confirm", card("krenko"), card("partner"));
        await flushPromises();

        expect(http.calls[0]).toMatchObject({
            method: "PATCH",
            body: { commander_id: "krenko", companion_id: "partner" }
        });
        expect(routerMock.reload).toHaveBeenCalledWith(RELOAD);
    });

    it("sends an Oathbreaker's second card as its signature spell", async () => {
        http.status(ENDPOINT, 204, "PATCH");
        const wrapper = render("oathbreaker");

        wrapper.findComponent(OathbreakerCommandZonePickerModal).vm.$emit("confirm", card("chandra"), card("bolt"), null, null);
        await flushPromises();

        expect(http.calls[0].body).toEqual({ commander_id: "chandra", signature_spell_id: "bolt" });
    });

    it("sends a partner Oathbreaker and its own signature spell beside the Oathbreaker's", async () => {
        http.status(ENDPOINT, 204, "PATCH");
        const wrapper = render("oathbreaker");

        wrapper
            .findComponent(OathbreakerCommandZonePickerModal)
            .vm.$emit("confirm", card("will"), card("brainstorm"), card("rowan"), card("bolt"));
        await flushPromises();

        expect(http.calls[0].body).toEqual({
            commander_id: "will",
            signature_spell_id: "brainstorm",
            companion_id: "rowan",
            partner_signature_spell_id: "bolt"
        });
        expect(routerMock.reload).toHaveBeenCalledWith(RELOAD);
    });

    it("sends the printing a flavor name found, for the cards it sends only", async () => {
        http.status(ENDPOINT, 204, "PATCH");
        const loran = { id: "loran", name: "Loran of the Third Path", printing_id: "printing-trc-424" } as never;
        render("commander").findComponent(CommanderCommandZonePickerModal).vm.$emit("confirm", loran, card("partner"));
        await flushPromises();

        expect(http.calls[0].body).toEqual({
            commander_id: "loran",
            companion_id: "partner",
            command_zone_printings: { loran: "printing-trc-424" }
        });

        // A partner's spell goes only beside the partner, and its printing with it.
        http.status(ENDPOINT, 204, "PATCH");
        const bolt = { id: "bolt", name: "Lightning Bolt", printing_id: "printing-bolt" } as never;
        render("oathbreaker")
            .findComponent(OathbreakerCommandZonePickerModal)
            .vm.$emit("confirm", card("chandra"), card("brainstorm"), null, bolt);
        await flushPromises();

        expect(http.calls[1].body).toEqual({ commander_id: "chandra", signature_spell_id: "brainstorm" });
    });

    it("sends a lone commander without a second card", async () => {
        http.status(ENDPOINT, 204, "PATCH");
        const wrapper = render("commander");

        wrapper.findComponent(CommanderCommandZonePickerModal).vm.$emit("confirm", card("krenko"), null);
        await flushPromises();

        expect(http.calls[0].body).toEqual({ commander_id: "krenko" });
    });

    it("reloads nothing, and says why, when the server refuses", async () => {
        http.json(ENDPOINT, { message: "Krenko cannot be your commander.", errors: {} }, 422, "PATCH");
        const wrapper = render("commander");

        wrapper.findComponent(CommanderCommandZonePickerModal).vm.$emit("confirm", card("krenko"), null);
        await flushPromises();

        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["Krenko cannot be your commander."]);
        expect(wrapper.emitted("close")).toHaveLength(1);
    });

    it("says so when no answer arrives", async () => {
        http.reject(ENDPOINT);
        const wrapper = render("commander");

        wrapper.findComponent(CommanderCommandZonePickerModal).vm.$emit("confirm", card("krenko"), null);
        await flushPromises();

        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["toast.request.failed"]);
        expect(wrapper.emitted("close")).toHaveLength(1);
    });

    it("closes with its picker", () => {
        const wrapper = render("commander");

        wrapper.findComponent(CommanderCommandZonePickerModal).vm.$emit("close");

        expect(wrapper.emitted("close")).toHaveLength(1);
    });
});

describe("DeckCommandZoneModal — copies of a card that leaves", () => {
    const FREED = { reason: "freed_copies_need_a_place", count: 1, container_id: "deckbox", name: "Krenko" };
    /** 409 until the request names a place, then 204. */
    const askUntilPlaced = () =>
        http.on(ENDPOINT, call =>
            (call.body as { move_to?: string }).move_to === undefined
                ? Response.json(FREED, { status: 409 })
                : new Response(null, { status: 204 })
        );
    const confirm = async (wrapper: ReturnType<typeof render>) => {
        const picker = wrapper.findComponent(CommanderCommandZonePickerModal);
        picker.vm.$emit("confirm", card("tymna"), null);
        picker.vm.$emit("close");
        await flushPromises();
    };

    it("stays open after the picker closes, to ask where the cards go", async () => {
        askUntilPlaced();
        const wrapper = render("commander");

        await confirm(wrapper);

        expect(wrapper.emitted("close")).toBeUndefined();
        expect(wrapper.findComponent(CommanderCommandZonePickerModal).exists()).toBe(false);
        expect(wrapper.findComponent(DeckCardFreedCopiesModal).props()).toEqual({
            name: "Krenko",
            count: 1,
            deckboxId: "deckbox"
        });
    });

    it("sends the change again with the place, then reloads and closes", async () => {
        askUntilPlaced();
        const wrapper = render("commander");
        await confirm(wrapper);

        wrapper.findComponent(DeckCardFreedCopiesModal).vm.$emit("place", "binder");
        await flushPromises();

        expect(http.calls.map(call => call.body)).toEqual([
            { commander_id: "tymna" },
            { commander_id: "tymna", move_to: "binder" }
        ]);
        expect(routerMock.reload).toHaveBeenCalledWith(RELOAD);
        expect(wrapper.emitted("close")).toHaveLength(1);
    });

    it("changes nothing when the question is cancelled", async () => {
        askUntilPlaced();
        const wrapper = render("commander");
        await confirm(wrapper);

        wrapper.findComponent(DeckCardFreedCopiesModal).vm.$emit("close");
        await flushPromises();

        expect(http.calls).toHaveLength(1);
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(wrapper.emitted("close")).toHaveLength(1);
    });
});
