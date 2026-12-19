<script setup lang="ts">
import { ref } from "vue";
import DeckHistoryModal from "@/pages/Deck/Modals/DeckHistoryModal.vue";
import Icon from "Components/UI/Icon.vue";
import type { DeckMeta } from "Types/deckPage.ts";

defineProps<{ deck: DeckMeta }>();

/** The dialog loads the history when it opens, never before. */
const open = ref(false);
</script>

<template>
    <button type="button" class="btn-default" @click="open = true">
        <icon name="calendar" />
        {{ $t("pages.deck.history.open") }}
    </button>
    <deck-history-modal v-if="open" :deck="deck" @close="open = false" />
</template>
