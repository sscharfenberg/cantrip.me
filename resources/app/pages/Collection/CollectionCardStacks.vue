<script setup lang="ts">
import { router } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import CardStackAmountButtons from "@/pages/Collection/common/CardStackAmountButtons.vue";
import DeleteCardStackModal from "@/pages/Collection/common/DeleteCardStackModal.vue";
import UnclaimCardStackModal from "@/pages/Collection/common/UnclaimCardStackModal.vue";
import { withReturn } from "@/utils/returnPath.ts";
import ProxyBadge from "Components/Card/Badges/ProxyBadge.vue";
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import CardPreviewModal from "Components/Card/CardPreviewModal/CardPreviewModal.vue";
import CardStackClaimBadge from "Components/Collection/CardStackClaimBadge.vue";
import CardStackFilters from "Components/Collection/CardStackFilters.vue";
import DataTable from "Components/DataTable/DataTable.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { settleAmountChanges } from "Composables/useCardStackAmount.ts";
import { useFormatting } from "Composables/useFormatting";
import type { CardStackFilterOptions } from "Types/cardStackFilters";
import type { CollectionCardStackRow } from "Types/collectionCardStackRow";
import type { ColumnDef, TableResponse } from "Types/dataTable";
defineProps<{
    table: TableResponse<CollectionCardStackRow>;
    filterOptions: CardStackFilterOptions;
}>();
const { t } = useI18n();
const { formatPrice, formatDateTime } = useFormatting();
const columns = computed<ColumnDef<CollectionCardStackRow>[]>(() => [
    {
        key: "name",
        label: t("form.fields.name"),
        sortable: true,
        visibleInCard: true,
        cardPrimary: true,
        cellClass: "no-padding"
    },
    {
        key: "set_name",
        label: t("form.fields.set_name"),
        sortable: true,
        visibleInCard: true
    },
    {
        key: "container_name",
        label: t("form.fields.container_name"),
        sortable: true,
        visibleInCard: true
    },
    {
        key: "language",
        label: t("form.fields.language"),
        sortable: true,
        visibleInCard: true
    },
    {
        key: "amount",
        label: t("form.fields.qty"),
        sortable: true,
        width: "5rem",
        align: "right",
        visibleInCard: true
    },
    {
        key: "condition",
        label: t("form.fields.condition"),
        sortable: true,
        visibleInCard: true
    },
    {
        key: "finish",
        label: t("form.fields.finish"),
        sortable: true
    },
    {
        key: "price",
        label: t("form.fields.price"),
        sortable: true,
        align: "right"
    },
    {
        key: "total_price",
        label: t("form.fields.total_price"),
        sortable: true,
        align: "right",
        visibleInCard: true
    },
    {
        key: "updated_at",
        label: t("form.fields.updated_at"),
        sortable: true
    },
    {
        // Phase 2.5 — "Reserved for [deck]" badge. Server ships
        // `claims: StackClaim[]` per row. Column key matches the row
        // field (`claims`) so `ColumnDef`'s keyof-T constraint is
        // satisfied. Sorting maps to a `claim_count` correlated
        // subquery server-side — DESC clusters claimed rows at the
        // top (multi-claims first), ASC clusters unclaimed at the top.
        key: "claims",
        label: t("form.fields.claimed"),
        sortable: true,
        visibleInCard: true
    }
]);
/** Resolve the flag image URL for a given language code. */
const flagSrc = (lang: string): string => new URL(`../../assets/flags/${lang}.svg`, import.meta.url).href;
/** The card stack row currently targeted for deletion, or null when the modal is hidden. */
const deleteTarget = ref<CollectionCardStackRow | null>(null);
/** Open the delete confirmation modal for the given row. */
const openDeleteModal = (row: CollectionCardStackRow) => {
    deleteTarget.value = row;
};
/**
 * The claimed stack whose unclaim dialog is open, or null. The dialog
 * unclaims it from every deck and can move it to another container in
 * the same step; the server then redirects back here, search, filters
 * and page included.
 */
const unclaimTarget = ref<CollectionCardStackRow | null>(null);
/** Page props holding the page's sums, reloaded after each −/+ change is saved. */
const AMOUNT_TOTALS = ["stats"];
/**
 * Open the edit form for `id` — once any −/+ clicks still waiting are
 * saved, or the form would show the old amount and saving it undo them.
 */
const openEdit = async (id: string): Promise<void> => {
    await settleAmountChanges();
    router.visit(withReturn(`/collection/cardstack/${id}/edit`));
};
/** The card stack ID currently shown in the preview modal, or null when hidden. */
const previewId = ref<string | null>(null);
/** helper function for created/updated at dates */
const getTimeStamps = (created: string, updated?: string | null) => {
    let timestamp = formatDateTime(created);
    if (updated && updated !== created) {
        timestamp = `${t("form.fields.created_at")}: ${timestamp}<br />${t("form.fields.updated_at")}: ${formatDateTime(updated)}`;
    }
    return timestamp;
};
</script>

