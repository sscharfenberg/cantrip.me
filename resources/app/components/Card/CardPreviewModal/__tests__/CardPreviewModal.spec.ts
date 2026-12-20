import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import { setTestMessages } from "@/test/i18n.ts";
import type { CardPreview } from "Types/cardPreview";
import CardPreviewModal from "../CardPreviewModal.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

/** The printing the modal itself is about — ECL #145, the normal art. */
const MAIN_IMAGE = "/card-images/ecl/674960ce--0.jpg";
/** A different printing of the same oracle card — ECL #317, the showcase art. */
const SHOWCASE_IMAGE = "/card-images/ecl/68618675--0.jpg";
/** A third printing, so a two-row list can prove each row reads its own entry. */
const PROMO_IMAGE = "/card-images/pecl/145f10ab--0.jpg";

const payload = (): CardPreview =>
    ({
        name: "Hexing Squelcher",
        card_image_0: MAIN_IMAGE,
        card_image_1: null,
        set_code: "ecl",
        set_name: "Edge of Eternities: Clash",
        set_path: null,
        collector_number: "145",
        artist: "Matt Stewart",
        price: 1,
        scryfall_uri: null,
        produced_mana: null,
        is_game_changer: false,
        is_fast_mana: false,
        is_mld: false,
        legalities: [],
        rulings: [],
        collection: {
            same_printing: [{ container_name: "Binder", amount: 1, finish: "nonfoil", language: "en", proxy: false }],
            other_printings: [
                {
                    default_card_id: "showcase",
                    set_code: "ecl",
                    set_name: "Edge of Eternities: Clash",
                    set_path: null,
                    collector_number: "317",
                    card_image_0: SHOWCASE_IMAGE,
                    container_name: "Binder",
                    amount: 3,
                    finish: "nonfoil",
                    language: "en",
                    proxy: false
                },
                {
                    default_card_id: "promo",
                    set_code: "pecl",
                    set_name: "Promo",
                    set_path: null,
                    collector_number: "145p",
                    card_image_0: PROMO_IMAGE,
                    container_name: null,
                    amount: 1,
                    finish: "nonfoil",
                    language: "en",
                    proxy: false
                }
            ]
        }
    }) as unknown as CardPreview;

let http: FetchMock;

beforeEach(() => {
    http = installFetchMock();
});

afterEach(() => {
    document.body.innerHTML = "";
});

/** Modal.vue teleports into <body>, so assertions go through `document`. */
const open = async (body: CardPreview = payload()) => {
    http.json("/collection/cardstack/stack-1/preview", body);
    mount(CardPreviewModal, { props: { previewUrl: "/collection/cardstack/stack-1/preview" } });
    await flushPromises();
};

/** Thumbnail `src` values in the "other printings you own" list, in order. */
const thumbSrcs = (): (string | null)[] =>
    [...document.querySelectorAll(".cardstack-preview__copies-thumb")].map(img => img.getAttribute("src"));

