import { describe, expect, it } from "vitest";
import { ref } from "vue";
import { DEFAULT_DECKS_PER_PAGE, pageSizeKey, useDeckFolderPaging } from "../useDeckFolderPaging.ts";

/** Deck ids 1…n, standing in for deck rows. */
const decks = (count: number): number[] => Array.from({ length: count }, (_, index) => index + 1);

describe("useDeckFolderPaging", () => {
    it("shows the first ten decks until a size is picked", () => {
        const paging = useDeckFolderPaging("commander", decks(25));

        expect(DEFAULT_DECKS_PER_PAGE).toBe(10);
        expect(paging.pageSize.value).toBe(10);
        expect(paging.pagedDecks.value).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
    });

    it("turns to another page", () => {
        const paging = useDeckFolderPaging("commander", decks(25));

        paging.setPage(3);

        expect(paging.page.value).toBe(3);
        expect(paging.pagedDecks.value).toEqual([21, 22, 23, 24, 25]);
    });

    it("keeps a requested page inside the pages there are", () => {
        const paging = useDeckFolderPaging("commander", decks(25));

        paging.setPage(9);
        expect(paging.page.value).toBe(3);

        paging.setPage(0);
        expect(paging.page.value).toBe(1);
    });

    it("shows the last page when the list shrinks under the page shown", () => {
        const list = ref(decks(25));
        const paging = useDeckFolderPaging("commander", list);
        paging.setPage(3);

        list.value = decks(12);

        expect(paging.page.value).toBe(2);
        expect(paging.pagedDecks.value).toEqual([11, 12]);
    });

    it("goes to the page it is given with a new size, which keeps the user's place", () => {
        const paging = useDeckFolderPaging("commander", decks(30));
        paging.setPage(3);

        // Decks 21–30 at 10; the pager names page 5 at 5, which starts with deck 21.
        paging.setPageSize(5, 5);

        expect(paging.page.value).toBe(5);
        expect(paging.pagedDecks.value).toEqual([21, 22, 23, 24, 25]);
    });

    it("keeps that page inside the pages there are at the new size", () => {
        const paging = useDeckFolderPaging("commander", decks(30));

        paging.setPageSize(20, 9);

        expect(paging.page.value).toBe(2);
    });

    it("remembers a picked size for its format only", () => {
        const commander = useDeckFolderPaging("commander", decks(30));

        commander.setPageSize(20, 1);

        expect(commander.pagedDecks.value).toHaveLength(20);
        expect(localStorage.getItem(pageSizeKey("commander"))).toBe("20");
        expect(useDeckFolderPaging("commander", decks(30)).pageSize.value).toBe(20);
        expect(useDeckFolderPaging("modern", decks(30)).pageSize.value).toBe(10);
    });

    it("ignores a size it does not offer, stored or picked", () => {
        localStorage.setItem(pageSizeKey("commander"), "7");
        const paging = useDeckFolderPaging("commander", decks(30));

        paging.setPageSize(15, 1);

        expect(paging.pageSize.value).toBe(10);
        expect(localStorage.getItem(pageSizeKey("commander"))).toBe("7");
    });

    it("pages a folder only when it holds more decks than the smallest page", () => {
        expect(useDeckFolderPaging("commander", decks(5)).paginated.value).toBe(false);
        expect(useDeckFolderPaging("commander", decks(6)).paginated.value).toBe(true);
    });
});
