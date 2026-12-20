<script setup lang="ts">
/**
 * One table of an API answer's fields on the API help pages: each field's
 * name, its JSON type and what it means, read from `{keyPrefix}.{field}`.
 */
defineProps<{
    /** Each field's name and JSON type, in the order the answer sends them. */
    fields: ReadonlyArray<readonly [string, string]>;
    /** The i18n key under which each field's meaning sits. */
    keyPrefix: string;
}>();
</script>

<template>
    <table class="dt__table help-table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.help.api.table.field") }}</th>
                <th>{{ $t("pages.help.api.table.type") }}</th>
                <th>{{ $t("pages.help.api.table.meaning") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="[field, type] in fields" :key="field">
                <td>
                    <code>{{ field }}</code>
                </td>
                <td>{{ type }}</td>
                <td>{{ $t(`${keyPrefix}.${field}`) }}</td>
            </tr>
        </tbody>
    </table>
</template>

<style scoped lang="scss">
@use "./help-table";
</style>
