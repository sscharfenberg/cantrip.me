import type { ComputedRef, MaybeRefOrGetter } from "vue";
import { computed, ref, toValue } from "vue";

/** The page sizes a format folder offers. */
export const DECKS_PER_PAGE_OPTIONS: readonly number[] = [5, 10, 20];
/** A folder's page size until the user picks one. */
export const DEFAULT_DECKS_PER_PAGE = 10;

/** Each folder keeps its own size, by format. */
export const pageSizeKey = (format: string): string => `cantrip:decks:page-size:${format}`;

const readPageSize = (format: string): number => {
    try {
        const stored = Number(localStorage.getItem(pageSizeKey(format)));
        return DECKS_PER_PAGE_OPTIONS.includes(stored) ? stored : DEFAULT_DECKS_PER_PAGE;
    } catch {
        return DEFAULT_DECKS_PER_PAGE;
    }
};

const writePageSize = (format: string, size: number): void => {
    try {
        localStorage.setItem(pageSizeKey(format), String(size));
    } catch {
        /* storage unavailable — the size lasts for this page only */
    }
};

/** Return type of {@link useDeckFolderPaging}. */
export type UseDeckFolderPagingReturn<T> = {
    /** The page shown (1-based), kept inside the pages there are. */
    page: ComputedRef<number>;
    /** Decks per page. */
    pageSize: ComputedRef<number>;
    /** The decks of the page shown. */
    pagedDecks: ComputedRef<T[]>;
    /** Whether the folder holds more decks than the smallest page: only then is it paged. */
    paginated: ComputedRef<boolean>;
    setPage: (page: number) => void;
    /**
     * Pick a size of {@link DECKS_PER_PAGE_OPTIONS}, remember it for the format and go to `page`:
     * the page DataTablePagination names as holding the first deck on screen, so the user keeps their place.
     */
    setPageSize: (size: number, page: number) => void;
};

/**
 * Paging of one format folder's deck list. The page is not in the URL; the
 * page size is remembered per format in localStorage.
 *
 * @param format - The folder's format, keying its stored page size.
 * @param decks - The decks to page through (after the folder's filters).
 */
export function useDeckFolderPaging<T>(
    format: MaybeRefOrGetter<string>,
    decks: MaybeRefOrGetter<T[]>
): UseDeckFolderPagingReturn<T> {
    const size = ref(readPageSize(toValue(format)));
    const requestedPage = ref(1);

    const pageCount = computed(() => Math.max(1, Math.ceil(toValue(decks).length / size.value)));
    // A list that shrank (a filter, a deleted deck) shows its last page rather than an empty one.
    const page = computed(() => Math.min(requestedPage.value, pageCount.value));
    const pagedDecks = computed(() => toValue(decks).slice((page.value - 1) * size.value, page.value * size.value));
    const paginated = computed(() => toValue(decks).length > Math.min(...DECKS_PER_PAGE_OPTIONS));

    function setPage(target: number): void {
        requestedPage.value = Math.max(1, Math.min(pageCount.value, Math.trunc(target) || 1));
    }

    function setPageSize(newSize: number, target: number): void {
        if (!DECKS_PER_PAGE_OPTIONS.includes(newSize)) return;
        size.value = newSize;
        setPage(target);
        writePageSize(toValue(format), newSize);
    }

    return { page, pageSize: computed(() => size.value), pagedDecks, paginated, setPage, setPageSize };
}
