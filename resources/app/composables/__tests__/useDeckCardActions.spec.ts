import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { nextTick, ref } from "vue";
import { makeDeckCard } from "@/test/factories/deckCard.ts";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import { createTestI18n, setTestMessages } from "@/test/i18n.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { withSetup } from "@/test/withSetup.ts";
import type { DeckCardRow } from "Types/deckPage.ts";
import type { DeckPrinting } from "Types/defaultCardImage.ts";
import type { DeckCardActionParams } from "../useDeckCardActions.ts";
import { useDeckCardActions } from "../useDeckCardActions.ts";
import { useToast } from "../useToast.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const DECK_ID = "deck-1";
const CARD_ID = "card-1";
const ORACLE_ID = "oracle-1";
const QUANTITY_URL = `/api/decks/${DECK_ID}/cards/${CARD_ID}/quantity`;
const CARD_URL = `/api/decks/${DECK_ID}/cards/${CARD_ID}`;
const MOVE_ZONE_URL = `/api/decks/${DECK_ID}/cards/${CARD_ID}/move-zone`;
const PRINTING_URL = `/api/decks/${DECK_ID}/cards/${CARD_ID}/printing`;

/** The props the reload after a mutation asks the server to refresh. */
const RELOADED_PROPS = { only: ["deck", "cards", "violations", "tokens", "hasUnclaimedCards"] };

let http: FetchMock;
let closePopover: Mock<() => void>;

const deckCard = (overrides: Partial<DeckCardRow> = {}): DeckCardRow =>
    makeDeckCard({ id: CARD_ID, oracle_card_id: ORACLE_ID, quantity: 1, ...overrides });

/** Messages of the toasts currently on screen. */
const toastMessages = (): string[] => useToast().activeToasts.value.map(toast => toast.message);

/**
 * Wire the composable up against a live `page.props.cards` array — the
 * composable mutates that array in place to patch the DOM without a reload, so
 * the array itself is part of the contract.
 */
const setup = (
    options: {
        cards?: DeckCardRow[];
        quantity?: number;
        params?: Partial<DeckCardActionParams>;
    } = {}
) => {
    const cards = options.cards ?? [deckCard({ quantity: options.quantity ?? 1 })];
    setPageProps({ csrfToken: "csrf-token", cards });

    const quantity = ref(options.quantity ?? cards.find(c => c.id === CARD_ID)?.quantity ?? 1);
    const [actions] = withSetup(
        () =>
            useDeckCardActions(
                {
                    deckId: DECK_ID,
                    cardId: CARD_ID,
                    oracleCardId: ORACLE_ID,
                    quantity: () => quantity.value,
                    cards: () => cards,
                    isBasicLand: false,
                    isUnlimited: false,
                    copyLimit: null,
                    maxCopies: 4,
                    isSingleton: false,
                    ...options.params
                },
                closePopover
            ),
        [createTestI18n()]
    );

    return { actions, cards, quantity };
};

/** Advance past the 500ms debounce and let the fetch chain settle. */
const flush = () => vi.advanceTimersByTimeAsync(500);

beforeEach(() => {
    vi.useFakeTimers();
    closePopover = vi.fn<() => void>();
    http = installFetchMock();
    http.json(QUANTITY_URL, { quantity: 2 });

    // Toast state is a module-level singleton, so it survives between tests.
    const { activeToasts, removeToast } = useToast();
    for (const toast of [...activeToasts.value]) {
        removeToast(toast.id);
    }
});

afterEach(() => {
    vi.useRealTimers();
});

