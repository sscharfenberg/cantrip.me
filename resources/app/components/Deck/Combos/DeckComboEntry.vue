<script setup lang="ts">
/**
 * DeckComboEntry
 *
 * One combo of the deck's combo section: its cards as images — a card the deck misses faded behind
 * a dashed border and labelled — the pieces it needs besides its cards, what it produces, a button
 * that adds each missing card for the owner, and a link to the combo on Commander Spellbook.
 * Commander Spellbook writes its texts in English, so the pieces and results are English too.
 */
import { computed } from "vue";
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import Icon from "Components/UI/Icon.vue";
import type { DeckCombo, DeckComboCard } from "Types/deckCombos.ts";

const props = defineProps<{
    combo: DeckCombo;
    /** Whether the viewer may add a missing card: the owner, on a deck that is not archived. */
    canAdd: boolean;
    /** Oracle ids of the cards being added right now. */
    adding: ReadonlySet<string>;
}>();
const emit = defineEmits<{ add: [card: DeckComboCard] }>();

/** The missing cards the viewer can add: known to the app, with a printing to add. */
const addable = computed(() =>
    props.canAdd
        ? props.combo.cards.filter(card => !card.in_deck && card.oracle_id !== null && card.default_card_id !== null)
        : []
);
</script>

<template>
    <article class="deck-combo">
        <ul class="deck-combo__cards">
            <li
                v-for="(card, index) in combo.cards"
                :key="`card-${index}`"
                class="deck-combo__card"
                :class="{ 'deck-combo__card--missing': !card.in_deck }"
            >
                <span class="deck-combo__frame">
                    <card-image-preview v-if="card.card_image_0" :src="card.card_image_0" :alt="card.name">
                        <img :src="card.card_image_0" :alt="card.name" class="deck-combo__image" loading="lazy" />
                    </card-image-preview>
                    <span v-else class="deck-combo__text">{{ card.name }}</span>
                    <span v-if="!card.in_deck" class="deck-combo__missing">{{ $t("pages.deck.combos.missing") }}</span>
                </span>
                <span class="deck-combo__name">{{ card.name }}</span>
            </li>
            <li
                v-for="(requirement, index) in combo.requirements"
                :key="`requirement-${index}`"
                class="deck-combo__card"
            >
                <span class="deck-combo__frame deck-combo__frame--text">
                    <span class="deck-combo__text">{{ requirement }}</span>
                </span>
            </li>
        </ul>
        <div v-if="addable.length" class="deck-combo__adds">
            <button
                v-for="card in addable"
                :key="card.oracle_id!"
                v-tooltip="$t('pages.deck.combos.add', { name: card.name })"
                type="button"
                class="btn-default deck-combo__add"
                :disabled="adding.has(card.oracle_id!)"
                @click="emit('add', card)"
            >
                <icon name="add" :size="1" />
                {{ $t("pages.deck.combos.add_button", { name: card.name }) }}
            </button>
        </div>
        <ul v-if="combo.produces.length" class="deck-combo__results" :aria-label="$t('pages.deck.combos.produces')">
            <li v-for="(result, index) in combo.produces" :key="`result-${index}`" class="deck-combo__result">
                {{ result }}
            </li>
        </ul>
        <a :href="combo.url" target="_blank" rel="noopener" class="btn-default deck-combo__link">
            <icon name="commander-spellbook" :size="1" />
            {{ $t("pages.deck.combos.link") }}
        </a>
    </article>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/mixins" as m;

