// @vitest-environment node

import { beforeEach, describe, expect, it } from "vitest";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import type { DeckHistoryEvent } from "Types/deckHistory.ts";
import { localDay, useDeckHistory } from "../useDeckHistory.ts";

const URL = "/api/decks/deck-1/history";
/** Local timestamps (no offset), so the day they fall on is the same in every time zone. */
const event = (id: number, createdAt: string, batch = `batch-${id}`): DeckHistoryEvent => ({
    id,
    batch,
    kind: "quantity",
    card: { oracle_card_id: "o", name: `Card ${id}` },
    quantity: 1,
    details: { zone: "main" },
    created_at: createdAt
});

let fetchMock: FetchMock;

describe("useDeckHistory", () => {
    beforeEach(() => {
        fetchMock = installFetchMock();
    });

    it("loads the newest page and groups it by day and change, each change in the order it wrote", async () => {
        fetchMock.json(URL, {
            events: [
                event(4, "2026-12-19T20:00:00", "b"),
                event(3, "2026-12-19T20:00:00", "b"),
                event(2, "2026-12-19T08:00:00"),
                event(1, "2026-12-18T23:59:00")
            ],
            next_before: null
        });
        const history = useDeckHistory(() => "deck-1");

        await history.load();

        expect(fetchMock.lastCall()?.url).toBe(URL);
        expect(history.days.value.map(day => [day.day, day.batches.map(batch => batch.events.map(e => e.id))])).toEqual(
            [
                ["2026-12-19", [[3, 4], [2]]],
                ["2026-12-18", [[1]]]
            ]
        );
        expect(history.hasMore.value).toBe(false);
    });

    it("loads the next page below the last entry, a change split across pages joined again", async () => {
        fetchMock.on(URL, call =>
            Response.json(
                call.url === URL
                    ? {
                          events: [event(3, "2026-12-19T20:00:00"), event(2, "2026-12-19T19:00:00", "b")],
                          next_before: 2
                      }
                    : { events: [event(1, "2026-12-19T19:00:00", "b")], next_before: null }
            )
        );
        const history = useDeckHistory(() => "deck-1");
        await history.load();
        expect(history.hasMore.value).toBe(true);

        await history.loadMore();

        expect(fetchMock.lastCall()?.url).toBe(`${URL}?before=2`);
        expect(history.days.value[0].batches.map(batch => batch.events.map(e => e.id))).toEqual([[3], [1, 2]]);
        expect(history.hasMore.value).toBe(false);
    });

    it("loads nothing more once the last page is in", async () => {
        fetchMock.json(URL, { events: [event(1, "2026-12-19T10:00:00")], next_before: null });
        const history = useDeckHistory(() => "deck-1");
        await history.load();

        await history.loadMore();

        expect(fetchMock.calls).toHaveLength(1);
    });

    it("says so when the history cannot be loaded and keeps what it had", async () => {
        fetchMock.status(URL, 500);
        const history = useDeckHistory(() => "deck-1");

        await history.load();

        expect(history.failed.value).toBe(true);
        expect(history.loading.value).toBe(false);
        expect(history.events.value).toEqual([]);
    });
});

describe("localDay", () => {
    it("names the reader's own day, zero-padded", () => {
        expect(localDay("2026-03-04T05:06:00")).toBe("2026-03-04");
    });
});
