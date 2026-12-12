/** Owned and total cards of one completion view. */
export type SetProgress = {
    owned: number;
    total: number;
};

/** Which completion a page shows: the set as printed, or every paper printing. */
export type SetCompletionView = "set" | "master";

/** One row of the set completion list (`SetCompletionService::setsOf`). */
export type SetCompletionRow = {
    code: string;
    name: string;
    path: string | null;
    set_type: string;
    released_at: string | null;
    /** Null when Scryfall knows no printed size: the set view is then the master set. */
    set: SetProgress | null;
    master: SetProgress;
};

/** One printing on a set's completion page (`SetCompletionService::forSet`). */
export type SetCompletionPrinting = {
    id: string;
    name: string;
    collector_number: string;
    rarity: string;
    image: string | null;
    /** Copies the user owns, proxies excluded. */
    owned: number;
    proxies: number;
    /** Whether the printing is part of the set as printed. */
    in_set: boolean;
    /** Part of the set as printed, and no printing of its number is owned. */
    missing_in_set: boolean;
};

/** The set a completion page is about. */
export type SetCompletionSet = {
    code: string;
    name: string;
    path: string | null;
    set_type: string;
    released_at: string | null;
    printed_size: number | null;
};
