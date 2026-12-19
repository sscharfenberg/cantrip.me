import { usePage } from "@inertiajs/vue3";
import { computed, ref, type ComputedRef, type Ref } from "vue";
import type { Composer } from "vue-i18n";
import { getI18n } from "@/i18n.ts";
import { useToast } from "Composables/useToast.ts";
import type { DeckAlert, DeckAlertGroup } from "Types/deckAlerts.ts";

export type UseDeckAlertsReturn = {
    /** The groups with every dismissed alert left out, and a group left empty left out with them. */
    groups: ComputedRef<DeckAlertGroup[]>;
    /** Whether a dismissal is on its way — the buttons wait for it. */
    busy: Ref<boolean>;
    dismiss: (alert: DeckAlert) => Promise<void>;
    /** Every alert showing, or those of one deck, by their ids. */
    dismissAll: (deckId?: string) => Promise<void>;
};

/**
 * Dismissing deck alerts, on the decks page (every deck) or the deck page (one deck as one group).
 *
 * A dismissal hides the alert at once and tells the server; should the server refuse, the alert
 * shows again and a toast says so. Hidden ids are kept here rather than written into the props,
 * so a partial reload of the page's props cannot bring a dismissed alert back.
 */
export function useDeckAlerts(source: () => DeckAlertGroup[]): UseDeckAlertsReturn {
    const page = usePage();
    const { addToast } = useToast();
    const hidden = ref<Set<string>>(new Set());
    const busy = ref(false);

    const groups = computed<DeckAlertGroup[]>(() =>
        source()
            .map(group => ({ ...group, alerts: group.alerts.filter(alert => !hidden.value.has(alert.id)) }))
            .filter(group => group.alerts.length > 0)
    );

    /** Hide the ids, send the request, show them again if it fails. */
    async function send(ids: string[], url: string, body?: object): Promise<void> {
        if (ids.length === 0 || busy.value) return;
        busy.value = true;
        hidden.value = new Set([...hidden.value, ...ids]);
        let ok = false;
        try {
            const response = await fetch(url, {
                method: "DELETE",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": page.props.csrfToken as string,
                    Accept: "application/json"
                },
                body: body === undefined ? undefined : JSON.stringify(body)
            });
            // An alert gone already (another tab dismissed it, the deck was deleted) is dismissed.
            ok = response.ok || response.status === 404;
        } catch {
            ok = false;
        }
        busy.value = false;
        if (!ok) {
            const shown = new Set(hidden.value);
            ids.forEach(id => shown.delete(id));
            hidden.value = shown;
            addToast((getI18n().global as unknown as Composer).t("pages.deck_alerts.errors.dismiss"), "error");
        }
    }

    async function dismiss(alert: DeckAlert): Promise<void> {
        await send([alert.id], `/api/deck-alerts/${alert.id}`);
    }

    async function dismissAll(deckId?: string): Promise<void> {
        const inScope = groups.value.filter(group => deckId === undefined || group.deck.id === deckId);
        const ids = inScope.flatMap(group => group.alerts.map(alert => alert.id));
        // By id: an alert stored after the page loaded is not dismissed unseen.
        await send(ids, "/api/deck-alerts", { ids });
    }

    return { groups, busy, dismiss, dismissAll };
}
