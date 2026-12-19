import { describe, expect, it } from "vitest";
import { ref } from "vue";
import { DEFAULT_DECKS_PER_PAGE, pageSizeKey, useDeckFolderPaging } from "../useDeckFolderPaging.ts";

/** Deck ids 1…n, standing in for deck rows. */
const decks = (count: number): number[] => Array.from({ length: count }, (_, index) => index + 1);

describe("useDeckFolderPaging", () => {
    it("shows the first five decks until a size is picked", () => {
        const paging = useDeckFolderPaging("commander", decks(12));

        expect(DEFAULT_DECKS_PER_PAGE).toBe(5);
        expect(paging.pageSize.value).toBe(5);
        expect(paging.pagedDecks.value).toEqual([1, 2, 3, 4, 5]);
    });

    it("turns to another page", () => {
        const paging = useDeckFolderPaging("commander", decks(12));

        paging.setPage(3);

        expect(paging.page.value).toBe(3);
        expect(paging.pagedDecks.value).toEqual([11, 12]);
    });

    it("keeps a requested page inside the pages there are", () => {
        const paging = useDeckFolderPaging("commander", decks(12));

        paging.setPage(9);
        expect(paging.page.value).toBe(3);

        paging.setPage(0);
        expect(paging.page.value).toBe(1);
    });

    it("shows the last page when the list shrinks under the page shown", () => {
        const list = ref(decks(12));
        const paging = useDeckFolderPaging("commander", list);
        paging.setPage(3);

        list.value = decks(7);

        expect(paging.page.value).toBe(2);
        expect(paging.pagedDecks.value).toEqual([6, 7]);
    });

    it("remembers a picked size for its format only, starting over at page 1", () => {
        const commander = useDeckFolderPaging("commander", decks(30));
        commander.setPage(2);

        commander.setPageSize(20);

        expect(commander.page.value).toBe(1);
        expect(commander.pagedDecks.value).toHaveLength(20);
        expect(localStorage.getItem(pageSizeKey("commander"))).toBe("20");
        expect(useDeckFolderPaging("commander", decks(30)).pageSize.value).toBe(20);
        expect(useDeckFolderPaging("modern", decks(30)).pageSize.value).toBe(5);
    });

    it("ignores a size it does not offer, stored or picked", () => {
        localStorage.setItem(pageSizeKey("commander"), "7");
        const paging = useDeckFolderPaging("commander", decks(30));

        paging.setPageSize(15);

        expect(paging.pageSize.value).toBe(5);
        expect(localStorage.getItem(pageSizeKey("commander"))).toBe("7");
    });

    it("pages a folder only when it holds more decks than the smallest page", () => {
        expect(useDeckFolderPaging("commander", decks(5)).paginated.value).toBe(false);
        expect(useDeckFolderPaging("commander", decks(6)).paginated.value).toBe(true);
    });
});
