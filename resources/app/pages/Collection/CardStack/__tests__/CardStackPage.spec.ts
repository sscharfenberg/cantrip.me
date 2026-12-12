import { type VueWrapper, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { routerMock } from "@/test/inertia.ts";
import CardStackPage from "../CardStackPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const EDIT_URL = "/collection/cardstack/s1/edit?return=%2Fcollection%3Fsearch%3Dsol%2Bring";

const cardStack = (claims: { deck_id: string; deck_name: string }[] = []) => ({
    id: "s1",
    amount: 2,
    language: "en",
    condition: "",
    finish: "nonfoil",
    container_id: "c1",
    proxy: false,
    claims,
    default_card: {
        id: "p1",
        name: "Sol Ring",
        card_image_0: "/card-images/lea/p1.jpg",
        card_image_1: null,
        artist: "Mark Tedin",
        cn: "269",
        owned: null,
        finishes: ["nonfoil"],
        set: { name: "Limited Edition Alpha", code: "lea", path: null },
        available_langs: ["en"]
    }
});

const render = (props: Record<string, unknown> = {}) => {
    history.replaceState(null, "", EDIT_URL);
    return mount(CardStackPage, {
        props: {
            container: null,
            containers: [{ id: "c1", name: "Binder" }],
            conditions: ["near_mint"],
            finishes: ["nonfoil", "foil"],
            languages: ["en"],
            cardStack: cardStack(),
            ...props
        },
        attachTo: document.body
    });
};

afterEach(() => history.replaceState(null, "", "/"));

describe("CardStackPage — where saving an edit leads", () => {
    it("sends the page the edit was opened from along with the save", () => {
        const input = render({ returnTo: "/collection?search=sol+ring" }).find('input[type="hidden"][name="return"]');

        expect(input.exists()).toBe(true);
        expect((input.element as HTMLInputElement).value).toBe("/collection?search=sol+ring");
    });

    it("sends none when the edit was opened directly, so the save goes to the container", () => {
        expect(render({ returnTo: null }).find('input[name="return"]').exists()).toBe(false);
    });

    it("unclaims back onto this edit page, which keeps the page it was opened from", async () => {
        const wrapper = render({
            returnTo: "/collection?search=sol+ring",
            cardStack: cardStack([{ deck_id: "d1", deck_name: "Krenko" }])
        });

        const button = wrapper.findAll("button").find(b => b.text().includes("pages.collection.claim_badge.unclaim"));
        await button!.trigger("click");

        const url = new URL(routerMock.delete.mock.calls[0][0] as string, "http://x");
        expect(url.pathname).toBe("/collection/cardstack/s1/claims");
        expect(url.searchParams.get("return")).toBe(EDIT_URL);
    });
});

describe("CardStackPage — the amount of a stack a deck claims", () => {
    const krenko = [{ deck_id: "d1", deck_name: "Krenko" }];
    const amountInput = (wrapper: VueWrapper) => wrapper.find<HTMLInputElement>('input[name="amount"]').element;
    const stepButtons = (wrapper: VueWrapper) =>
        wrapper.findAll<HTMLButtonElement>(".form-group__button button").map(b => b.element);
    const pressPlus = async () => {
        window.dispatchEvent(new KeyboardEvent("keydown", { key: "+" }));
        await nextTick();
    };

    it("is read-only with its +/- off and says why", () => {
        const wrapper = render({ cardStack: cardStack(krenko) });

        expect(amountInput(wrapper).readOnly).toBe(true);
        expect(stepButtons(wrapper).map(b => b.disabled)).toEqual([true, true]);
        expect(wrapper.text()).toContain("pages.edit_card.amount_claimed");
    });

    it("is still sent with the save — read-only, not disabled — so the server sees it unchanged", () => {
        const wrapper = render({ cardStack: cardStack(krenko) });

        expect(amountInput(wrapper).disabled).toBe(false);
        expect(new FormData(wrapper.find("form").element).get("amount")).toBe("2");
    });

    it("ignores the + shortcut", async () => {
        const wrapper = render({ cardStack: cardStack(krenko) });

        await pressPlus();

        expect(amountInput(wrapper).value).toBe("2");
    });

    it("stays editable on a stack no deck claims", async () => {
        const wrapper = render({ cardStack: cardStack() });

        expect(amountInput(wrapper).readOnly).toBe(false);
        expect(stepButtons(wrapper).map(b => b.disabled)).toEqual([false, false]);
        expect(wrapper.text()).not.toContain("pages.edit_card.amount_claimed");
        await pressPlus();
        expect(amountInput(wrapper).value).toBe("3");
    });

    it("unlocks once an unclaim has reloaded the stack without claims", async () => {
        const wrapper = render({ cardStack: cardStack(krenko) });

        await wrapper.setProps({ cardStack: cardStack() });

        expect(amountInput(wrapper).readOnly).toBe(false);
        expect(stepButtons(wrapper).map(b => b.disabled)).toEqual([false, false]);
        expect(wrapper.text()).not.toContain("pages.edit_card.amount_claimed");
    });
});

describe("CardStackPage — the Enter shortcut", () => {
    const pressEnter = (on: EventTarget) =>
        on.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", bubbles: true, cancelable: true }));
    const save = (wrapper: VueWrapper) => wrapper.find<HTMLButtonElement>('button[name="redirect"][value="back"]');

    it("saves from a field of the form", () => {
        const wrapper = render();
        const click = vi.spyOn(save(wrapper).element, "click");

        pressEnter(wrapper.find('input[name="amount"]').element);

        expect(click).toHaveBeenCalledOnce();
    });

    it("leaves Enter on a button to that button", () => {
        const wrapper = render();
        const click = vi.spyOn(save(wrapper).element, "click");
        const other = wrapper.findAll("button").find(b => b.element !== save(wrapper).element);

        const notCancelled = pressEnter(other!.element);

        expect(click).not.toHaveBeenCalled();
        expect(notCancelled).toBe(true);
    });

    it("leaves Enter inside a dialog to the dialog", () => {
        const wrapper = render();
        const click = vi.spyOn(save(wrapper).element, "click");
        const dialog = document.body.appendChild(document.createElement("dialog"));
        const field = dialog.appendChild(document.createElement("input"));

        pressEnter(field);

        expect(click).not.toHaveBeenCalled();
        dialog.remove();
    });
});

describe("CardStackPage — the set filter", () => {
    const sets = [
        { code: "mh2", name: "Modern Horizons 2", path: null, year: 2021 },
        { code: "one", name: "Phyrexia: All Will Be One", path: null, year: 2023 }
    ];
    const KEY = "cardStack:setFilter";
    const renderAdd = (url: string, props: Record<string, unknown> = { sets, cardStack: undefined }) => {
        history.replaceState(null, "", url);
        return mount(CardStackPage, {
            props: {
                container: null,
                containers: [{ id: "c1", name: "Binder" }],
                conditions: ["near_mint"],
                finishes: ["nonfoil", "foil"],
                languages: ["en"],
                ...props
            },
            attachTo: document.body
        });
    };

    afterEach(() => sessionStorage.clear());

    it("picks the set the link names and keeps it for the next visit", () => {
        sessionStorage.setItem(KEY, "mh2");

        expect(renderAdd("/collection/add?set=one").text()).toContain("Phyrexia: All Will Be One [ONE]");
        expect(sessionStorage.getItem(KEY)).toBe("one");
    });

    it("keeps the stored set when the link names an unknown one", () => {
        sessionStorage.setItem(KEY, "mh2");

        expect(renderAdd("/collection/add?set=xyz").text()).toContain("Modern Horizons 2 [MH2]");
        expect(sessionStorage.getItem(KEY)).toBe("mh2");
    });

    it("leaves the stored set alone on the edit page", () => {
        sessionStorage.setItem(KEY, "mh2");

        renderAdd(EDIT_URL, { cardStack: cardStack() });

        expect(sessionStorage.getItem(KEY)).toBe("mh2");
    });
});
