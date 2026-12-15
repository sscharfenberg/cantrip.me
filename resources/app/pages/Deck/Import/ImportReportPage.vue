<script setup lang="ts">
/******************************************************************************
 * The report of the user's last deck file import: the new deck, what went
 * into it, what was skipped and what landed in the main deck instead. The
 * server keeps it until the next import, so a reload shows it again.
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
        commanders: number;
        companion: number;
        skipped: number;
        skipped_rows: Array<{ row: number; name: string; reason: string }>;
        /** Rows whose role the deck's format has no slot for, imported as main-deck cards. */
        moved_rows: Array<{ row: number; name: string; reason: string }>;
        source: string;
        deck: { id: string; name: string };
    };
}>();
const { formatDecimals } = useFormatting();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    { labelKey: "pages.decks.link", href: "/decks", icon: "deck" },
    { labelKey: "pages.deck_import.link", href: "/decks/import" },
    { labelKey: "pages.deck_import.report.link" }
]);
</script>

<template>
    <Head
        ><title>{{ $t("pages.deck_import.report.title") }}</title></Head
    >
    <headline>
        <icon name="upload" :size="3" />
        {{ $t("pages.deck_import.report.title") }}
    </headline>
    <paragraph>
        {{ $t("pages.deck_import.report.deck", { name: report.deck.name }) }}<br />
        {{ $t("pages.deck_import.report.source", { source: $t(`pages.deck_import.sources.${report.source}`) }) }}
    </paragraph>
    <paragraph>
        {{ $t("pages.deck_import.results.imported", { count: formatDecimals(report.imported) }) }}
        <template v-if="report.commanders > 0">
            <br />{{ $t("pages.deck_import.results.commanders", { count: formatDecimals(report.commanders) }) }}
        </template>
        <template v-if="report.companion > 0"> <br />{{ $t("pages.deck_import.results.companion") }} </template>
        <template v-if="report.skipped > 0">
            <br />{{ $t("pages.deck_import.results.skipped", { count: formatDecimals(report.skipped) }) }}
        </template>
    </paragraph>
    <table v-if="report.skipped_rows.length > 0" class="dt__table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.deck_import.results.skipped_table.row") }}</th>
                <th>{{ $t("pages.deck_import.results.skipped_table.name") }}</th>
                <th>{{ $t("pages.deck_import.results.skipped_table.reason") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="row in report.skipped_rows" :key="row.row">
                <td>{{ row.row }}</td>
                <td>{{ row.name }}</td>
                <td>{{ $t(`pages.deck_import.results.reasons.${row.reason}`) }}</td>
            </tr>
        </tbody>
    </table>
    <template v-if="report.moved_rows.length > 0">
        <paragraph>
            {{ $t("pages.deck_import.results.moved", { count: formatDecimals(report.moved_rows.length) }) }}
        </paragraph>
        <table class="dt__table">
            <thead class="dt-head">
                <tr>
                    <th>{{ $t("pages.deck_import.results.skipped_table.row") }}</th>
                    <th>{{ $t("pages.deck_import.results.skipped_table.name") }}</th>
                    <th>{{ $t("pages.deck_import.results.skipped_table.reason") }}</th>
                </tr>
            </thead>
            <tbody class="dt-body">
                <tr v-for="row in report.moved_rows" :key="row.row">
                    <td>{{ row.row }}</td>
                    <td>{{ row.name }}</td>
                    <td>{{ $t(`pages.deck_import.results.moved_reasons.${row.reason}`) }}</td>
                </tr>
            </tbody>
        </table>
    </template>
    <paragraph v-if="report.skipped > 0 || report.moved_rows.length > 0">
        <Link class="text-link" href="/help/import#problems">{{ $t("pages.help.import.link_report") }}</Link>
    </paragraph>
    <div class="actions">
        <Link class="btn-primary" :href="`/decks/${report.deck.id}`">
            <icon name="deck" />
            {{ $t("pages.deck_import.results.go_to_deck") }}
        </Link>
        <Link class="btn-default" href="/decks/import">
            <icon name="upload" />
            {{ $t("pages.deck_import.results.import_another") }}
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