describe("useDeckCardActions — canIncrement", () => {
    it("allows another copy below the format's limit", () => {
        expect(setup({ quantity: 3 }).actions.canIncrement.value).toBe(true);
    });

    it("stops at the limit", () => {
        expect(setup({ quantity: 4 }).actions.canIncrement.value).toBe(false);
    });

    it("counts sibling rows of the same oracle card, so split printings share the limit", () => {
        // Two rows, one oracle card, different printings: three plus two is
        // already over a four-copy limit.
        const cards = [
            deckCard({ quantity: 3 }),
            makeDeckCard({ id: "card-2", oracle_card_id: ORACLE_ID, quantity: 2 })
        ];

        expect(setup({ cards, quantity: 3 }).actions.canIncrement.value).toBe(false);
    });

    it("ignores rows of a different oracle card", () => {
        const cards = [
            deckCard({ quantity: 3 }),
            makeDeckCard({ id: "card-2", oracle_card_id: "oracle-2", quantity: 4 })
        ];

        expect(setup({ cards, quantity: 3 }).actions.canIncrement.value).toBe(true);
    });

    it("leaves maybeboard rows out of the count", () => {
        // Three in the deck and four considered: the maybeboard is no part of
        // the deck, so a fourth copy still fits.
        const cards = [
            deckCard({ quantity: 3 }),
            makeDeckCard({ id: "card-2", oracle_card_id: ORACLE_ID, quantity: 4, zone: "maybe" })
        ];

        expect(setup({ cards, quantity: 3 }).actions.canIncrement.value).toBe(true);
    });

    it("never limits a maybeboard row, singleton or not", () => {
        const cards = [
            deckCard({ quantity: 5, zone: "maybe" }),
            makeDeckCard({ id: "card-2", oracle_card_id: ORACLE_ID, quantity: 1 })
        ];

        expect(setup({ cards, quantity: 5, params: { isSingleton: true } }).actions.canIncrement.value).toBe(true);
    });

    it("never limits a basic land", () => {
        expect(setup({ quantity: 40, params: { isBasicLand: true } }).actions.canIncrement.value).toBe(true);
    });

    it("never limits a card that says a deck may have any number", () => {
        // Rat Colony, Persistent Petitioners, Dragon's Approach…
        expect(setup({ quantity: 40, params: { isUnlimited: true } }).actions.canIncrement.value).toBe(true);
    });

    it("always refuses a second copy in a singleton format", () => {
        expect(setup({ quantity: 1, params: { isSingleton: true } }).actions.canIncrement.value).toBe(false);
    });

    it("holds a card naming its own limit to that limit, singleton or not", () => {
        // Seven Dwarves: "A deck can have up to seven cards named Seven Dwarves."
        expect(setup({ quantity: 6, params: { isSingleton: true, copyLimit: 7 } }).actions.canIncrement.value).toBe(
            true
        );
        expect(setup({ quantity: 7, params: { isSingleton: true, copyLimit: 7 } }).actions.canIncrement.value).toBe(
            false
        );
        expect(setup({ quantity: 5, params: { copyLimit: 7 } }).actions.canIncrement.value).toBe(true);
    });

    it("exempts basics and unlimited cards from singleton too", () => {
        const basic = setup({ quantity: 20, params: { isSingleton: true, isBasicLand: true } });
        const unlimited = setup({ quantity: 20, params: { isSingleton: true, isUnlimited: true } });

        expect(basic.actions.canIncrement.value).toBe(true);
        expect(unlimited.actions.canIncrement.value).toBe(true);
    });

    it("accounts for clicks that have not been sent yet", async () => {
        // Rapid clicking must disable the button at the limit, not four
        // requests later.
        const { actions } = setup({ quantity: 2 });

        actions.increment();
        expect(actions.canIncrement.value).toBe(true);

        actions.increment();
        expect(actions.canIncrement.value).toBe(false);
    });

    it("re-syncs when the server sends a fresh quantity", async () => {
        const { actions, quantity } = setup({ quantity: 4 });
        expect(actions.canIncrement.value).toBe(false);

        quantity.value = 1;
        await nextTick();

        expect(actions.canIncrement.value).toBe(true);
    });
});

describe("useDeckCardActions — no deck-size ceiling", () => {
    /**
     * Building past the format's maximum and cutting down is allowed, so "+"
     * on a basic land in a 100-card singleton deck keeps going, and every
     * click reaches the server. It used to disable at the hundredth card.
     */
    it("keeps a basic land going past a Commander deck's hundred cards", async () => {
        const { actions } = setup({ quantity: 99, params: { isBasicLand: true, isSingleton: true } });

        for (let i = 0; i < 5; i++) {
            actions.increment();
        }
        expect(actions.canIncrement.value).toBe(true);

        await flush();
        expect(http.lastCall(QUANTITY_URL)?.body).toEqual({ delta: 5 });
    });
});

describe("useDeckCardActions — refusal toast", () => {
    it("shows the message as-is, with nothing left to interpolate", async () => {
        http.json(QUANTITY_URL, { reason: "exceeds_max_copies" }, 422);
        const { actions } = setup();
        // After `setup` — it builds the i18n instance these messages land on.
        setTestMessages({
            de: { pages: { deck: { add_refused: { exceeds_max_copies: "Schon 4 Exemplare" } } } }
        });

        actions.increment();
        await flush();

        expect(toastMessages()).toEqual(["Schon 4 Exemplare"]);
    });

    it("names the rule the server refused on", async () => {
        http.json(QUANTITY_URL, { reason: "violates_singleton" }, 422);
        const { actions } = setup();

        actions.increment();
        await flush();

        expect(toastMessages()).toEqual(["pages.deck.add_refused.violates_singleton"]);
    });

    it("falls back to a generic message for a reason it does not know", async () => {
        http.json(QUANTITY_URL, { reason: "something_new" }, 422);
        const { actions } = setup();

        actions.increment();
        await flush();

        expect(toastMessages()).toEqual(["pages.deck.add_refused.generic"]);
    });

    it("falls back to a generic message for a 422 without a JSON body", async () => {
        http.malformed(QUANTITY_URL, 422);
        const { actions } = setup();

        actions.increment();
        await flush();

        expect(toastMessages()).toEqual(["pages.deck.add_refused.generic"]);
    });

    it("names a failure that is not a refusal", async () => {
        http.status(QUANTITY_URL, 419);
        const { actions } = setup();

        actions.increment();
        await flush();

        expect(toastMessages()).toEqual(["toast.request.session_expired"]);
    });
});