describe("CardPreviewModal — other printings you own", () => {
    it("gives each row the thumbnail of the printing that row is about", async () => {
        // Regression: the row is labelled "[ECL] #317" from `entry`, so the
        // image beside it has to come from the same `entry` — not from the
        // card the modal is about, and not from a sibling row.
        await open();

        expect(thumbSrcs()).toEqual([SHOWCASE_IMAGE, PROMO_IMAGE]);
    });

    it("never falls back to the previewed card's own image", async () => {
        await open();

        expect(thumbSrcs()).not.toContain(MAIN_IMAGE);
    });

    it("keeps each row's label and thumbnail on the same printing", async () => {
        // The real invariant: within one row, the "[ECL] #317" text and the
        // image beside it must come from the same entry. Asserting them
        // together is what catches a drift between the two.
        await open();

        const rows = [...document.querySelectorAll(".cardstack-preview__copies--printings li")].map(li => ({
            label: li.querySelector(".cardstack-preview__copies-printing")?.textContent?.trim(),
            thumb: li.querySelector(".cardstack-preview__copies-thumb")?.getAttribute("src")
        }));

        expect(rows).toEqual([
            { label: "[ECL] #317", thumb: SHOWCASE_IMAGE },
            { label: "[PECL] #145p", thumb: PROMO_IMAGE }
        ]);
    });

    it("skips the thumbnail for a printing with no cached image", async () => {
        const body = payload();
        body.collection!.other_printings[0].card_image_0 = null;

        await open(body);

        expect(thumbSrcs()).toEqual([PROMO_IMAGE]);
    });

    it("renders the thumbnail inside a hover preview that escapes the dialog", async () => {
        // The modal is a native <dialog> opened with showModal(), which paints
        // in the top layer above every z-index — a preview teleported to <body>
        // would be invisible behind it.
        await open();

        const trigger = document.querySelector(".cardstack-preview__copies--printings .card-preview__trigger");

        expect(trigger).not.toBeNull();
        expect(trigger?.querySelector(".cardstack-preview__copies-thumb")).not.toBeNull();
    });
});

/** The text of the details row whose term is `term` (key echo: the i18n key). */
const detail = (term: string): string | undefined =>
    [...document.querySelectorAll(".cardstack-preview__details dt")]
        .find(dt => dt.textContent?.trim() === term)
        ?.nextElementSibling?.textContent?.replace(/\s+/gu, " ")
        .trim();

/** The Prices section's rows: the market's logo and currency, and the listing beside it. */
const markets = (): [string, string][] =>
    [...document.querySelectorAll(".cardstack-preview__prices dt")].map(dt => [
        `${dt.querySelector("use")!.getAttribute("xlink:href")} ${dt.querySelector('[aria-hidden="true"]')!.textContent!.trim()}`,
        dt.nextElementSibling!.textContent!.replace(/\s+/gu, " ").trim()
    ]);

const noPrices = { nonfoil: null, foil: null, etched: null };

describe("CardPreviewModal — the printing's flavor name", () => {
    /** The details list as label → value pairs. */
    const details = (): Record<string, string> =>
        Object.fromEntries(
            [...document.querySelectorAll(".cardstack-preview__details dt")].map(dt => [
                dt.textContent?.trim() ?? "",
                dt.nextElementSibling?.textContent?.trim() ?? ""
            ])
        );

    it("lists the name printed on this printing beside the card's", async () => {
        await open({ ...payload(), flavor_name: "Mermaid's Pendant" });

        expect(details()["components.card_preview.flavor_name"]).toBe("Mermaid's Pendant");
    });

    it("lists no flavor name for a printing without one", async () => {
        await open({ ...payload(), flavor_name: null });

        expect(Object.keys(details())).not.toContain("components.card_preview.flavor_name");
    });

    it("hands each other printing's flavor name to its thumbnail's hover preview", async () => {
        setTestMessages({ de: { components: { card_preview: { flavor_name_caption: "Flavor-Name: {name}" } } } });
        vi.useFakeTimers();
        try {
            const body = payload();
            body.collection!.other_printings[0].flavor_name = "Mermaid's Pendant";
            await open(body);

            document
                .querySelector(".cardstack-preview__copies .card-preview__trigger")!
                .dispatchEvent(new MouseEvent("mouseenter"));
            vi.advanceTimersByTime(400);
            await flushPromises();

            expect(document.querySelector(".card-preview__flavor-name")?.textContent?.trim()).toBe(
                "Flavor-Name: Mermaid's Pendant"
            );
        } finally {
            vi.useRealTimers();
        }
    });
});

