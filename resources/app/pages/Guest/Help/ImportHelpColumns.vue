<script setup lang="ts">
/**
 * The columns one CSV import reads, as its mapper lists them
 * (`readColumns()`): the header, whether the file must have it, and what it
 * becomes in cantrip.me.
 */
export type ImportColumn = {
    /** The header, lower case; the import compares headers ignoring case. */
    header: string;
    /** What the column becomes: a key of pages.help.import.fields. */
    field: string;
    required: boolean;
};
defineProps<{ columns: ImportColumn[] }>();
</script>

<template>
    <table class="dt__table help-table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.help.import.table.column") }}</th>
                <th>{{ $t("pages.help.import.table.required") }}</th>
                <th>{{ $t("pages.help.import.table.becomes") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="column in columns" :key="column.header">
                <td>
                    <code>{{ column.header }}</code>
                </td>
                <td>{{ $t(column.required ? "pages.help.import.table.yes" : "pages.help.import.table.no") }}</td>
                <td>{{ $t(`pages.help.import.fields.${column.field}`) }}</td>
            </tr>
        </tbody>
    </table>
</template>

<style scoped lang="scss">
.help-table {
    width: 100%;

    code {
        white-space: nowrap;
    }
}
</style>
