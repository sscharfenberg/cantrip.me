<script setup lang="ts">
/**
 * One row of Quick Add's results: a button that adds the card to the main deck.
 *
 * The name wraps rather than being cut off, so a long or double-faced name stays
 * readable. A flavor name the card was found by gets a line of its own. Each face
 * follows on a line of its own: type line left, mana cost right. The colour
 * identity is not drawn in the row, where its symbols read like a mana cost
 * beside the real one. Where the deck's format judges it, the row's tooltip
 * shows its symbols and hidden text names its colours for screen readers.
 */
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import { colorIdentityLabel, colorIdentitySymbolsHtml } from "@/utils/colorIdentity.ts";
import ManaCost from "Components/Card/ManaCost.vue";
import Icon from "Components/UI/Icon.vue";
import type { QuickAddCardResult } from "Types/deckPage.ts";
const props = defineProps<{
    card: QuickAddCardResult;
    /** The add flow of this row: the request in flight, or just added. */
    state?: "adding" | "added";
    /** Whether the deck's format judges colour identity: only then does the row name it. */
    enforcesColorIdentity: boolean;
}>();
const emit = defineEmits<{
    /** The row was clicked: add the card. */
    add: [];
}>();
const { t } = useI18n();
/** "Color Identity: white and black" for screen readers, or null where the format does not judge it. */
const colorIdentity = computed(() =>
    props.enforcesColorIdentity ? colorIdentityLabel(props.card.color_identity, t) : null
);
/**
 * The tooltip showing the colour identity as symbols: an HTML tooltip
 * (`html: true`) of the label and markup built from the colour letters alone.
 * Rendered beside the button and fixed to the viewport, so the popover's top
 * layer holds it and its scrolling list does not clip it. Hover and focus
 * only: a click adds the card. Gone once the add starts: the button turns
 * disabled, and a disabled button that had focus fires no blur that would
 * close it.
 */
const tooltip = computed(() =>
    props.enforcesColorIdentity && !props.state
        ? {
              content:
                  `<span class="color-identity-tooltip">${t("components.commander_picker.color_identity")}` +
                  `<span class="color-identity-tooltip__symbols">${colorIdentitySymbolsHtml(props.card.color_identity)}</span></span>`,
              html: true,
              container: false,
              strategy: "fixed",
              placement: "right",
              triggers: ["hover", "focus"]
          }
        : null
);
</script>

<template>
    <button
        v-tooltip="tooltip"
        type="button"
        class="quickadd-result"
        :disabled="!!state || !card.default_card_id"
        @click="emit('add')"
    >
        <span class="quickadd-result__name">{{ card.name }}</span>
        <span v-if="card.flavor_name" class="quickadd-result__flavor">
            {{ $t("components.card_preview.flavor_name_caption", { name: card.flavor_name }) }}
        </span>
        <span v-if="state === 'added'" class="quickadd-result__added">
            <icon name="check" :size="1" />
            {{ $t("pages.deck.quick_add.added") }}
        </span>
        <template v-else>
            <span v-for="(face, index) in card.faces" :key="index" class="quickadd-result__face">
                <span class="quickadd-result__type">{{ face.type_line }}</span>
                <mana-cost :mana-cost="face.mana_cost" />
            </span>
        </template>
        <span v-if="colorIdentity" class="sr-only">{{ colorIdentity }}</span>
    </button>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.quickadd-result {
    display: flex;
    flex-direction: column;

    width: 100%;
    padding: map.get(s.$pages, "deck", "quick-add", "button-padding");
    border: 0;
    gap: map.get(s.$pages, "deck", "quick-add", "gap");

    background-color: map.get(c.$pages, "deck", "quick-add", "item-background");
    color: map.get(c.$pages, "deck", "quick-add", "item-surface");
    border-radius: map.get(s.$pages, "deck", "quick-add", "item", "radius");

    text-align: left;

    cursor: pointer;

    &:hover:not(:disabled),
    &:focus-visible {
        background-color: map.get(c.$pages, "deck", "quick-add", "item-background-hover");
        color: map.get(c.$pages, "deck", "quick-add", "item-surface-hover");
    }

    &:disabled {
        cursor: default;
    }

    &__name {
        overflow-wrap: anywhere;

        font-weight: 600;
        line-height: 1.25;
        text-wrap: pretty;
    }

    &__flavor {
        opacity: 0.8;

        overflow-wrap: anywhere;

        font-size: 0.8rem;
        font-style: italic;
        line-height: 1.25;
    }

    &__face {
        display: flex;
        align-items: center;
        justify-content: space-between;

        gap: map.get(s.$pages, "deck", "quick-add", "row-gap");

        font-size: 0.8rem;

        :deep(.mana-cost) {
            flex-shrink: 0;
        }
    }

    &__type {
        opacity: 0.8;

        overflow-wrap: anywhere;
    }

    &__added {
        display: flex;
        align-items: center;

        padding: map.get(s.$pages, "deck", "quick-add", "added-padding");
        gap: map.get(s.$pages, "deck", "quick-add", "row-gap");

        background-color: map.get(c.$state, "success", "background");
        color: map.get(c.$state, "success", "surface");
        border-radius: map.get(s.$pages, "deck", "quick-add", "item", "radius");

        font-size: 0.8rem;
    }
}
</style>
