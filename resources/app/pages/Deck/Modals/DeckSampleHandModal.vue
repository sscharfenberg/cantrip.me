<script setup lang="ts">
/******************************************************************************
 * DeckSampleHandModal
 * Draw a sample hand from the deck (`useSampleHand`): seven cards, the
 * London mulligan with picking the cards for the bottom, Commander's free
 * first mulligan as a switch, then a card at a time; "New hand" shuffles
 * and starts over. The library is the main deck — the command zone and the
 * companion start outside it, the sideboard and maybeboard never count.
 *****************************************************************************/
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import FaceImageLazy from "@/pages/Deck/Cards/FaceImageLazy.vue";
import Switch from "Components/Form/Switch.vue";
import Modal from "Components/Modal/Modal.vue";
import Badge from "Components/UI/Badge.vue";
import Icon from "Components/UI/Icon.vue";
import { useSampleHand } from "Composables/useSampleHand.ts";
import type { DeckCardRow, DeckMeta } from "Types/deckPage.ts";

const props = defineProps<{
    cards: DeckCardRow[];
    deck: DeckMeta;
    /** The random source, `Math.random` unless a test seeds one. */
    random?: () => number;
}>();
const emit = defineEmits<{ close: [] }>();
const { t } = useI18n();

const library = computed(() => props.cards.filter(card => card.zone === "main"));
/** On for the formats with a command zone, as their multiplayer games play it. */
const freeMulligan = ref(props.deck.requires_commander);

const game = useSampleHand(library, freeMulligan, props.random);
const { hand, phase, mulligans, drawn, toBottom, chosen, canMulligan, canConfirmBottom, canDraw } = game;
onMounted(game.newGame);

/** Switching the free mulligan changes the deal's rules: start over. */
const onFreeMulliganChange = (value: boolean): void => {
    freeMulligan.value = value;
    game.newGame();
};

const isChosen = (key: string): boolean => chosen.value.includes(key);

/** The line above the hand: where the game stands and what to do next. */
const status = computed(() => {
    if (phase.value === "deciding") {
        return t("pages.deck.sample_hand.deciding", { count: mulligans.value }, mulligans.value);
    }
    if (phase.value === "bottom") {
        return t("pages.deck.sample_hand.bottom", { count: toBottom.value, chosen: chosen.value.length }, toBottom.value);
    }
    return t("pages.deck.sample_hand.playing", { library: game.library.value.length, drawn: drawn.value });
});
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ t("pages.deck.sample_hand.title") }}</template>
        <div class="sample-hand">
            <p v-if="library.length === 0">{{ t("pages.deck.sample_hand.empty") }}</p>
            <template v-else>
                <Switch
                    :label="t('pages.deck.sample_hand.free_mulligan')"
                    :checked-initially="freeMulligan"
                    @change="onFreeMulliganChange"
                />
                <p class="sample-hand__status" aria-live="polite">{{ status }}</p>
                <ul class="image-card-group__list sample-hand__hand">
                    <face-image-lazy
                        v-for="copy in hand"
                        :key="copy.key"
                        :card-image0="copy.card.default_card.card_image_0"
                        :card-image1="copy.card.default_card.card_image_1"
                        :name="copy.card.name"
                        :class="{ 'sample-hand__card--chosen': isChosen(copy.key) }"
                        @preview="game.toggleBottom(copy.key)"
                    >
                        <badge v-if="isChosen(copy.key)" class="sample-hand__chosen" type="info">
                            <icon name="move" :size="1" />
                            {{ t("pages.deck.sample_hand.chosen") }}
                        </badge>
                    </face-image-lazy>
                </ul>
            </template>
        </div>
        <template v-if="library.length" #footer>
            <button v-if="phase === 'deciding'" type="button" class="btn-default" :disabled="!canMulligan" @click="game.mulligan">
                <icon name="flip" />
                {{ t("pages.deck.sample_hand.mulligan") }}
            </button>
            <button v-if="phase === 'deciding'" type="button" class="btn-primary" @click="game.keep">
                <icon name="check" />
                {{ t("pages.deck.sample_hand.keep") }}
            </button>
            <button
                v-if="phase === 'bottom'"
                type="button"
                class="btn-primary"
                :disabled="!canConfirmBottom"
                @click="game.confirmBottom"
            >
                <icon name="move" />
                {{ t("pages.deck.sample_hand.confirm_bottom", { count: toBottom }, toBottom) }}
            </button>
            <button v-if="phase === 'playing'" type="button" class="btn-primary" :disabled="!canDraw" @click="game.draw">
                <icon name="add" />
                {{ t("pages.deck.sample_hand.draw") }}
            </button>
            <button type="button" class="btn-default" @click="game.newGame">
                <icon name="cards" />
                {{ t("pages.deck.sample_hand.new_hand") }}
            </button>
        </template>
    </modal>
</template>

<style scoped lang="scss">
.sample-hand {
    display: flex;
    flex-direction: column;

    gap: 0.75rem;

    &__status {
        margin: 0;
    }

    // a card chosen for the bottom: faded and badged
    &__card--chosen :deep(img) {
        opacity: 0.6;
    }

    &__chosen {
        position: absolute;
        top: 0.5rem;
        left: 0.5rem;
    }
}
</style>
