<script setup lang="ts">
/**
 * The viewer's own copies of the card: of this printing, then of its other
 * printings, one row per container and kind of copy, each marked as the deck
 * page marks copies (foil, etched, proxy, language). Another printing's row
 * shows its thumbnail, with a hover preview of the whole card.
 */
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import DeckCardCopiesBadge from "Components/Deck/DeckCardCopiesBadge.vue";
import Headline from "Components/UI/Headline.vue";
import { useFormatting } from "Composables/useFormatting";
import type { CollectionCopyKind, CollectionInfo } from "Types/cardPreview";
defineProps<{
    /** The viewer's copies, of this printing and of the others. */
    collection: CollectionInfo;
}>();
const { formatDecimals } = useFormatting();
/** One collection row's copies as the deck page's copy markers take them: foil, etched, proxy, language. */
const copiesOf = (entry: CollectionCopyKind & { amount: number }) => [
    { count: entry.amount, finish: entry.finish, language: entry.language, proxy: entry.proxy, claimed: false }
];
</script>

<template>
    <div v-if="collection.same_printing.length || collection.other_printings.length">
        <div v-if="collection.same_printing.length" class="cardstack-preview__collection">
            <headline :size="4">{{ $t("components.card_preview.collection.same_printing") }}</headline>
            <ul class="cardstack-preview__copies cardstack-preview__copies--same">
                <li v-for="(entry, i) in collection.same_printing" :key="`same-${i}`">
                    <span class="cardstack-preview__copies-container">
                        <em v-if="!entry.container_name">
                            {{ $t("pages.collection.unsorted") }}
                        </em>
                        <template v-else>{{ entry.container_name }}</template>
                    </span>
                    <deck-card-copies-badge :copies="copiesOf(entry)" tooltip-container="#modal-body" />
                    <span class="cardstack-preview__copies-amount"> {{ formatDecimals(entry.amount) }}× </span>
                </li>
            </ul>
        </div>
        <div v-if="collection.other_printings.length" class="cardstack-preview__collection">
            <headline :size="4">{{ $t("components.card_preview.collection.other_printings") }}</headline>
            <ul class="cardstack-preview__copies cardstack-preview__copies--printings">
                <li v-for="(entry, i) in collection.other_printings" :key="`other-${i}`">
                    <card-image-preview
                        v-if="entry.card_image_0"
                        :src="entry.card_image_0"
                        :alt="`[${entry.set_code?.toUpperCase()}] #${entry.collector_number}`"
                        :flavor-name="entry.flavor_name"
                        teleport-to="#modal-body"
                    >
                        <img
                            :src="entry.card_image_0"
                            :alt="`[${entry.set_code?.toUpperCase()}] #${entry.collector_number}`"
                            class="cardstack-preview__copies-thumb"
                            loading="lazy"
                        />
                    </card-image-preview>
                    <span class="cardstack-preview__copies-printing">
                        <img
                            v-if="entry.set_path"
                            :src="entry.set_path"
                            :alt="`[${entry.set_code?.toUpperCase()}] ${entry.set_name}`"
                            class="cardstack-preview__copies-set"
                        />
                        <span> [{{ entry.set_code?.toUpperCase() }}] #{{ entry.collector_number }} </span>
                    </span>
                    <span class="cardstack-preview__copies-container">
                        <em v-if="!entry.container_name">
                            {{ $t("pages.collection.unsorted") }}
                        </em>
                        <template v-else>{{ entry.container_name }}</template>
                    </span>
                    <deck-card-copies-badge :copies="copiesOf(entry)" tooltip-container="#modal-body" />
                    <span class="cardstack-preview__copies-amount"> {{ formatDecimals(entry.amount) }}× </span>
                </li>
            </ul>
        </div>
    </div>
</template>

<style lang="scss" scoped>
// CardImagePreview styles its trigger for a datatable cell — block-level with
// row padding and a pointer cursor. Here it wraps nothing but the thumbnail
// and has no click action, so strip all three. Has to live in a scoped block:
// the trigger's own styles are scoped and therefore unlayered, which always
// beats `styles/components/**` inside @layer components.
:deep(.cardstack-preview__copies--printings .card-preview__trigger) {
    display: flex;

    padding: 0;

    cursor: default;
}
</style>