describe("CardPreviewModal — prices", () => {
    beforeEach(() => {
        setTestMessages({
            de: {
                enums: { finishes: { nonfoil: "Normal", foil: "Foil", etched: "Geätzt" } },
                components: { card_preview: { prices: { finish: "{price} {finish}" } } }
            }
        });
    });

    it("lists each market in its own currency, the nonfoil price bare and the other finishes in brackets", async () => {
        await open({
            ...payload(),
            prices: {
                eur: { nonfoil: 15.31, foil: 41.12, etched: null },
                usd: { nonfoil: 17.5, foil: 44, etched: 60 }
            }
        });

        expect(markets()).toEqual([
            ["#cardmarket EUR", "15,31 € (41,12 € Foil)"],
            ["#tcgplayer USD", "17,50 $ (44,00 $ Foil, 60,00 $ Geätzt)"]
        ]);
    });

    it("names the market and its currency in the tooltip, and in words for a screen reader", async () => {
        await open({ ...payload(), prices: { eur: { ...noPrices, nonfoil: 1 }, usd: { ...noPrices, nonfoil: 1 } } });
        const labels = [...document.querySelectorAll(".cardstack-preview__prices dt")];

        expect(labels.map(dt => dt.getAttribute("data-tooltip"))).toEqual([
            "components.card_preview.prices.cardmarket",
            "components.card_preview.prices.tcgplayer"
        ]);
        expect(labels.map(dt => dt.querySelector(".sr-only")!.textContent)).toEqual([
            "components.card_preview.prices.cardmarket",
            "components.card_preview.prices.tcgplayer"
        ]);
    });

    it("lists a printing without a nonfoil price by its finishes alone", async () => {
        await open({ ...payload(), prices: { eur: { ...noPrices, foil: 41.12 }, usd: noPrices } });

        expect(markets()).toEqual([["#cardmarket EUR", "41,12 € Foil"]]);
    });

    it("leaves out a market without a price, and the section when neither has one", async () => {
        await open({ ...payload(), prices: { eur: noPrices, usd: noPrices } });

        expect(document.querySelector(".cardstack-preview__prices")).toBeNull();
    });

    it("keeps a stack's own price in its details, and gives a card none there", async () => {
        const prices = { eur: { ...noPrices, nonfoil: 15.31 }, usd: noPrices };
        await open({ ...payload(), finish: "foil", price: 31.12, prices });
        expect(detail("form.fields.price")).toBe("31,12 €");

        document.body.innerHTML = "";
        await open({ ...payload(), price: 15.31, prices });
        expect(detail("form.fields.price")).toBeUndefined();
    });
});

describe("CardPreviewModal — what your copies are", () => {
    /** The copy markers of the "in your collection" rows, one list per row. */
    const markers = (): string[][] =>
        [...document.querySelectorAll(".cardstack-preview__copies--same li")].map(row =>
            [...row.querySelectorAll(".deck-copies__marker")].map(marker =>
                [...marker.classList]
                    .find(c => c.startsWith("deck-copies__marker--"))!
                    .replace("deck-copies__marker--", "")
            )
        );

    it("marks foil, etched, proxy and foreign-language rows, and leaves a plain English nonfoil unmarked", async () => {
        const row = (finish: string, language = "en", proxy = false) => ({
            container_name: "Binder",
            amount: 1,
            finish,
            language,
            proxy
        });
        await open({
            ...payload(),
            collection: {
                same_printing: [
                    row("nonfoil"),
                    row("foil"),
                    row("etched"),
                    row("nonfoil", "de"),
                    row("nonfoil", "en", true)
                ],
                other_printings: []
            }
        } as unknown as CardPreview);

        expect(markers()).toEqual([[], ["foil"], ["etched"], ["lang-de"], ["proxy"]]);
    });

    it("marks the rows of other printings too", async () => {
        const body = payload();
        body.collection!.other_printings[0] = {
            ...body.collection!.other_printings[0],
            finish: "foil",
            language: "ja",
            proxy: false
        };

        await open(body);

        const row = document.querySelector(".cardstack-preview__copies--printings li")!;
        expect(row.querySelector(".deck-copies__marker--foil")).not.toBeNull();
        expect(row.querySelector(".deck-copies__marker--lang-ja")).not.toBeNull();
    });
});

