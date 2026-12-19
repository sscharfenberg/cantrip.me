/** One entry of a deck's history (DeckHistoryService::page). */
export type DeckHistoryKind = "quantity" | "zone" | "printing" | "plan" | "group" | "claims" | "role" | "created";

export interface DeckHistoryPlan {
    finish: string | null;
    language: string;
    proxy: boolean;
}

export interface DeckHistoryPrinting {
    set: string;
    number: string;
}

export interface DeckHistoryEvent {
    id: number;
    /** Entries of one change share a batch. */
    batch: string;
    kind: DeckHistoryKind;
    card: { oracle_card_id: string; name: string | null } | null;
    /** Copies the entry is about; signed for `quantity` and `claims`. */
    quantity: number | null;
    /** What the kind says beyond card and count — see DeckCardEventKind. */
    details: Record<string, unknown>;
    created_at: string | null;
}

export interface DeckHistoryPage {
    events: DeckHistoryEvent[];
    /** The entry id the next older page starts below, or null on the last page. */
    next_before: number | null;
}

/** The entries one change wrote, in the order it wrote them. */
export interface DeckHistoryBatch {
    id: string;
    created_at: string | null;
    events: DeckHistoryEvent[];
}

/** The changes of one day, newest first. */
export interface DeckHistoryDay {
    /** The local date, `YYYY-MM-DD`. */
    day: string;
    batches: DeckHistoryBatch[];
}