<template>
    <data-table :columns="columns" :response="table" :selectable="false" base-url="/collection">
        <template #filters="{ filters, setFilters }">
            <card-stack-filters
                :filters="filters"
                :options="filterOptions"
                storage-key="collection-filters-accordion-open"
                @change="setFilters"
            />
        </template>
        <template #header-updated_at>
            <icon
                name="calendar"
                :size="1"
                v-tooltip="$t('form.fields.created_at') + ' / ' + $t('form.fields.updated_at')"
            />
        </template>
        <template #cell-name="{ row }">
            <card-image-preview
                :src="row.card_image_0"
                :alt="row.name"
                :flavor-name="row.flavor_name"
                @preview="previewId = row.id"
            >
                {{ row.name }}
            </card-image-preview>
        </template>
        <template #cell-set_name="{ row }">
            <img
                v-if="row.set_path"
                :src="row.set_path"
                :alt="row.set_code"
                class="set"
                v-tooltip="`[${row.set_code.toUpperCase()}] ${row.set_name}`"
            />
        </template>
        <template #cell-container_name="{ row }">
            <template v-if="row.container_name">
                {{ row.container_name }}
            </template>
            <em v-else>{{ $t("pages.collection.unsorted") }}</em>
        </template>
        <template #cell-condition="{ row }">
            <template v-if="row.condition">{{ $t("enums.conditions." + row.condition) }}</template>
        </template>
        <template #cell-finish="{ row }">
            <icon
                v-if="row.finish === 'foil' || row.finish === 'etched'"
                :name="row.finish === 'foil' ? 'star' : 'texture'"
                :size="2"
                v-tooltip="$t('enums.finishes.' + row.finish)"
            />
        </template>
        <template #cell-language="{ row }">
            <img
                v-if="row.language"
                :src="flagSrc(row.language)"
                :alt="t('enums.card_languages.' + row.language)"
                class="flag small"
                v-tooltip="t('enums.card_languages.' + row.language)"
            />
        </template>
        <template #cell-price="{ row }">
            <proxy-badge v-if="row.proxy" />
            <template v-else-if="row.price">{{ formatPrice(row.price) }}</template>
        </template>
        <template #cell-total_price="{ row }">
            <template v-if="!row.proxy && row.total_price">{{ formatPrice(row.total_price) }}</template>
        </template>
        <template #cell-updated_at="{ row }">
            <icon
                name="calendar"
                :size="1"
                v-tooltip="{ content: getTimeStamps(row.created_at, row.updated_at), html: true }"
            />
        </template>
        <template #cell-claims="{ row }">
            <card-stack-claim-badge :claims="row.claims" />
        </template>
        <template #actions="{ row, close }">
            <!-- A claimed stack backs a deck card: its amount is the deck's business. -->
            <card-stack-amount-buttons
                v-if="row.claims.length === 0"
                :key="row.id"
                :row="row"
                :rows="table.rows"
                :totals="AMOUNT_TOTALS"
                @delete="
                    close();
                    openDeleteModal(row);
                "
            />
            <li>
                <button type="button" class="popover-list-item" @click="openEdit(row.id)">
                    <icon name="edit" :size="1" /> {{ $t("pages.edit_card.link") }}
                </button>
            </li>
            <li v-if="row.claims.length > 0">
                <!--
                    Collection-side unclaim, in a dialog that can also
                    move the freed stack. Only renders when the stack is
                    actually claimed; matches the badge column above.
                -->
                <button
                    type="button"
                    class="popover-list-item"
                    @click="
                        close();
                        unclaimTarget = row;
                    "
                >
                    <icon name="delete" :size="1" />
                    {{ $t("pages.collection.claim_badge.unclaim") }}
                </button>
            </li>
            <li>
                <button
                    type="button"
                    class="popover-list-item popover-list-item--caution"
                    @click="openDeleteModal(row)"
                >
                    <icon name="delete" :size="1" />
                    {{ $t("pages.container_page.delete.link") }}
                </button>
            </li>
        </template>
        <template #empty>
            <paragraph>{{ $t("components.datatable.no_results") }}</paragraph>
        </template>
    </data-table>
    <card-preview-modal
        v-if="previewId"
        :preview-url="`/collection/cardstack/${previewId}/preview`"
        @close="previewId = null"
    />
    <delete-card-stack-modal
        v-if="deleteTarget"
        :card-stack="deleteTarget"
        :container-name="deleteTarget.container_name ?? $t('pages.collection.unsorted')"
        @close="deleteTarget = null"
    />
    <unclaim-card-stack-modal
        v-if="unclaimTarget"
        :card-stack="unclaimTarget"
        :containers="filterOptions.containers ?? []"
        :current-container-id="unclaimTarget.container_id"
        :current-container-name="unclaimTarget.container_name"
        @close="unclaimTarget = null"
    />
</template>

<style lang="scss" scoped>
.set {
    width: 1.5rem;
    height: 1.5rem;

    vertical-align: middle;
}

.flag {
    vertical-align: middle;
}
</style>

<style lang="scss">
// doesn't work scoped.
@use "Abstracts/mixins" as m;

@include m.theme-dark(".set") {
    filter: invert(1);
}
</style>
