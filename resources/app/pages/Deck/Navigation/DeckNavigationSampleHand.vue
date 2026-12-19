<script setup lang="ts">
import { computed, ref } from "vue";
import DeckSampleHandModal from "@/pages/Deck/Modals/DeckSampleHandModal.vue";
import Icon from "Components/UI/Icon.vue";
import type { DeckCardRow, DeckMeta } from "Types/deckPage.ts";

const props = defineProps<{
    deck: DeckMeta;
    /** All cards in the deck — the sample hand draws from the main deck's. */
    cards: DeckCardRow[];
}>();

const open = ref(false);
/** Nothing to draw without a main deck. */
const hasLibrary = computed(() => props.cards.some(card => card.zone === "main"));
</script>

<template>
    <button v-if="hasLibrary" type="button" class="btn-default" @click="open = true">
        <icon name="cards" />
        {{ $t("pages.deck.sample_hand.open") }}
    </button>
    <deck-sample-hand-modal v-if="open" :cards="cards" :deck="deck" @close="open = false" />
</template>
