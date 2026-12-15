import { router, usePage } from "@inertiajs/vue3";
import type { ComputedRef } from "vue";
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import { refusalMessageKey } from "@/utils/deckCardRefusal.ts";
import { requestFailureKey } from "@/utils/requestFailure.ts";
import type { SectionZone } from "Composables/useDeckSections.ts";
import { useToast } from "Composables/useToast";
import type { DeckCardCopyGroup, DeckCardDefaultCard, DeckCardRow } from "Types/deckPage";
import type { DeckPrinting } from "Types/defaultCardImage";

/** Parameters for {@link useDeckCardActions}. */
export interface DeckCardActionParams {
    /** UUID of the deck. */
    deckId: string;
    /** UUID of the deck card entry. */
    cardId: string;
    /** UUID of the oracle card — used to sum quantities across split rows. */
    oracleCardId: string;
    /** Getter for the server-authoritative quantity (reactive prop). */
    quantity: () => number;
    /**
     * Getter for the full deck card list — used to sum sibling rows sharing
     * the same oracle card. Must be a reactive getter (the same source the
     * parent uses to render) so the computed updates after split/merge.
     */
    cards: () => DeckCardRow[];
    /** Whether this card is a basic land (exempt from copy limits). */
    isBasicLand: boolean;
    /**
     * Whether this card carries the "a deck can have any number of cards
     * named" clause (e.g. Rat Colony) — exempt from copy limits and singleton.
     */
    isUnlimited: boolean;
    /**
     * The card's own copy limit ("a deck can have up to seven cards named
     * Seven Dwarves"), replacing the format's and the singleton rule; null
     * when the format's applies.
     */
    copyLimit: number | null;
    /** Maximum copies allowed by the format (e.g. 4, or 1 for singleton). */
    maxCopies: number;
    /** Whether the format is singleton. */
    isSingleton: boolean;
    /**
     * Asked when taking copies out frees claimed copies that lie in the
     * deck's deckbox — they need a new place. Resolves to that place, a
     * `move_to` value (a container id or `"unsorted"`), or to null when the
     * user would rather keep the copies in the deck. Without it such a
     * removal is dropped.
     */
    placeFreedCopies?: (freed: FreedCopies) => Promise<string | null>;
}

/**
 * The server's 409 to a removal whose freed claimed copies lie in the deck's
 * deckbox: sent again with a `move_to`, it goes through.
 */
export interface FreedCopies {
    /** How many claimed copies the removal frees. */
    count: number;
    /** The deck's deckbox, where they lie now. */
    container_id: string;
}

/** Return type of {@link useDeckCardActions}. */
export type UseDeckCardActionsReturn = {
    /** Whether one more copy can be added (accounts for pending clicks). */
    canIncrement: ComputedRef<boolean>;
    /** Add one copy. Debounced — rapid clicks are batched into a single request. */
    increment: () => void;
    /** Remove one copy. Deletes the card when the effective quantity reaches zero. */
    decrement: () => void;
    /** Remove the card entirely, regardless of quantity. */
    destroy: () => Promise<void>;
    /** Move one copy of this card to another zone (main, side, maybe). */
    moveZone: (targetZone: SectionZone) => Promise<void>;
    /** Optimistically swap the card's printing in place; rolls back on failure. */
    switchPrinting: (printing: DeckPrinting) => Promise<void>;
};

/** Milliseconds to wait after the last click before flushing the delta. */
const DEBOUNCE_MS = 500;

/**
 * Manages deck card quantity mutations with debounced batching.
 *
 * Tracks an optimistic local quantity so that `canIncrement` stays
 * accurate across rapid clicks (e.g. disables the button at the copy
 * limit). Clicks within {@link DEBOUNCE_MS} are collapsed into a single
 * PATCH request carrying the net delta.
 *
 * After a successful response the composable updates the Inertia page
 * props in place — mutating the same reactive `cards` array the
 * components reference — so the DOM patches without a full reload.
 * Every successful mutation then triggers a lightweight
 * `router.reload({ only: ["deck", "cards", "violations", "tokens", "hasUnclaimedCards"] })`
 * so the server-computed legality (per-card `is_illegal` and the legality
 * panel) and the "Unclaimed cards" menu entry stay in sync; the in-place
 * mutation is what gives instant UI feedback, and the reload catches up in
 * the background.
 *
 * @param params — card identity, format rules, and a reactive quantity getter.
 * @param closePopover — callback to dismiss the host popover after destructive actions.
 */
