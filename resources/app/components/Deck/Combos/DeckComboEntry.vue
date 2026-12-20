<script setup lang="ts">
/**
 * DeckComboEntry
 *
 * One combo of the deck's combo section: its cards as small images — a card the deck misses
 * marked, with a button that adds it for the owner — the pieces it needs besides its cards, what it
 * produces, and a link to the combo on Commander Spellbook. Commander Spellbook writes its texts in
 * English, so the pieces and results are English too.
 */
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import Icon from "Components/UI/Icon.vue";
import type { DeckCombo, DeckComboCard } from "Types/deckCombos.ts";

defineProps<{
    combo: DeckCombo;
    /** Whether the viewer may add a missing card: the owner, on a deck that is not archived. */
    canAdd: boolean;
    /** Oracle ids of the cards being added right now. */
    adding: ReadonlySet<string>;
}>();
const emit = defineEmits<{ add: [card: DeckComboCard] }>();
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
                <card-image-preview v-if="card.card_image_0" :src="card.card_image_0" :alt="card.name">
                    <img :src="card.card_image_0" :alt="card.name" class="deck-combo__image" loading="lazy" />
                </card-image-preview>
                <span v-else class="deck-combo__image deck-combo__image--text">{{ card.name }}</span>
                <span class="deck-combo__name">{{ card.name }}</span>
                <span v-if="!card.in_deck" class="deck-combo__missing">
                    {{ $t("pages.deck.combos.missing") }}
                    <button
                        v-if="canAdd && card.oracle_id !== null && card.default_card_id !== null"
                        v-tooltip="$t('pages.deck.combos.add', { name: card.name })"
                        type="button"
                        class="btn-default deck-combo__add"
                        :aria-label="$t('pages.deck.combos.add', { name: card.name })"
                        :disabled="adding.has(card.oracle_id)"
                        @click="emit('add', card)"
                    >
                        <icon name="add" :size="0" />
                    </button>
                </span>
            </li>
            <li
                v-for="(requirement, index) in combo.requirements"
                :key="`requirement-${index}`"
                class="deck-combo__card"
            >
                <span class="deck-combo__image deck-combo__image--text">{{ requirement }}</span>
            </li>
        </ul>
        <div class="deck-combo__footer">
            <ul v-if="combo.produces.length" class="deck-combo__results" :aria-label="$t('pages.deck.combos.produces')">
                <li v-for="(result, index) in combo.produces" :key="`result-${index}`" class="deck-combo__result">
                    {{ result }}
                </li>
            </ul>
            <a :href="combo.url" target="_blank" rel="noopener" class="deck-combo__link">
                <icon name="external-link" :size="0" />
                {{ $t("pages.deck.combos.link") }}
            </a>
        </div>
    </article>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.deck-combo {
    display: flex;
    flex-direction: column;

    padding: map.get(s.$components, "deck-combos", "combo", "padding");
    border: map.get(s.$components, "deck-combos", "combo", "border") solid
        map.get(c.$components, "deck-combos", "combo", "border");
    gap: map.get(s.$components, "deck-combos", "combo", "gap");

    background-color: map.get(c.$components, "deck-combos", "combo", "background");
    border-radius: map.get(s.$components, "deck-combos", "combo", "radius");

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

    &__image {
        display: block;

        width: map.get(s.$components, "deck-combos", "card", "width");
        height: map.get(s.$components, "deck-combos", "card", "height");
        border: map.get(s.$components, "deck-combos", "card", "missing-border") solid transparent;

        border-radius: map.get(s.$components, "deck-combos", "card", "radius");

        &--text {
            display: flex;
            align-items: center;
            justify-content: center;

            overflow: hidden;
            overflow-wrap: anywhere;

            padding: 0.25rem;

            background-color: map.get(c.$components, "deck-combos", "chip", "background");
            border-color: map.get(c.$components, "deck-combos", "chip", "border");

            font-size: 0.7rem;
        }
    }

    &__card--missing &__image {
        border-style: dashed;
        border-color: map.get(c.$components, "deck-combos", "missing");
    }

    &__name {
        overflow-wrap: anywhere;
    }

    &__missing {
        display: flex;
        align-items: center;

        gap: 0.5ch;

        color: map.get(c.$components, "deck-combos", "missing");

        font-weight: 600;
    }

    &__footer {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;

        gap: map.get(s.$components, "deck-combos", "combo", "gap");
    }

    &__results {
        display: flex;
        flex-wrap: wrap;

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
        display: inline-flex;
        align-items: center;

        margin-left: auto;
        gap: 0.5ch;
    }
}
</style>