describe("CardPreviewModal — EDHREC", () => {
    /** The details list as label → value pairs. */
    const details = (): Record<string, string> =>
        Object.fromEntries(
            [...document.querySelectorAll(".cardstack-preview__details dt")].map(dt => [
                dt.textContent?.trim() ?? "",
                dt.nextElementSibling?.textContent?.trim() ?? ""
            ])
        );
    const links = (): { href: string | null; text: string; icon: string | null }[] =>
        [...document.querySelectorAll<HTMLAnchorElement>(".cardstack-preview__links a")].map(a => ({
            href: a.getAttribute("href"),
            text: a.textContent?.trim() ?? "",
            icon:
                a.querySelector("use")?.getAttribute("xlink:href") ??
                (a.querySelector("img.scryfall-logo") ? "scryfall-logo" : null)
        }));

    it("lists the card's EDHREC rank, grouped in the reader's language", async () => {
        await open({ ...payload(), edhrec_rank: 12345 });

        expect(details()["components.card_preview.edhrec_rank"]).toBe("#12.345");
    });

    it("lists no rank for a card EDHREC does not rank", async () => {
        await open({ ...payload(), edhrec_rank: null });

        expect(Object.keys(details())).not.toContain("components.card_preview.edhrec_rank");
    });

    it("links the card on Scryfall and on EDHREC, each with the site's logo", async () => {
        await open({
            ...payload(),
            scryfall_uri: "https://scryfall.com/card/ecl/145",
            edhrec_uri: "https://edhrec.com/route/?cc=Hexing+Squelcher"
        });

        expect(links()).toEqual([
            {
                href: "https://scryfall.com/card/ecl/145",
                text: "components.card_preview.scryfall",
                icon: "scryfall-logo"
            },
            {
                href: "https://edhrec.com/route/?cc=Hexing+Squelcher",
                text: "components.card_preview.edhrec",
                icon: expect.stringContaining("edhrec")
            }
        ]);
    });

    it("offers no link where Scryfall names none", async () => {
        await open({ ...payload(), scryfall_uri: null, edhrec_uri: null });

        expect(document.querySelector(".cardstack-preview__links")).toBeNull();
    });
});

