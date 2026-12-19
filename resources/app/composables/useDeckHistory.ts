import { computed, ref, type ComputedRef, type Ref } from "vue";
import type { DeckHistoryDay, DeckHistoryEvent, DeckHistoryPage } from "Types/deckHistory.ts";

export type UseDeckHistoryReturn = {
    events: Ref<DeckHistoryEvent[]>;
    /** The changes by local day, newest first; each change's entries in the order it wrote them. */
    days: ComputedRef<DeckHistoryDay[]>;
    /** Whether an older page is there to load. */
    hasMore: ComputedRef<boolean>;
    loading: Ref<boolean>;
    failed: Ref<boolean>;
    /** The newest page, from scratch. */
    load: () => Promise<void>;
    /** The next older page, below those loaded. */
    loadMore: () => Promise<void>;
};

/** `YYYY-MM-DD` of a timestamp in the reader's own time zone — a day is the reader's day. */
export const localDay = (iso: string): string => {
    const date = new Date(iso);
    const pad = (n: number): string => String(n).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};

/**
 * A deck's history (`GET /api/decks/{deck}/history`), loaded when the panel opens and a page at a
 * time after that, newest first. A page starts below the last entry loaded, so entries written
 * meanwhile neither repeat nor push one out.
 */
export function useDeckHistory(deckId: () => string): UseDeckHistoryReturn {
    const events = ref<DeckHistoryEvent[]>([]);
    const nextBefore = ref<number | null>(null);
    const loading = ref(false);
    const failed = ref(false);

    async function fetchPage(before: number | null): Promise<DeckHistoryPage | null> {
        loading.value = true;
        failed.value = false;
        try {
            const query = before === null ? "" : `?before=${before}`;
            const response = await fetch(`/api/decks/${deckId()}/history${query}`, {
                headers: { Accept: "application/json" }
            });
            if (!response.ok) throw new Error(String(response.status));
            return (await response.json()) as DeckHistoryPage;
        } catch {
            failed.value = true;
            return null;
        } finally {
            loading.value = false;
        }
    }

    async function load(): Promise<void> {
        const page = await fetchPage(null);
        if (page === null) return;
        events.value = page.events;
        nextBefore.value = page.next_before;
    }

    async function loadMore(): Promise<void> {
        if (nextBefore.value === null || loading.value) return;
        const page = await fetchPage(nextBefore.value);
        if (page === null) return;
        events.value = [...events.value, ...page.events];
        nextBefore.value = page.next_before;
    }

    const days = computed<DeckHistoryDay[]>(() => {
        const result: DeckHistoryDay[] = [];
        for (const event of events.value) {
            const day = event.created_at === null ? "" : localDay(event.created_at);
            let today = result[result.length - 1];
            if (!today || today.day !== day) {
                today = { day, batches: [] };
                result.push(today);
            }
            const batch = today.batches[today.batches.length - 1];
            if (batch && batch.id === event.batch) {
                batch.events.unshift(event);
            } else {
                today.batches.push({ id: event.batch, created_at: event.created_at, events: [event] });
            }
        }
        return result;
    });

    return { events, days, hasMore: computed(() => nextBefore.value !== null), loading, failed, load, loadMore };
}
