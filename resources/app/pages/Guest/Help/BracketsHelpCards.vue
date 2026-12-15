<script setup lang="ts">
/**
 * A list of Game Changers on /help/brackets, each name in a frame of its
 * own, in columns. Hovering a name previews the card; clicking it, or
 * pressing Enter or Space on it, asks the page for the card detail modal.
 */
import CardImagePreview from "Components/Card/CardImagePreview.vue";

export type BracketsHelpCard = {
    name: string;
    /** The printing that pictures the card (its first regular paper printing). Null when it has none. */
    printing: { id: string; image: string | null } | null;
};
defineProps<{ cards: BracketsHelpCard[] }>();
/** @emits preview — Id of the printing whose detail modal should open. */
const emit = defineEmits<{ preview: [printingId: string] }>();
const preview = (card: BracketsHelpCard): void => {
    if (card.printing) emit("preview", card.printing.id);
};
</script>

<template>
    <ul class="help-cards">
        <li
            v-for="card in cards"
            :key="card.name"
            class="help-cards__card"
            :class="{ 'help-cards__card--previewable': card.printing }"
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

/* Newspaper columns, so the names read down in alphabetical order. A
   frame's bottom margin is the gap: margins at a column break are dropped. */
.help-cards {
    padding: 0;
    margin: 0.5em 0 1em;
    columns: map.get(s.$pages, "help", "card", "column");
    column-gap: map.get(s.$pages, "help", "card", "column-gap");

    list-style: none;

    &__card {
        break-inside: avoid;

        border: map.get(s.$pages, "help", "card", "border") solid map.get(c.$pages, "help", "card", "border");
        margin-bottom: map.get(s.$pages, "help", "card", "gap");

        background-color: map.get(c.$pages, "help", "card", "background", "odd");
        border-radius: map.get(s.$pages, "help", "card", "radius");

        transition:
            background-color map.get(ti.$timings, "fast") linear,
            border-color map.get(ti.$timings, "fast") linear;

        &:nth-child(even) {
            background-color: map.get(c.$pages, "help", "card", "background", "even");
        }

        &--previewable:hover,
        &--previewable:focus-within {
            background-color: map.get(c.$pages, "help", "card", "background", "hover");
            border-color: map.get(c.$pages, "help", "card", "border-hover");
        }

        &:last-child {
            margin-bottom: 0;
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
