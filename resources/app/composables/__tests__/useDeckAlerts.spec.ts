// @vitest-environment node

import { beforeEach, describe, expect, it, vi } from "vitest";
import { ref } from "vue";
import { setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { DeckAlert, DeckAlertGroup } from "Types/deckAlerts.ts";
import { useDeckAlerts } from "../useDeckAlerts.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({
    getI18n: () => ({ global: { t: (key: string) => `t:${key}` } })
}));

const clearToasts = (): void => {
    const { activeToasts, removeToast } = useToast();
    [...activeToasts.value].forEach(toast => removeToast(toast.id));
};
const toasts = () => useToast().activeToasts.value.map(({ type, message }) => ({ type, message }));

let answer: () => Promise<Response>;
const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>(() => answer());
const status = (code: number) => () => Promise.resolve(new Response(code === 204 ? null : "{}", { status: code }));

const alert = (id: string): DeckAlert => ({
    id,
    kind: "banned",
    format: "commander",
    card: { oracle_card_id: `oracle-${id}`, name: `Card ${id}`, image: null },
    created_at: null
});
const source = ref<DeckAlertGroup[]>([]);
const ids = (groups: DeckAlertGroup[]) => groups.map(group => [group.deck.id, group.alerts.map(a => a.id)]);

describe("useDeckAlerts", () => {
    beforeEach(() => {
        clearToasts();
        setPageProps({ csrfToken: "test-csrf-token" });
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        answer = status(204);
        source.value = [
            { deck: { id: "deck-a", name: "A" }, alerts: [alert("1"), alert("2")] },
            { deck: { id: "deck-b", name: "B" }, alerts: [alert("3")] }
        ];
    });

    it("dismisses one alert: hides it, sends the CSRF token, and a group left empty goes too", async () => {
        const { groups, dismiss } = useDeckAlerts(() => source.value);

        await dismiss(alert("3"));

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe("/api/deck-alerts/3");
        expect(init.method).toBe("DELETE");
        expect((init.headers as Record<string, string>)["X-CSRF-TOKEN"]).toBe("test-csrf-token");
        expect(ids(groups.value)).toEqual([["deck-a", ["1", "2"]]]);
        expect(toasts()).toEqual([]);
    });

    it("hides the alert before the server answers", async () => {
        let resolve: (response: Response) => void = () => {};
        answer = () => new Promise(r => (resolve = r));
        const { groups, busy, dismiss } = useDeckAlerts(() => source.value);

        const pending = dismiss(alert("1"));

        expect(ids(groups.value)).toEqual([
            ["deck-a", ["2"]],
            ["deck-b", ["3"]]
        ]);
        expect(busy.value).toBe(true);
        resolve(new Response(null, { status: 204 }));
        await pending;
        expect(busy.value).toBe(false);
    });

    it("shows the alert again with a toast when the server refuses", async () => {
        answer = status(500);
        const { groups, dismiss } = useDeckAlerts(() => source.value);

        await dismiss(alert("1"));

        expect(ids(groups.value)).toEqual([
            ["deck-a", ["1", "2"]],
            ["deck-b", ["3"]]
        ]);
        expect(toasts()).toEqual([{ type: "error", message: "t:pages.deck_alerts.errors.dismiss" }]);
    });

    it("shows it again when the request never arrives", async () => {
        answer = () => Promise.reject(new TypeError("offline"));
        const { groups, dismiss } = useDeckAlerts(() => source.value);

        await dismiss(alert("3"));

        expect(ids(groups.value)).toEqual([
            ["deck-a", ["1", "2"]],
            ["deck-b", ["3"]]
        ]);
    });

    it("counts an alert the server no longer has as dismissed", async () => {
        answer = status(404);
        const { groups, dismiss } = useDeckAlerts(() => source.value);

        await dismiss(alert("3"));

        expect(ids(groups.value)).toEqual([["deck-a", ["1", "2"]]]);
        expect(toasts()).toEqual([]);
    });

    it("dismisses every alert showing, by their ids", async () => {
        const { groups, dismissAll } = useDeckAlerts(() => source.value);

        await dismissAll();

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe("/api/deck-alerts");
        expect(JSON.parse(init.body as string)).toEqual({ ids: ["1", "2", "3"] });
        expect(groups.value).toEqual([]);
    });

    it("dismisses one deck's alerts by their ids and leaves the others", async () => {
        const { groups, dismissAll } = useDeckAlerts(() => source.value);

        await dismissAll("deck-a");

        expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toEqual({ ids: ["1", "2"] });
        expect(ids(groups.value)).toEqual([["deck-b", ["3"]]]);
    });

    it("keeps a dismissed alert hidden when the page's props reload with it", async () => {
        const { groups, dismiss } = useDeckAlerts(() => source.value);
        await dismiss(alert("1"));

        source.value = [{ deck: { id: "deck-a", name: "A" }, alerts: [alert("1"), alert("2")] }];

        expect(ids(groups.value)).toEqual([["deck-a", ["2"]]]);
    });

    it("sends nothing while a dismissal is on its way", async () => {
        answer = () => new Promise(() => {});
        const { dismiss } = useDeckAlerts(() => source.value);

        void dismiss(alert("1"));
        await dismiss(alert("2"));

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});