describe("CardPreviewModal — Oracle text", () => {
    const TAP = { path: "/symbol/T.svg", english: "tap this permanent" };
    const GREEN = { path: "/symbol/G.svg", english: "one green mana" };

    /** The classes of a column's children, in order. */
    const column = (selector: string): string[] =>
        [...document.querySelector(selector)!.children].map(child => child.classList[0]);

    it("shows the text under its headline beside the image, after the details, and the links below the image", async () => {
        await open({
            ...payload(),
            scryfall_uri: "https://scryfall.com/card/ecl/145",
            edhrec_uri: "https://edhrec.com/route/?cc=Hexing+Squelcher",
            oracle_text: [{ face: 0, name: "Hexing Squelcher", text: "Ward {2}" }],
            symbols: {}
        });

        expect(column(".cardstack-preview__card")).toEqual(["face-image", "cardstack-preview__links"]);
        expect(document.querySelectorAll(".cardstack-preview__links a")).toHaveLength(2);
        const last = document.querySelector(".cardstack-preview .col")!.lastElementChild!;
        expect(last.querySelector("h4")?.textContent?.trim()).toBe("components.card_preview.oracle_text");
        expect(last.querySelector(".cardstack-preview__oracle")?.textContent).toContain("Ward");
    });

    it("draws the symbols the server knows, keeps any other notation as text and sets reminder text in italics", async () => {
        await open({
            ...payload(),
            oracle_text: [{ face: 0, name: "Llanowar Elves", text: "{T}: Add {G}.\nPay {Z}. (Reminder {T})" }],
            symbols: { "{T}": TAP, "{G}": GREEN }
        });

        const lines = [...document.querySelectorAll(".cardstack-preview__oracle-line")];
        expect(lines).toHaveLength(2);
        expect(
            [...lines[0].querySelectorAll("img")].map(img => [img.getAttribute("src"), img.getAttribute("alt")])
        ).toEqual([
            ["/symbol/T.svg", "tap this permanent"],
            ["/symbol/G.svg", "one green mana"]
        ]);
        expect(lines[0].textContent).toBe(": Add .");
        expect(lines[1].textContent).toBe("Pay {Z}. (Reminder )");
        expect([...lines[1].querySelectorAll("em")].map(em => em.textContent)).toEqual(["(Reminder ", ")"]);
        expect(lines[1].querySelector("em + img")?.getAttribute("src")).toBe("/symbol/T.svg");
    });

    it("names each face of a card with several, and not the face of a card with one", async () => {
        await open({
            ...payload(),
            oracle_text: [
                { face: 0, name: "Fire", text: "Fire deals 2 damage." },
                { face: 1, name: "Ice", text: "Draw a card." }
            ],
            symbols: {}
        });

        expect(
            [...document.querySelectorAll(".cardstack-preview__oracle-name")].map(name => name.textContent)
        ).toEqual(["Fire", "Ice"]);

        document.body.innerHTML = "";
        await open({ ...payload(), oracle_text: [{ face: 0, name: "Hexing Squelcher", text: "Ward {2}" }], symbols: {} });

        expect(document.querySelector(".cardstack-preview__oracle-name")).toBeNull();
    });

    it("shows no text for a card without any", async () => {
        await open({ ...payload(), oracle_text: [], symbols: {} });

        expect(document.querySelector(".cardstack-preview__oracle")).toBeNull();
    });
    describe("on a double-faced card", () => {
        const delver = (): CardPreview => ({
            ...payload(),
            card_image_1: "/card-images/isd/delver--1.jpg",
            oracle_text: [
                { face: 0, name: "Delver of Secrets", text: "At the beginning of your upkeep, look at the top card." },
                { face: 1, name: "Insectile Aberration", text: "Flying" }
            ],
            symbols: {}
        });
        /** The names of the faces whose text is tinted as the one shown. */
        const tinted = (): (string | null | undefined)[] =>
            [...document.querySelectorAll(".cardstack-preview__oracle-face--visible")].map(
                face => face.querySelector(".cardstack-preview__oracle-name")?.textContent
            );

        it("tints the text of the face the image shows, and moves the tint when the image turns", async () => {
            await open(delver());

            expect(tinted()).toEqual(["Delver of Secrets"]);

            (document.querySelector(".face-image__flip") as HTMLButtonElement).click();
            await flushPromises();
            expect(tinted()).toEqual(["Insectile Aberration"]);

            document.querySelector(".face-image")!.dispatchEvent(new Event("transitionend"));
            (document.querySelector(".face-image__flip") as HTMLButtonElement).click();
            await flushPromises();
            expect(tinted()).toEqual(["Delver of Secrets"]);
        });

        it("tints the shown face by its index, not by its place in the list", async () => {
            await open({ ...delver(), oracle_text: [...delver().oracle_text].reverse() });

            expect(tinted()).toEqual(["Delver of Secrets"]);
        });

        it("tints no face of a card whose image has one side, such as a split card", async () => {
            await open({
                ...payload(),
                oracle_text: [
                    { face: 0, name: "Fire", text: "Fire deals 2 damage." },
                    { face: 1, name: "Ice", text: "Draw a card." }
                ],
                symbols: {}
            });

            expect(document.querySelector(".cardstack-preview__oracle-face--turnable")).toBeNull();
            expect(document.querySelector(".cardstack-preview__oracle-face--visible")).toBeNull();
        });
    });
});
