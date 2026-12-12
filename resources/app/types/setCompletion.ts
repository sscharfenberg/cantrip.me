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
    /** Null when the set has no main set: the main set view is then the master set. */
    set: SetProgress | null;
    master: SetProgress;
    /** What the user's copies of the set are worth, in their currency; proxies count 0. */
    value: number;
};

/** One printing on a set's completion page (`SetCompletionService::forSet`). */
export type SetCompletionPrinting = {
    id: string;
    name: string;
    collector_number: string;
    rarity: string;
    image: string | null;
    /** The back face of a double-faced card. */
    image_back: string | null;
    /** Copies the user owns, proxies excluded. */
    owned: number;
    proxies: number;
    /** Whether the printing is part of the main set. */
    in_set: boolean;
    /** Part of the main set, and no printing of its number is owned. */
    missing_in_set: boolean;
};

/** The set a completion page is about. */
export type SetCompletionSet = {
    code: string;
    name: string;
    path: string | null;
    set_type: string;
    released_at: string | null;
};