export function useDeckCardActions(params: DeckCardActionParams, closePopover: () => void): UseDeckCardActionsReturn {
    const page = usePage();
    const { t } = useI18n();
    const { addToast } = useToast();

    /**
     * Local quantity reflecting pending clicks. Drives the `canIncrement`
     * check so rapid clicking correctly disables the button at the limit.
     */
    const effectiveQty = ref(params.quantity());
    /** Debounce handle — cleared and reset on every click. */
    let flushTimer: ReturnType<typeof setTimeout> | null = null;
    /** The quantity the requests sent so far ask for — the base of the next delta. */
    let requested = params.quantity();
    /** The requests sent so far, one after another, so their deltas add up on the server. */
    let chain: Promise<void> = Promise.resolve();
    /** Requests queued or out right now. */
    let sending = 0;
    /**
     * Fresh server data is taken over while no click is waiting or on its
     * way; otherwise the pending clicks would be thrown away, and the
     * response to them brings the server's word anyway.
     */
    watch(params.quantity, q => {
        if (flushTimer !== null || sending > 0) return;
        effectiveQty.value = q;
        requested = q;
    });

    /**
     * Whether one more copy can be added.
     *
     * Only the copy limit can say no. The format's maximum deck size never
     * does: building past it and cutting down afterwards is allowed, and the
     * legality panel reports the oversized deck instead.
     *
     * Sums sibling rows with the same oracle card (split printings) so the
     * copy limit applies to the oracle card in aggregate, not to each row
     * independently. A card naming its own limit is held to that instead of
     * the format's. The maybeboard is no part of the deck: its copies count
     * toward no limit, and none limits them.
     */
    const canIncrement = computed((): boolean => {
        if (params.isBasicLand) return true;
        if (params.isUnlimited) return true;
        const cards = params.cards();
        if (cards.find(c => c.id === params.cardId)?.zone === "maybe") return true;
        if (params.copyLimit === null && params.isSingleton) return false;
        const siblingSum = cards
            .filter(c => c.oracle_card_id === params.oracleCardId && c.id !== params.cardId && c.zone !== "maybe")
            .reduce((sum, c) => sum + c.quantity, 0);
        return siblingSum + effectiveQty.value < (params.copyLimit ?? params.maxCopies);
    });

    /** Tell the user a request failed; `status` is 0 when no answer arrived. */
    function reportFailure(status: number): void {
        addToast(t(requestFailureKey(status)), "error");
    }

    /** Schedule a flush after the debounce window. */
    function scheduleFlush(): void {
        if (flushTimer !== null) clearTimeout(flushTimer);
        flushTimer = setTimeout(() => void flush(), DEBOUNCE_MS);
    }

    /**
     * Remove a card from the Inertia page props array by id.
     * Triggers Vue reactivity so the card disappears from the DOM
     * without a full page reload.
     */
    function spliceCard(): void {
        const cards = page.props.cards as DeckCardRow[];
        const idx = cards.findIndex(c => c.id === params.cardId);
        if (idx !== -1) cards.splice(idx, 1);
    }

    /**
     * Send a request that takes copies out of the deck. When the server
     * answers that the claimed copies it frees need a new place (409), close
     * the popover, ask {@link DeckCardActionParams.placeFreedCopies}, and
     * send it again with the answer. Resolves to the final response, or to
     * null when nothing was taken out after all.
     */
    async function sendRemoval(send: (moveTo?: string) => Promise<Response>): Promise<Response | null> {
        const response = await send();
        if (response.status !== 409) return response;
        const freed = (await response.json().catch(() => null)) as FreedCopies | null;
        if (freed === null || params.placeFreedCopies === undefined) return null;
        closePopover();
        const moveTo = await params.placeFreedCopies(freed);
        return moveTo === null ? null : send(moveTo);
    }

    /**
     * Send the clicks collected so far, after every request already out.
     * Resolves once all of them are done.
     */
    function flush(): Promise<void> {
        if (flushTimer !== null) clearTimeout(flushTimer);
        flushTimer = null;
        sending++;
        chain = chain.then(send).finally(() => {
            sending--;
        });
        return chain;
    }

    /**
     * Take the clicks back to `quantity`, the last one the server
     * confirmed, the ones not sent yet included.
     */
    function undo(quantity: number): void {
        if (flushTimer !== null) clearTimeout(flushTimer);
        flushTimer = null;
        requested = quantity;
        effectiveQty.value = quantity;
    }

    /**
     * Send the delta between the clicks and what the requests before asked
     * for, then patch page props in place. Copies taken out may first need a
     * place for the claimed copies they free — see {@link sendRemoval}; when
     * the user keeps them, the pending clicks are undone, as they are when
     * the request fails — a refusal toasts its reason, any other failure
     * what went wrong. Never rejects: the chain must survive a failure.
     */
    async function send(): Promise<void> {
        const delta = effectiveQty.value - requested;
        if (delta === 0) return;
        const base = requested;
        requested += delta;

        try {
            const response = await sendRemoval(moveTo =>
                fetch(`/api/decks/${params.deckId}/cards/${params.cardId}/quantity`, {
                    method: "PATCH",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": page.props.csrfToken as string,
                        Accept: "application/json"
                    },
                    body: JSON.stringify(moveTo === undefined ? { delta } : { delta, move_to: moveTo })
                })
            );

            if (response === null) {
                undo(base);
                return;
            }
            if (!response.ok) {
                undo(base);
                if (response.status === 422) {
                    addToast(t(await refusalMessageKey(response)), "error");
                } else {
                    reportFailure(response.status);
                }
                return;
            }

            // A 200 carrying HTML (a Fortify redirect, a 419 page) has no JSON.
            const data = (await response.json().catch(() => ({}))) as { quantity?: number; deleted?: boolean };

            if (data.deleted) {
                requested = 0;
                spliceCard();
            } else if (data.quantity !== undefined) {
                // The server's word wins — another tab may have changed the card.
                effectiveQty.value += data.quantity - requested;
                requested = data.quantity;
                const cards = page.props.cards as DeckCardRow[];
                const card = cards.find(c => c.id === params.cardId);
                if (card) card.quantity = data.quantity;
            }

            router.reload({ only: ["deck", "cards", "violations", "tokens", "hasUnclaimedCards"] });
        } catch {
            undo(base);
            reportFailure(0);
        }
    }

    /** Add one copy (debounced). */
    function increment(): void {
        if (!canIncrement.value) return;
        effectiveQty.value++;
        scheduleFlush();
    }

    /**
     * Remove one copy (debounced). When the effective quantity reaches
     * zero the flush fires immediately and the popover is closed.
     */
    function decrement(): void {
        effectiveQty.value--;
        if (effectiveQty.value <= 0) {
            void flush();
            closePopover();
            return;
        }
        scheduleFlush();
    }

    /**
     * Remove the card entirely, cancelling any pending quantity flush. Its
     * claimed copies may first need a place — see {@link sendRemoval}.
     */
    async function destroy(): Promise<void> {
        if (flushTimer !== null) clearTimeout(flushTimer);
        flushTimer = null;
        closePopover();

        let response: Response | null;
        try {
            response = await sendRemoval(moveTo =>
                fetch(`/api/decks/${params.deckId}/cards/${params.cardId}`, {
                    method: "DELETE",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": page.props.csrfToken as string,
                        Accept: "application/json"
                    },
                    body: moveTo === undefined ? undefined : JSON.stringify({ move_to: moveTo })
                })
            );
        } catch {
            reportFailure(0);
            return;
        }
        if (response === null) return;
        if (!response.ok) {
            reportFailure(response.status);
            return;
        }

        spliceCard();
        router.reload({ only: ["deck", "cards", "violations", "tokens", "hasUnclaimedCards"] });
    }

    /**
     * Move one copy of the card to another zone. Flushes any pending
     * quantity delta first so the source row's server-side quantity is
     * authoritative before the move runs.
     *
     * A copy put into the maybeboard leaves the deck and frees its claim,
     * which may first need a place — see {@link sendRemoval}; one taken out
     * of it joins the deck, which the format may refuse (a 422 toasting its
     * reason). Crossing that line changes what the deck is, so `cards`
     * (whose collection badges differ in the maybeboard) and `tokens` are
     * reloaded too.
     *
     * Avoids the visible "jerk" that comes from a `cards` reload (every
     * row reactively rebinds, and the brand-new target row pops in at its
     * sorted position once the round trip completes). Instead the response
     * carries the post-move identities, the target is mutated/synthesised
     * locally — synth rows clone the source's oracle/printing data, only
     * `id` / `zone` / `quantity` / `category_id` differ — and only `deck`,
     * `violations` and `hasUnclaimedCards` are reloaded, so the header's
     * card count and the legality panel stay current and a moved copy that
     * lands in an unclaimed row surfaces in the "Unclaimed cards" menu entry. Per-
     * card `is_illegal` flags may briefly lag for zone-sensitive rules
     * (companion restrictions); the next `cards`-reloading action catches
     * up.
     */
    async function moveZone(targetZone: SectionZone): Promise<void> {
        await flush();
        closePopover();
        const sourceZone = params.cards().find(c => c.id === params.cardId)?.zone;
        const crossesTheMaybeboard = (sourceZone === "maybe") !== (targetZone === "maybe");

        let response: Response | null;
        try {
            response = await sendRemoval(moveTo =>
                fetch(`/api/decks/${params.deckId}/cards/${params.cardId}/move-zone`, {
                    method: "PATCH",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": page.props.csrfToken as string,
                        Accept: "application/json"
                    },
                    body: JSON.stringify(
                        moveTo === undefined ? { zone: targetZone } : { zone: targetZone, move_to: moveTo }
                    )
                })
            );
        } catch {
            reportFailure(0);
            return;
        }
        if (response === null) return;
        if (!response.ok) {
            if (response.status === 422 && crossesTheMaybeboard) {
                addToast(t(await refusalMessageKey(response)), "error");
            } else {
                reportFailure(response.status);
            }
            return;
        }

        const data = (await response.json().catch(() => null)) as {
            source_quantity: number;
            source_copies: DeckCardCopyGroup[];
            source_claimed_stacks: DeckCardRow["claimed_stacks"];
            target_id: string;
            target_quantity: number;
            target_copies: DeckCardCopyGroup[];
            /** A claimed copy takes its claim along, so the target's claims can change too. */
            target_claimed_stacks: DeckCardRow["claimed_stacks"];
            /** Target-zone rows the server folded into the target — the ones to drop here. */
            merged_ids: string[];
        } | null;
        if (data === null) return;

        const cards = page.props.cards as DeckCardRow[];
        const source = cards.find(c => c.id === params.cardId);
        if (source === undefined) return;

        // Apply target updates first — synthesis needs the source's data,
        // and we may about to splice the source row off the list below.
        const survivor = cards.find(c => c.id === data.target_id);
        if (survivor !== undefined) {
            // Server merged the moved copy into `data.target_id` and
            // potentially absorbed other matching rows in the target zone.
            // Mirror that locally: write the new quantity onto the
            // survivor and splice exactly the rows the server names. The
            // merge also matches on the copies' plan (finish, language,
            // proxy), which the page can't see — guessing would drop a
            // sibling planned differently.
            survivor.quantity = data.target_quantity;
            survivor.copies = data.target_copies;
            survivor.claimed_stacks = data.target_claimed_stacks;
            for (let i = cards.length - 1; i >= 0; i--) {
                if (data.merged_ids.includes(cards[i].id)) cards.splice(i, 1);
            }
        } else {
            // No matching target row pre-existed; synthesise from source.
            // Its copies and claims are the server's: only the moved copy's
            // claim, if it took one along.
            cards.push({
                ...source,
                id: data.target_id,
                zone: targetZone,
                quantity: data.target_quantity,
                category_id: null,
                claimed_stacks: data.target_claimed_stacks,
                copies: data.target_copies
            });
        }

        if (data.source_quantity === 0) {
            spliceCard();
        } else {
            source.quantity = data.source_quantity;
            source.copies = data.source_copies;
            source.claimed_stacks = data.source_claimed_stacks;
        }

        router.reload({
            only: crossesTheMaybeboard
                ? ["deck", "cards", "violations", "tokens", "hasUnclaimedCards"]
                : ["deck", "violations", "hasUnclaimedCards"]
        });
    }

    /**
     * Optimistically swap the deck card's printing: update the page's card
     * in place so the UI reflects the change immediately, then PATCH the
     * server. On failure — a refusal or no answer at all — restore the
     * previous printing and say so. On success, reload
     * everything the server derives from the printing — color identity and
     * legality are oracle-level and unchanged, so `violations` is not among
     * them, but the optimistic swap alone would leave these describing the
     * printing just replaced:
     *
     *  - `deck`: `total_worth` is priced per printing, and `hero_card`
     *    follows the swap when this printing was the hero
     *  - `cards`: the collection badges (availability, mode B/C status)
     *  - `tokens`: the matching token printings
     *  - `hasUnclaimedCards`: mode B counts deckbox coverage per printing
     */
    async function switchPrinting(printing: DeckPrinting): Promise<void> {
        const cards = page.props.cards as DeckCardRow[];
        const card = cards.find(c => c.id === params.cardId);
        if (card === undefined) return;
        const previous: DeckCardDefaultCard = { ...card.default_card };
        card.default_card = {
            id: printing.id,
            name: printing.name,
            flavor_name: printing.flavor_name,
            card_image_0: printing.card_image_0,
            card_image_1: printing.card_image_1,
            collector_number: printing.cn,
            set: printing.set ? { name: printing.set.name, code: printing.set.code, path: printing.set.path } : null
        };
        const rollBack = (status: number): void => {
            const target = cards.find(c => c.id === params.cardId);
            if (target !== undefined) target.default_card = previous;
            reportFailure(status);
        };
        let response: Response;
        try {
            response = await fetch(`/api/decks/${params.deckId}/cards/${params.cardId}/printing`, {
                method: "PATCH",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": page.props.csrfToken as string,
                    Accept: "application/json"
                },
                body: JSON.stringify({ default_card_id: printing.id })
            });
        } catch {
            rollBack(0);
            return;
        }
        if (!response.ok) {
            rollBack(response.status);
            return;
        }
        router.reload({ only: ["deck", "cards", "tokens", "hasUnclaimedCards"] });
    }

    return { canIncrement, increment, decrement, destroy, moveZone, switchPrinting };
}
