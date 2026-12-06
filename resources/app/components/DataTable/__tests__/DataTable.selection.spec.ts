import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { routerMock } from "@/test/inertia.ts";
import type { TableResponse } from "Types/dataTable";
import DataTable from "../DataTable.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

type Row = { id: string; name: string };

const response = (patch: Partial<TableResponse<Row>> = {}): TableResponse<Row> => ({
    rows: [
        { id: "1", name: "Lightning Bolt" },
        { id: "2", name: "Counterspell" }
    ],
    total: 60,
    page: 1,
    pageSize: 25,
    sort: { key: "name", direction: "asc" },
    search: "",
    filters: null,
    ...patch
});

/** Mount a selectable table and tick the first row. */
const withFirstRowSelected = async () => {
    const wrapper = mount(DataTable<Row>, {
        props: { columns: [{ key: "name", label: "Name" }], response: response(), selectable: true }
    });
    const box = wrapper.find<HTMLInputElement>("#dt-select-1");
    box.element.checked = true;
    await box.trigger("change");
    return wrapper;
};
const selectionBadge = (wrapper: Awaited<ReturnType<typeof withFirstRowSelected>>) =>
    wrapper.find(".dt-toolbar__selection");

describe("DataTable — selection", () => {
    it("keeps the selection on another page of the same rows", async () => {
        const wrapper = await withFirstRowSelected();
        expect(selectionBadge(wrapper).exists()).toBe(true);

        await wrapper.setProps({ response: response({ page: 2, rows: [{ id: "3", name: "Dark Ritual" }] }) });

        expect(selectionBadge(wrapper).exists()).toBe(true);
    });

    it("clears it when the same page comes back with other rows, as after a mass move or delete", async () => {
        const wrapper = await withFirstRowSelected();

        await wrapper.setProps({ response: response({ rows: [{ id: "2", name: "Counterspell" }] }) });

        expect(selectionBadge(wrapper).exists()).toBe(false);
    });

    it("clears it when the same rows come back with another total, as after a delete on another page", async () => {
        const wrapper = await withFirstRowSelected();

        await wrapper.setProps({ response: response({ total: 58 }) });

        expect(selectionBadge(wrapper).exists()).toBe(false);
    });

    it("keeps it when the same page comes back with the same rows, as after an amount change", async () => {
        const wrapper = await withFirstRowSelected();

        await wrapper.setProps({ response: response() });

        expect(selectionBadge(wrapper).exists()).toBe(true);
    });

    it("clears it for another search, even on another page", async () => {
        const wrapper = await withFirstRowSelected();

        await wrapper.setProps({ response: response({ page: 2, search: "bolt" }) });

        expect(selectionBadge(wrapper).exists()).toBe(false);
    });

    it("stops listening to the router once it is gone", async () => {
        const wrapper = await withFirstRowSelected();
        const removers = routerMock.on.mock.results.map(result => result.value as ReturnType<typeof vi.fn>);

        wrapper.unmount();

        expect(removers).toHaveLength(2);
        removers.forEach(remove => expect(remove).toHaveBeenCalledOnce());
    });
});
