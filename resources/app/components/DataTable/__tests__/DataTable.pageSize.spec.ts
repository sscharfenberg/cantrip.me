import { mount } from "@vue/test-utils";
import { afterEach, describe, expect, it, vi } from "vitest";
import { routerMock } from "@/test/inertia.ts";
import type { TableResponse } from "Types/dataTable";
import DataTable from "../DataTable.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

type Row = { id: string; name: string };

const response: TableResponse<Row> = {
    rows: [{ id: "1", name: "Lightning Bolt" }],
    total: 1255,
    page: 3,
    pageSize: 50,
    sort: { key: "name", direction: "asc" },
    search: "bolt",
    filters: { lang: "de" }
};

describe("DataTable — page size", () => {
    afterEach(() => {
        window.history.replaceState(null, "", "/");
    });

    it("keeps the sort, the search and the filters, and stays on the rows on screen", () => {
        window.history.replaceState(null, "", "/collection?sort=name&dir=asc&search=bolt&lang=de&page=3");

        mount(DataTable<Row>, {
            props: { columns: [{ key: "name", label: "Name" }], response, baseUrl: "/collection" }
        })
            .findComponent({ name: "MonoSelect" })
            .vm.$emit("change", "25");

        // Rows 101–150 at 50 were on screen; at 25, row 101 opens page 5.
        expect(routerMock.get).toHaveBeenLastCalledWith(
            "/collection?sort=name&dir=asc&search=bolt&lang=de&page=5&pageSize=25",
            {},
            { preserveState: true, preserveScroll: true }
        );
    });
});
