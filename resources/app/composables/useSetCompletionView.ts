import type { Ref } from "vue";
import { ref } from "vue";
import { SET_COMPLETION_SORTS } from "@/utils/setCompletion.ts";
import type { SetCompletionSort } from "@/utils/setCompletion.ts";
import type { SetCompletionView } from "Types/setCompletion";

/** Return type of {@link useSetCompletionView}. */
export type UseSetCompletionViewReturn = {
    /** The main set, or the master set — shared by the list and every set page. */
    view: Ref<SetCompletionView>;
    /** The list's order. */
    sort: Ref<SetCompletionSort>;
    /** The list's search, kept while the app stays open so a set page's way back finds it again. */
    query: Ref<string>;
    setView: (value: SetCompletionView) => void;
    setSort: (value: SetCompletionSort) => void;
};

const VIEW_KEY = "cantrip:set-completion:view";
const SORT_KEY = "cantrip:set-completion:sort";
const VIEWS: readonly SetCompletionView[] = ["set", "master"];

const read = <T extends string>(key: string, allowed: readonly T[], fallback: T): T => {
    try {
        const stored = localStorage.getItem(key);
        return allowed.includes(stored as T) ? (stored as T) : fallback;
    } catch {
        return fallback;
    }
};

const write = (key: string, value: string): void => {
    try {
        localStorage.setItem(key, value);
    } catch {
        /* storage unavailable — the choice lasts for this page only */
    }
};

/** Module-level so the list and a set page show the same view. */
const view = ref<SetCompletionView>(read(VIEW_KEY, VIEWS, "set"));
const sort = ref<SetCompletionSort>(read(SORT_KEY, SET_COMPLETION_SORTS, "owned"));
const query = ref("");

/**
 * The set completion pages' view (main set or master set) and the
 * list's order, kept in localStorage, and the list's search.
 */
export const useSetCompletionView = (): UseSetCompletionViewReturn => ({
    view,
    sort,
    query,
    setView: (value: SetCompletionView): void => {
        view.value = value;
        write(VIEW_KEY, value);
    },
    setSort: (value: SetCompletionSort): void => {
        sort.value = value;
        write(SORT_KEY, value);
    }
});
