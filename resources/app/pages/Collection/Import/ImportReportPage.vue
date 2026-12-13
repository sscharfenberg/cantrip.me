<script setup lang="ts">
/******************************************************************************
 * The report of the user's last collection import: what was imported,
 * merged and skipped, row by row. The server keeps it until the next import,
 * so a reload shows it again.
 *****************************************************************************/
import { Head, Link } from "@inertiajs/vue3";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import { useFormatting } from "Composables/useFormatting";
defineProps<{
    report: {
        imported: number;
        merged: number;
        skipped: number;
        skipped_rows: Array<{ row: number; name: string; reason: string }>;
        source: string;
        /** The container picked on the form, null when there was none. */
        container: { id: string; name: string } | null;
    };
}>();
const { formatDecimals } = useFormatting();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    { labelKey: "pages.collection.link", href: "/collection", icon: "collection" },
    { labelKey: "pages.import.link", href: "/collection/import" },
    { labelKey: "pages.import.report.link" }
]);
</script>

<template>
    <Head
        ><title>{{ $t("pages.import.report.title") }}</title></Head
    >
    <headline>
        <icon name="upload" :size="3" />
        {{ $t("pages.import.report.title") }}
    </headline>
    <paragraph>
        {{ $t("pages.import.report.source", { source: $t(`pages.import.sources.${report.source}`) }) }}
        <template v-if="report.container">
            <br />{{ $t("pages.import.report.into_container", { name: report.container.name }) }}
        </template>
    </paragraph>
    <paragraph>
        {{ $t("pages.import.results.imported", { count: formatDecimals(report.imported) }) }}<br />
        {{ $t("pages.import.results.merged", { count: formatDecimals(report.merged) }) }}
        <template v-if="report.skipped > 0">
            <br />{{ $t("pages.import.results.skipped", { count: formatDecimals(report.skipped) }) }}
        </template>
    </paragraph>
    <table v-if="report.skipped_rows.length > 0" class="dt__table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.import.results.skipped_table.row") }}</th>
                <th>{{ $t("pages.import.results.skipped_table.name") }}</th>
                <th>{{ $t("pages.import.results.skipped_table.reason") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="row in report.skipped_rows" :key="row.row">
                <td>{{ row.row }}</td>
                <td>{{ row.name }}</td>
                <td>{{ $t(`pages.import.results.reasons.${row.reason}`) }}</td>
            </tr>
        </tbody>
    </table>
    <div class="actions">
        <Link v-if="report.container" class="btn-primary" :href="`/containers/${report.container.id}`">
            <icon name="storage" />
            {{ $t("pages.import.report.open_container", { name: report.container.name }) }}
        </Link>
        <Link v-else class="btn-primary" href="/collection">
            <icon name="collection" />
            {{ $t("pages.import.report.open_collection") }}
        </Link>
        <Link class="btn-default" href="/collection/import">
            <icon name="upload" />
            {{ $t("pages.import.results.import_another") }}
        </Link>
    </div>
</template>

<style lang="scss" scoped>
.dt__table {
    margin: 1lh 0;
}

.actions {
    display: flex;
    flex-wrap: wrap;

    gap: 0.5rem;
}
</style>