describe("useDeckCardActions — requests one after another", () => {
    it("sends a burst that follows a request still out as its own delta, after it", async () => {
        // The first request answers only when the test says so.
        let answerFirst: (response: Response) => void = () => {};
        http.on(QUANTITY_URL, call =>
            (call.body as { delta: number }).delta === 1 && http.callsTo(QUANTITY_URL).length === 1
                ? new Promise<Response>(resolve => {
                      answerFirst = resolve;
                  })
                : Response.json({ quantity: 3 })
        );
        const { actions } = setup({ quantity: 1 });

        actions.increment();
        await flush();
        actions.increment();
        await flush();
        expect(http.callsTo(QUANTITY_URL)).toHaveLength(1);

        answerFirst(Response.json({ quantity: 2 }));
        await vi.advanceTimersByTimeAsync(0);

        expect(http.callsTo(QUANTITY_URL).map(call => call.body)).toEqual([{ delta: 1 }, { delta: 1 }]);
    });

    it("keeps the clicks waiting when fresh server data arrives meanwhile", async () => {
        const { actions, quantity } = setup({ quantity: 1 });

        actions.increment();
        actions.increment();
        // Another tab added a copy; the two clicks here still count.
        quantity.value = 2;
        await nextTick();
        await flush();

        expect(http.lastCall(QUANTITY_URL)?.body).toEqual({ delta: 2 });
    });

    it("takes the clicks back, and says so, when the connection drops", async () => {
        http.reject(QUANTITY_URL);
        const { actions } = setup({ quantity: 4 });

        actions.decrement();
        await flush();

        expect(actions.canIncrement.value).toBe(false);
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });
});

