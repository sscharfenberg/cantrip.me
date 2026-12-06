import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it } from "vitest";
import { installFetchMock } from "@/test/http.ts";
import { setTestMessages } from "@/test/i18n.ts";
import DeckCardAssignStackModal from "../DeckCardAssignStackModal.vue";

/******************************************************************************
 * The modal renders through `<Modal>`, which teleports into `<body>` — so
 * assertions go through `document`, not through the wrapper. Rows are told
 * apart by their container's name; that label and the two "held" badges are
 * the messages registered for real.
 *****************************************************************************/

const STACKS_URL = "/api/decks/deck-1/cards/card-1/assignable-stacks";

const stack = (id: string, overrides: Record<string, unknown> = {}) => ({
    id,
    amount: 1,
    finish: "nonfoil",
    language: "en",
    condition: null,
    container: { id: `box-${id}`, name: `Box ${id}`, type: "deckbox" },
    currently_assigned: false,
    claim: null,
    in_deckbox_of: null,
    ...overrides
});

/**
 * The boxed stack comes first, as the endpoint might send it, so that
 * sorting the free one ahead of it has something to reorder.
 */
const STACKS = [
    stack("boxed", { in_deckbox_of: { deck_id: "deck-2", deck_name: "Krenko Goblins" } }),
    stack("claimed", { claim: { deck_id: "deck-3", deck_name: "Burn", is_this_deck_card: false } }),
    stack("free")
];

beforeEach(() => {
    setTestMessages({
        de: {
            pages: {
                deck: {
                    assign_stack: {
                        stack_label_with_container: "{container_name}",
                        claimed_by_other_deck: "claimed by {deck}",
                        in_deckbox_of: "in the deckbox of {deck}"
                    }
                }
            }
        }
    });
    installFetchMock().json(STACKS_URL, STACKS);
});

/** Mount and wait for the stacks request to land. */
const render = async () => {
    const wrapper = mount(DeckCardAssignStackModal, {
        props: { stacksUrl: STACKS_URL, name: "Goblin Bombardment" },
        attachTo: document.body
    });
    await flushPromises();
    return wrapper;
};

const items = (): HTMLLIElement[] => [...document.querySelectorAll<HTMLLIElement>(".assign-stack__item")];

const itemFor = (containerName: string): HTMLLIElement => {
    const item = items().find(li => li.textContent?.includes(containerName));
    if (!item) throw new Error(`no stack in ${containerName}`);
    return item;
};

describe("DeckCardAssignStackModal — a stack in another deck's deckbox", () => {
    it("is disabled and locked like a stack claimed elsewhere", async () => {
        await render();
        const boxed = itemFor("Box boxed");

        expect(boxed.querySelector("button")?.disabled).toBe(true);
        expect(boxed.classList).toContain("assign-stack__item--locked");
        expect(itemFor("Box free").querySelector("button")?.disabled).toBe(false);
    });

    it("names the deck whose deckbox holds it", async () => {
        await render();

        expect(itemFor("Box boxed").querySelector(".assign-stack__badge--locked")?.textContent?.trim()).toBe(
            "in the deckbox of Krenko Goblins"
        );
        expect(itemFor("Box claimed").querySelector(".assign-stack__badge--locked")?.textContent?.trim()).toBe(
            "claimed by Burn"
        );
    });

    it("sorts after the free stacks", async () => {
        await render();

        expect(items()[0].textContent).toContain("Box free");
    });

    it("cannot be picked", async () => {
        const wrapper = await render();

        itemFor("Box boxed").querySelector("button")?.click();
        await flushPromises();
        expect(wrapper.emitted("select")).toBeUndefined();

        itemFor("Box free").querySelector("button")?.click();
        await flushPromises();
        expect(wrapper.emitted("select")).toEqual([["free"]]);
    });
});