// One column — cards, add buttons, results, link. On a desktop the add buttons stand beside the
// cards, at the right edge, and the results and the link each take a line of their own below them.
.deck-combo {
    display: flex;
    align-items: flex-start;
    flex-direction: column;

    padding: map.get(s.$components, "deck-combos", "combo", "padding");
    border: map.get(s.$components, "deck-combos", "combo", "border") solid
        map.get(c.$components, "deck-combos", "combo", "border");
    gap: map.get(s.$components, "deck-combos", "combo", "gap");

    background-color: map.get(c.$components, "deck-combos", "combo", "background");
    border-radius: map.get(s.$components, "deck-combos", "combo", "radius");

    &:nth-of-type(even) {
        background-color: map.get(c.$components, "deck-combos", "combo", "background-alternate");
    }

    @include m.mq("desktop") {
        display: grid;

        grid-template-columns: auto 1fr;
        place-items: center start;
    }

    &__cards {
        display: flex;
        flex-wrap: wrap;

        padding: 0;
        margin: 0;
        gap: map.get(s.$components, "deck-combos", "combo", "gap");

        list-style: none;
    }

    &__card {
        display: flex;
        align-items: center;
        flex-direction: column;

        width: map.get(s.$components, "deck-combos", "card", "width");
        gap: 0.25rem;

        font-size: 0.8rem;
        text-align: center;
    }

    // The card's image, or a text tile: the card's size, framed. A missing card's frame is dashed.
    &__frame {
        display: flex;
        position: relative;

        overflow: hidden;

        width: map.get(s.$components, "deck-combos", "card", "width");
        height: map.get(s.$components, "deck-combos", "card", "height");
        border: map.get(s.$components, "deck-combos", "card", "missing-border") solid transparent;

        border-radius: map.get(s.$components, "deck-combos", "card", "radius");

        :deep(.card-preview__trigger) {
            width: 100%;
            height: 100%;
            padding: 0;
        }

        &--text {
            background-color: map.get(c.$components, "deck-combos", "chip", "background");
            border-color: map.get(c.$components, "deck-combos", "chip", "border");
        }
    }

    &__image {
        display: block;

        width: 100%;
        height: 100%;

        border-radius: calc(map.get(s.$components, "deck-combos", "card", "radius") / 2);

        object-fit: cover;
    }

    &__text {
        display: flex;
        align-items: center;
        justify-content: center;

        overflow: hidden;
        overflow-wrap: anywhere;

        width: 100%;
        padding: 0.25rem;

        font-size: 0.75rem;
    }

    &__card--missing &__frame {
        border-style: dashed;
        border-color: map.get(c.$components, "deck-combos", "missing");
    }

    &__card--missing &__image,
    &__card--missing &__text {
        opacity: 0.45;
    }

    // Laid over the faded card, so it never needs more room than the card has.
    &__missing {
        position: absolute;
        inset-inline: 0.25rem;
        top: 0.35rem;

        overflow: hidden;

        padding: 0.1rem 0.25rem;
        border: 1px solid map.get(c.$state, "warning", "border");

        background-color: map.get(c.$state, "warning", "background");
        color: map.get(c.$state, "warning", "surface");
        border-radius: map.get(s.$components, "deck-combos", "chip", "radius");

        font-size: 0.75rem;
        font-weight: 700;
        white-space: nowrap;
        text-overflow: ellipsis;

        pointer-events: none;
    }

    &__name {
        overflow-wrap: anywhere;
    }

    &__adds {
        display: flex;
        align-items: flex-start;
        flex-direction: column;

        gap: 0.5rem;

        @include m.mq("desktop") {
            align-items: flex-end;
            justify-self: end;
        }
    }

    &__results {
        display: flex;
        flex-wrap: wrap;
        grid-column: 1 / -1;

        padding: 0;
        margin: 0;
        gap: 0.5ch;

        list-style: none;
    }

    &__result {
        padding: map.get(s.$components, "deck-combos", "chip", "padding");
        border: map.get(s.$components, "deck-combos", "chip", "border") solid
            map.get(c.$components, "deck-combos", "chip", "border");

        background-color: map.get(c.$components, "deck-combos", "chip", "background");
        color: map.get(c.$components, "deck-combos", "chip", "surface");
        border-radius: map.get(s.$components, "deck-combos", "chip", "radius");

        font-size: 0.85rem;
    }

    &__link {
        grid-column: 1 / -1;
    }
}
</style>