describe("useDeckCardActions — increment", () => {
    it("sends one request carrying the net delta of a click burst", async () => {
        const { actions } = setup({ quantity: 1 });

        actions.increment();
        actions.increment();
        await flush();

        expect(http.callsTo(QUANTITY_URL)).toHaveLength(1);
        expect(http.lastCall(QUANTITY_URL)).toMatchObject({
            method: "PATCH",
            headers: { "X-CSRF-TOKEN": "csrf-token", Accept: "application/json" },
            body: { delta: 2 }
        });
    });

    it("waits out the debounce before sending anything", async () => {
        const { actions } = setup({ quantity: 1 });

        actions.increment();
        await vi.advanceTimersByTimeAsync(499);
        expect(http.calls).toHaveLength(0);

        await vi.advanceTimersByTimeAsync(1);
        expect(http.calls).toHaveLength(1);
    });

    it("does nothing at the copy limit", async () => {
        const { actions } = setup({ quantity: 4 });

        actions.increment();
        await flush();

        expect(http.calls).toHaveLength(0);
    });

    it("writes the server's quantity onto the page's own card row", async () => {
        // In-place mutation is what patches the DOM without a full reload.
        http.json(QUANTITY_URL, { quantity: 7 });
        const { actions, cards } = setup({ quantity: 1 });

        actions.increment();
        await flush();

        expect(cards[0].quantity).toBe(7);
    });

    it("reloads the server-computed legality afterwards", async () => {
        const { actions } = setup({ quantity: 1 });

        actions.increment();
        await flush();

        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(RELOADED_PROPS);
    });

    it("rolls the optimistic quantity back when the server refuses", async () => {
        // Starting at 3 of a 4-copy limit: the un-rolled-back value would be 4
        // and leave the button disabled, so only a real rollback re-enables it.
        http.status(QUANTITY_URL, 422);
        const { actions } = setup({ quantity: 3 });

        actions.increment();
        expect(actions.canIncrement.value).toBe(false);

        await flush();

        expect(actions.canIncrement.value).toBe(true);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("survives a 200 whose body is not JSON", async () => {
        // `flush` is fired and forgotten, so a rejection here would be an
        // unhandled one — a Fortify redirect or a 419 page does exactly this.
        http.malformed(QUANTITY_URL);
        const { actions, cards } = setup({ quantity: 1 });

        actions.increment();
        await flush();

        expect(cards[0].quantity).toBe(1);
        expect(routerMock.reload).toHaveBeenCalledOnce();
    });

    it("sends nothing when the clicks cancel out", async () => {
        const { actions } = setup({ quantity: 2 });

        actions.increment();
        actions.decrement();
        await flush();

        expect(http.calls).toHaveLength(0);
    });
});

describe("useDeckCardActions — decrement", () => {
    it("debounces like increment while copies remain", async () => {
        const { actions } = setup({ quantity: 3 });

        actions.decrement();
        expect(http.calls).toHaveLength(0);

        await flush();
        expect(http.lastCall(QUANTITY_URL)?.body).toEqual({ delta: -1 });
    });

    it("sends immediately on the last copy, without waiting out the debounce", async () => {
        const { actions } = setup({ quantity: 1 });

        actions.decrement();
        await vi.advanceTimersByTimeAsync(0);

        expect(http.lastCall(QUANTITY_URL)?.body).toEqual({ delta: -1 });
    });

    it("closes the popover on the last copy — the row is about to vanish", async () => {
        const { actions } = setup({ quantity: 1 });

        actions.decrement();

        expect(closePopover).toHaveBeenCalledOnce();
    });

    it("leaves the popover open while copies remain", async () => {
        const { actions } = setup({ quantity: 3 });

        actions.decrement();
        await flush();

        expect(closePopover).not.toHaveBeenCalled();
    });

    it("removes the row from the page when the server reports it deleted", async () => {
        http.json(QUANTITY_URL, { deleted: true });
        const { actions, cards } = setup({ quantity: 1 });

        actions.decrement();
        await vi.advanceTimersByTimeAsync(0);

        expect(cards).toHaveLength(0);
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(RELOADED_PROPS);
    });
});

describe("useDeckCardActions — destroy", () => {
    it("sends a DELETE and closes the popover", async () => {
        const { actions } = setup();

        await actions.destroy();

        expect(http.lastCall(CARD_URL)).toMatchObject({
            method: "DELETE",
            headers: { "X-CSRF-TOKEN": "csrf-token" }
        });
        expect(closePopover).toHaveBeenCalledOnce();
    });

    it("removes the row and reloads on success", async () => {
        const { actions, cards } = setup();

        await actions.destroy();

        expect(cards).toHaveLength(0);
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(RELOADED_PROPS);
    });

    it("leaves the row alone, and says so, when the server refuses", async () => {
        http.status(CARD_URL, 403);
        const { actions, cards } = setup();

        await actions.destroy();

        expect(cards).toHaveLength(1);
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });

    it("leaves the row alone, and says so, when no answer arrives", async () => {
        http.reject(CARD_URL);
        const { actions, cards } = setup();

        await actions.destroy();

        expect(cards).toHaveLength(1);
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });

    it("cancels a pending quantity change rather than racing it", async () => {
        const { actions } = setup({ quantity: 3 });
        actions.increment();

        await actions.destroy();
        await flush();

        expect(http.callsTo(QUANTITY_URL)).toHaveLength(0);
    });
});

/** The server's question when copies leaving free claimed copies that lie in the deckbox. */
const FREED = { reason: "freed_copies_need_a_place", count: 2, container_id: "deckbox" };

/**
 * Answer `url` with the 409 until the request names a place (`move_to`),
 * then with `answer`.
 */
const askUntilPlaced = (url: string, answer: Response | (() => Response)) =>
    http.on(url, call =>
        (call.body as { move_to?: string } | undefined)?.move_to === undefined
            ? Response.json(FREED, { status: 409 })
            : typeof answer === "function"
              ? answer()
              : answer
    );

describe("useDeckCardActions — copies freed from the deckbox", () => {
    it("asks where they go, closes the popover, and sends the removal again with the answer", async () => {
        askUntilPlaced(QUANTITY_URL, Response.json({ quantity: 1 }));
        const placeFreedCopies = vi.fn(async () => "binder");
        const { actions, cards } = setup({ quantity: 3, params: { placeFreedCopies } });

        actions.decrement();
        actions.decrement();
        await flush();

        expect(placeFreedCopies).toHaveBeenCalledExactlyOnceWith(FREED);
        expect(closePopover).toHaveBeenCalledOnce();
        expect(http.callsTo(QUANTITY_URL).map(call => call.body)).toEqual([
            { delta: -2 },
            { delta: -2, move_to: "binder" }
        ]);
        expect(cards[0].quantity).toBe(1);
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(RELOADED_PROPS);
    });

    it("keeps the copies when the user cancels, undoing the pending clicks", async () => {
        askUntilPlaced(QUANTITY_URL, Response.json({ quantity: 4 }));
        const { actions, cards } = setup({ quantity: 3, params: { placeFreedCopies: async () => null } });

        actions.decrement();
        await flush();
        expect(http.callsTo(QUANTITY_URL)).toHaveLength(1);
        expect(cards[0].quantity).toBe(3);
        expect(routerMock.reload).not.toHaveBeenCalled();

        // Back at 3, one "+" is a whole copy more — had the cancelled "−"
        // stuck, it would only have cancelled out and sent nothing.
        actions.increment();
        await flush();
        expect(http.lastCall(QUANTITY_URL)?.body).toEqual({ delta: 1 });
    });

    it("drops the removal when nobody can be asked", async () => {
        askUntilPlaced(QUANTITY_URL, Response.json({ quantity: 2 }));
        const { actions, cards } = setup({ quantity: 3 });

        actions.decrement();
        await flush();

        expect(http.callsTo(QUANTITY_URL)).toHaveLength(1);
        expect(cards[0].quantity).toBe(3);
    });

    it("asks before removing the whole card too", async () => {
        askUntilPlaced(CARD_URL, () => new Response(null, { status: 204 }));
        const placeFreedCopies = vi.fn(async () => "unsorted");
        const { actions, cards } = setup({ params: { placeFreedCopies } });

        await actions.destroy();

        expect(placeFreedCopies).toHaveBeenCalledExactlyOnceWith(FREED);
        expect(http.callsTo(CARD_URL).map(call => [call.method, call.body])).toEqual([
            ["DELETE", undefined],
            ["DELETE", { move_to: "unsorted" }]
        ]);
        expect(cards).toHaveLength(0);
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(RELOADED_PROPS);
    });

    it("keeps the card when removing it is cancelled", async () => {
        askUntilPlaced(CARD_URL, () => new Response(null, { status: 204 }));
        const { actions, cards } = setup({ params: { placeFreedCopies: async () => null } });

        await actions.destroy();

        expect(http.callsTo(CARD_URL)).toHaveLength(1);
        expect(cards).toHaveLength(1);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });
});

/** A move-zone response; the copies, claims and merge list default to "nothing to say". */
const moved = (overrides: Record<string, unknown>) => ({
    source_copies: [],
    source_claimed_stacks: [],
    target_copies: [],
    target_claimed_stacks: [],
    merged_ids: [],
    ...overrides
});

const FOIL = { count: 1, finish: "foil", language: "en", proxy: false, claimed: false } as const;

describe("useDeckCardActions — moveZone", () => {
    beforeEach(() => {
        http.json(MOVE_ZONE_URL, moved({ source_quantity: 0, target_id: "card-side", target_quantity: 1 }));
    });

    it("PATCHes the target zone and closes the popover", async () => {
        const { actions } = setup();

        await actions.moveZone("side");

        expect(http.lastCall(MOVE_ZONE_URL)).toMatchObject({ method: "PATCH", body: { zone: "side" } });
        expect(closePopover).toHaveBeenCalledOnce();
    });

    it("issues the pending quantity change before the move", async () => {
        // Order of issue only — the test below is the one that proves the move
        // actually waits for the answer.
        const { actions } = setup({ quantity: 3 });
        actions.increment();

        await actions.moveZone("side");

        expect(http.calls.map(call => call.url)).toEqual([QUANTITY_URL, MOVE_ZONE_URL]);
    });

    it("does not start the move until the quantity request has answered", async () => {
        // Ordering of the *calls* alone would not show this — both are issued
        // in the same order either way. What matters is that the move waits for
        // the answer, so the quantity response is deliberately made slow.
        const { actions } = setup({ quantity: 3 });
        http.on(
            QUANTITY_URL,
            () =>
                new Promise<Response>(resolve => {
                    setTimeout(() => resolve(new Response(JSON.stringify({ quantity: 4 }), { status: 200 })), 50);
                })
        );
        actions.increment();

        const move = actions.moveZone("side");
        await vi.advanceTimersByTimeAsync(0);

        expect(http.callsTo(MOVE_ZONE_URL)).toHaveLength(0);

        await vi.advanceTimersByTimeAsync(50);
        await move;

        expect(http.callsTo(MOVE_ZONE_URL)).toHaveLength(1);
    });

    it("changes nothing when the move response is not JSON", async () => {
        http.malformed(MOVE_ZONE_URL);
        const { actions, cards } = setup({ quantity: 2 });

        await actions.moveZone("side");

        expect(cards).toHaveLength(1);
        expect(cards[0].zone).toBe("main");
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("synthesises the target row when the zone had no matching card", async () => {
        const { actions, cards } = setup({ quantity: 1 });

        await actions.moveZone("side");

        // The source row is gone (quantity 0) and the new row clones its
        // printing data, differing only in id / zone / quantity / category.
        expect(cards).toHaveLength(1);
        expect(cards[0]).toMatchObject({
            id: "card-side",
            zone: "side",
            quantity: 1,
            category_id: null,
            oracle_card_id: ORACLE_ID
        });
    });

    it("merges into an existing target row instead of adding a second one", async () => {
        const existing = makeDeckCard({ id: "card-side", oracle_card_id: ORACLE_ID, zone: "side", quantity: 1 });
        http.json(MOVE_ZONE_URL, moved({ source_quantity: 1, target_id: "card-side", target_quantity: 2 }));
        const { actions, cards } = setup({ cards: [deckCard({ quantity: 2 }), existing], quantity: 2 });

        await actions.moveZone("side");

        expect(cards).toHaveLength(2);
        expect(cards.find(c => c.id === "card-side")?.quantity).toBe(2);
        expect(cards.find(c => c.id === CARD_ID)?.quantity).toBe(1);
    });

    it("absorbs sibling rows the server merged away", async () => {
        // Same oracle, same printing, no category: the server collapses them,
        // so the local list has to as well or a ghost row lingers.
        const printing = {
            id: "printing-1",
            name: "Sol Ring",
            flavor_name: null,
            card_image_0: null,
            card_image_1: null,
            collector_number: null,
            set: null
        };
        const source = deckCard({ quantity: 2, default_card: printing });
        const survivor = makeDeckCard({
            id: "card-side",
            oracle_card_id: ORACLE_ID,
            zone: "side",
            quantity: 1,
            default_card: printing
        });
        const absorbed = makeDeckCard({
            id: "card-side-2",
            oracle_card_id: ORACLE_ID,
            zone: "side",
            quantity: 1,
            default_card: printing
        });
        http.json(
            MOVE_ZONE_URL,
            moved({ source_quantity: 1, target_id: "card-side", target_quantity: 3, merged_ids: ["card-side-2"] })
        );
        const { actions, cards } = setup({ cards: [source, survivor, absorbed], quantity: 2 });

        await actions.moveZone("side");

        expect(cards.map(c => c.id)).toEqual([CARD_ID, "card-side"]);
        expect(cards.find(c => c.id === "card-side")?.quantity).toBe(3);
    });

    it("keeps a sibling the server did not merge — same card and printing, another plan", async () => {
        // A foil row beside the nonfoil one: the page can't see the plan, so
        // only the server's list of merged rows may decide what goes.
        const printing = {
            id: "printing-1",
            name: "Sol Ring",
            flavor_name: null,
            card_image_0: null,
            card_image_1: null,
            collector_number: null,
            set: null
        };
        const source = deckCard({ quantity: 2, default_card: printing });
        const survivor = makeDeckCard({
            id: "card-side",
            oracle_card_id: ORACLE_ID,
            zone: "side",
            default_card: printing
        });
        const foil = makeDeckCard({
            id: "card-side-foil",
            oracle_card_id: ORACLE_ID,
            zone: "side",
            default_card: printing,
            copies: [FOIL]
        });
        http.json(MOVE_ZONE_URL, moved({ source_quantity: 1, target_id: "card-side", target_quantity: 2 }));
        const { actions, cards } = setup({ cards: [source, survivor, foil], quantity: 2 });

        await actions.moveZone("side");

        expect(cards.map(c => c.id)).toEqual([CARD_ID, "card-side", "card-side-foil"]);
    });

    it("takes both rows' copies from the server", async () => {
        const survivor = makeDeckCard({ id: "card-side", oracle_card_id: ORACLE_ID, zone: "side" });
        const sourceCopies = [{ ...FOIL, count: 2, claimed: true }];
        const targetCopies = [{ ...FOIL, count: 2 }];
        http.json(
            MOVE_ZONE_URL,
            moved({
                source_quantity: 2,
                source_copies: sourceCopies,
                target_id: "card-side",
                target_quantity: 2,
                target_copies: targetCopies
            })
        );
        const { actions, cards } = setup({ cards: [deckCard({ quantity: 3 }), survivor], quantity: 3 });

        await actions.moveZone("side");

        expect(cards.find(c => c.id === CARD_ID)?.copies).toEqual(sourceCopies);
        expect(cards.find(c => c.id === "card-side")?.copies).toEqual(targetCopies);
    });

    it("gives a synthesised row the server's copies and claims, never the source's", async () => {
        // Cloning the source would hand the new, unclaimed row the source's
        // claims and badge it with copies it does not hold.
        http.json(
            MOVE_ZONE_URL,
            moved({ source_quantity: 1, target_id: "card-side", target_quantity: 1, target_copies: [FOIL] })
        );
        const source = deckCard({
            quantity: 2,
            claimed_stacks: [{ id: "stack-1", container_id: null }],
            copies: [{ ...FOIL, count: 2, claimed: true }]
        });
        const { actions, cards } = setup({ cards: [source], quantity: 2 });

        await actions.moveZone("side");

        expect(cards.find(c => c.id === "card-side")).toMatchObject({ claimed_stacks: [], copies: [FOIL] });
    });

    it("hands both rows the claims the server reports — a claimed copy takes its claim along", async () => {
        http.json(
            MOVE_ZONE_URL,
            moved({
                source_quantity: 1,
                source_claimed_stacks: [{ id: "stack-1", container_id: "box" }],
                target_id: "card-side",
                target_quantity: 1,
                target_claimed_stacks: [{ id: "stack-2", container_id: "box" }]
            })
        );
        const source = deckCard({
            quantity: 2,
            claimed_stacks: [
                { id: "stack-1", container_id: "box" },
                { id: "stack-2", container_id: "box" }
            ]
        });
        const { actions, cards } = setup({ cards: [source], quantity: 2 });

        await actions.moveZone("side");

        expect(cards.find(c => c.id === CARD_ID)?.claimed_stacks).toEqual([{ id: "stack-1", container_id: "box" }]);
        expect(cards.find(c => c.id === "card-side")?.claimed_stacks).toEqual([{ id: "stack-2", container_id: "box" }]);
    });

    it("hands a surviving target row the claims it gained", async () => {
        const survivor = makeDeckCard({ id: "card-side", oracle_card_id: ORACLE_ID, zone: "side", claimed_stacks: [] });
        http.json(
            MOVE_ZONE_URL,
            moved({
                source_quantity: 1,
                target_id: "card-side",
                target_quantity: 2,
                target_claimed_stacks: [{ id: "stack-2", container_id: null }]
            })
        );
        const { actions, cards } = setup({ cards: [deckCard({ quantity: 2 }), survivor], quantity: 2 });

        await actions.moveZone("side");

        expect(cards.find(c => c.id === "card-side")?.claimed_stacks).toEqual([{ id: "stack-2", container_id: null }]);
    });

    it("keeps a categorised sibling out of the merge", async () => {
        const printing = {
            id: "printing-1",
            name: "Sol Ring",
            flavor_name: null,
            card_image_0: null,
            card_image_1: null,
            collector_number: null,
            set: null
        };
        const source = deckCard({ quantity: 2, default_card: printing });
        const survivor = makeDeckCard({
            id: "card-side",
            oracle_card_id: ORACLE_ID,
            zone: "side",
            quantity: 1,
            default_card: printing
        });
        const categorised = makeDeckCard({
            id: "card-side-cat",
            oracle_card_id: ORACLE_ID,
            zone: "side",
            quantity: 1,
            default_card: printing,
            category_id: "category-ramp"
        });
        http.json(MOVE_ZONE_URL, moved({ source_quantity: 1, target_id: "card-side", target_quantity: 2 }));
        const { actions, cards } = setup({ cards: [source, survivor, categorised], quantity: 2 });

        await actions.moveZone("side");

        expect(cards.map(c => c.id)).toContain("card-side-cat");
    });

    it("reloads the header, the legality panel and the unclaimed flag, avoiding a full card-list reflow", async () => {
        const { actions } = setup();

        await actions.moveZone("side");

        // The header counts the main deck: a copy moved to the sideboard changes it.
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({
            only: ["deck", "violations", "hasUnclaimedCards"]
        });
    });

    it("changes nothing, and says so, when the server refuses", async () => {
        http.status(MOVE_ZONE_URL, 419);
        const { actions, cards } = setup();

        await actions.moveZone("side");

        expect(cards).toHaveLength(1);
        expect(cards[0].zone).toBe("main");
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["toast.request.session_expired"]);
    });

    it("changes nothing, and says so, when no answer arrives", async () => {
        http.reject(MOVE_ZONE_URL);
        const { actions, cards } = setup();

        await actions.moveZone("side");

        expect(cards[0].zone).toBe("main");
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });
});

describe("useDeckCardActions — switchPrinting", () => {
    const printing = {
        id: "printing-2",
        name: "Sol Ring",
        flavor_name: "Ring of Power",
        card_image_0: "/img/front.jpg",
        card_image_1: null,
        cn: "263",
        set: { name: "Commander 2021", code: "c21", path: "/set/c21.svg" }
    } as DeckPrinting;

    it("swaps the printing before the server has answered", async () => {
        let duringRequest: string | null = null;
        const { actions, cards } = setup();
        http.on(PRINTING_URL, () => {
            duringRequest = cards[0].default_card.id;
            return new Response("{}", { status: 200 });
        });

        await actions.switchPrinting(printing);

        expect(duringRequest).toBe("printing-2");
    });

    it("copies the printing's display fields onto the row", async () => {
        const { actions, cards } = setup();

        await actions.switchPrinting(printing);

        /*
         * Collector number and set icon included: the unavailable-cards list
         * reads both off the row, so an optimistic swap that dropped them
         * would leave that list naming the printing the user just replaced.
         * The flavor name too, which the card's hover preview shows.
         */
        expect(cards[0].default_card).toEqual({
            id: "printing-2",
            name: "Sol Ring",
            flavor_name: "Ring of Power",
            card_image_0: "/img/front.jpg",
            card_image_1: null,
            collector_number: "263",
            set: { name: "Commander 2021", code: "c21", path: "/set/c21.svg" }
        });
    });

    it("PATCHes the chosen printing id", async () => {
        const { actions } = setup();

        await actions.switchPrinting(printing);

        expect(http.lastCall(PRINTING_URL)).toMatchObject({
            method: "PATCH",
            body: { default_card_id: "printing-2" }
        });
    });

    it("restores the previous printing when the server refuses", async () => {
        http.status(PRINTING_URL, 422);
        const original = {
            id: "printing-1",
            name: "Sol Ring",
            flavor_name: null,
            card_image_0: null,
            card_image_1: null,
            collector_number: null,
            set: null
        };
        const { actions, cards } = setup({ cards: [deckCard({ default_card: original })] });

        await actions.switchPrinting(printing);

        expect(cards[0].default_card).toEqual(original);
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });

    it("restores the previous printing when no answer arrives", async () => {
        http.reject(PRINTING_URL);
        const { actions, cards } = setup();
        const original = { ...cards[0].default_card };

        await actions.switchPrinting(printing);

        expect(cards[0].default_card).toEqual(original);
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(toastMessages()).toEqual(["toast.request.failed"]);
    });

    it("reloads every prop the server derives from the printing", async () => {
        const { actions } = setup();

        await actions.switchPrinting(printing);

        /*
         * `deck` carries the header's total worth, priced per printing — it was
         * once left out, so the header kept the replaced printing's price.
         * `violations` stays out: legality is oracle-level.
         */
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({
            only: ["deck", "cards", "tokens", "hasUnclaimedCards"]
        });
    });

    it("does not reload when the server refuses", async () => {
        http.status(PRINTING_URL, 422);
        const { actions } = setup();

        await actions.switchPrinting(printing);

        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("handles a printing that carries no set", async () => {
        const { actions, cards } = setup();

        await actions.switchPrinting({ ...printing, set: null } as unknown as DeckPrinting);

        expect(cards[0].default_card.set).toBeNull();
    });
});

describe("useDeckCardActions — moveZone across the maybeboard", () => {
    beforeEach(() => {
        http.json(MOVE_ZONE_URL, moved({ source_quantity: 0, target_id: "card-maybe", target_quantity: 1 }));
    });

    it("asks where a freed claimed copy goes and sends the move again with the answer", async () => {
        askUntilPlaced(
            MOVE_ZONE_URL,
            Response.json(moved({ source_quantity: 0, target_id: "card-maybe", target_quantity: 1 }))
        );
        const placeFreedCopies = vi.fn(async () => "binder");
        const { actions, cards } = setup({ params: { placeFreedCopies } });

        await actions.moveZone("maybe");

        expect(placeFreedCopies).toHaveBeenCalledExactlyOnceWith(FREED);
        expect(http.callsTo(MOVE_ZONE_URL).map(call => call.body)).toEqual([
            { zone: "maybe" },
            { zone: "maybe", move_to: "binder" }
        ]);
        expect(cards.map(c => [c.id, c.zone])).toEqual([["card-maybe", "maybe"]]);
    });

    it("keeps the card where it is when the user cancels", async () => {
        askUntilPlaced(MOVE_ZONE_URL, Response.json(moved({ source_quantity: 0, target_id: "x", target_quantity: 1 })));
        const { actions, cards } = setup({ params: { placeFreedCopies: async () => null } });

        await actions.moveZone("maybe");

        expect(http.callsTo(MOVE_ZONE_URL)).toHaveLength(1);
        expect(cards.map(c => [c.id, c.zone])).toEqual([[CARD_ID, "main"]]);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("reloads the cards and tokens too, since the deck itself changed", async () => {
        const { actions } = setup();

        await actions.moveZone("maybe");

        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith(RELOADED_PROPS);
    });

    it("says why the format refuses a card taken out of the maybeboard", async () => {
        http.json(MOVE_ZONE_URL, { reason: "violates_singleton" }, 422);
        const { actions, cards } = setup({ cards: [deckCard({ zone: "maybe" })] });

        await actions.moveZone("main");

        expect(cards[0].zone).toBe("maybe");
        expect(toastMessages()).toEqual(["pages.deck.add_refused.violates_singleton"]);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });
});
