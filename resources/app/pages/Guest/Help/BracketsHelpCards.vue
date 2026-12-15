<script setup lang="ts">
/**
 * A list of Game Changers on /help/brackets, each name in a frame of its
 * own, in columns. Hovering a name previews the card; clicking it, or
 * pressing Enter or Space on it, asks the page for the card detail modal.
 *
 * The names run down the first column, then the next, the extra ones in the
 * first columns (`useResponsiveColumns`): twelve over five columns are
 * 3, 3, 2, 2, 2 — CSS columns would balance them into four and leave the
 * fifth empty. One list all the same, each name placed on the grid.
 */
import { computed } from "vue";
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import { useResponsiveColumns } from "Composables/useResponsiveColumns.ts";

export type BracketsHelpCard = {
    name: string;
    /** The printing that pictures the card (its first regular paper printing). Null when it has none. */
    printing: { id: string; image: string | null } | null;
};
const props = defineProps<{ cards: BracketsHelpCard[] }>();
/** @emits preview — Id of the printing whose detail modal should open. */
const emit = defineEmits<{ preview: [printingId: string] }>();
const preview = (card: BracketsHelpCard): void => {
    if (card.printing) emit("preview", card.printing.id);
};

/** The narrowest column and the gap between columns (the size token `help.card.column-gap`), in rem. */
const MIN_COLUMN_REM = 14;
const COLUMN_GAP_REM = 0.75;
const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
const { containerRef, columns, columnCount } = useResponsiveColumns(
    computed(() => props.cards),
    { minColWidth: MIN_COLUMN_REM * rem, maxColumns: 6, colGap: COLUMN_GAP_REM * rem }
);
/** Each card with its column and row, in the list's order. */
const placed = computed(() =>
    columns.value.flatMap((column, columnIndex) =>
        column.map((card, rowIndex) => ({ card, column: columnIndex + 1, row: rowIndex + 1 }))
    )
);
</script>

<template>
    <ul ref="containerRef" class="help-cards" :style="{ '--columns': columnCount }">
        <li
            v-for="{ card, column, row } in placed"
            :key="card.name"
            class="help-cards__card"
            :class="{
                'help-cards__card--previewable': card.printing,
                'help-cards__card--shaded': (column + row) % 2 === 1
            }"
            :style="{ '--column': column, '--row': row }"
        >
            <card-image-preview
                v-if="card.printing"
                :src="card.printing.image"
                :alt="card.name"
                @preview="preview(card)"
            >
                {{ card.name }}
            </card-image-preview>
            <span v-else class="help-cards__name">{{ card.name }}</span>
        </li>
    </ul>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/timings" as ti;

/* As many columns as `useResponsiveColumns` fits; each name in the place it was dealt, shaded like a checkerboard. */
.help-cards {
    display: grid;
    grid-template-columns: repeat(var(--columns, 1), minmax(0, 1fr));

    padding: 0;
    margin: 0.5em 0 1em;
    gap: map.get(s.$pages, "help", "card", "gap") map.get(s.$pages, "help", "card", "column-gap");

    list-style: none;

    &__card {
        grid-column: var(--column);
        grid-row: var(--row);

        border: map.get(s.$pages, "help", "card", "border") solid map.get(c.$pages, "help", "card", "border");

        background-color: map.get(c.$pages, "help", "card", "background", "odd");
        border-radius: map.get(s.$pages, "help", "card", "radius");

        transition:
            background-color map.get(ti.$timings, "fast") linear,
            border-color map.get(ti.$timings, "fast") linear;

        &--shaded {
            background-color: map.get(c.$pages, "help", "card", "background", "even");
        }

        &--previewable:hover,
        &--previewable:focus-within {
            background-color: map.get(c.$pages, "help", "card", "background", "hover");
            border-color: map.get(c.$pages, "help", "card", "border-hover");
        }
    }

    &__name {
        display: block;

        padding: map.get(s.$pages, "help", "card", "padding");
    }
}

/* The whole frame is the hover and click target. */
:deep(.card-preview__trigger) {
    overflow-wrap: break-word;
    padding: map.get(s.$pages, "help", "card", "padding");

    border-radius: inherit;

    &:focus-visible {
        outline: 2px solid currentcolor;
        outline-offset: -2px;
    }
}
</style>
