<script setup lang="ts">
/**
 * One deck alert: what changed for which card, the card named with its hover preview, and a
 * button to dismiss it. Shared by the decks page and the deck page.
 */
import { computed } from "vue";
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import Icon from "Components/UI/Icon.vue";
import type { DeckAlert } from "Types/deckAlerts.ts";

const props = defineProps<{
    alert: DeckAlert;
    /** Whether a dismissal is on its way. */
    busy: boolean;
}>();
const emit = defineEmits<{ dismiss: [alert: DeckAlert] }>();

/** A ban or a new Game Changer asks something of the deck; the reverse only frees it up. */
const icon = computed<string>(() =>
    props.alert.kind === "banned" || props.alert.kind === "game_changer" ? "warning" : "info"
);
</script>

<template>
    <li class="deck-alert" :class="`deck-alert--${alert.kind}`">
        <icon :name="icon" :size="1" :additional-classes="['deck-alert__icon']" />
        <i18n-t :keypath="`pages.deck_alerts.kinds.${alert.kind}`" scope="global" tag="span" class="deck-alert__text">
            <template #card>
                <card-image-preview :src="alert.card.image" :alt="alert.card.name">
                    <strong>{{ alert.card.name }}</strong>
                </card-image-preview>
            </template>
            <template #format>{{ $t(`enums.card_formats.${alert.format}`) }}</template>
        </i18n-t>
        <button
            type="button"
            class="btn-default deck-alert__dismiss"
            :disabled="busy"
            :aria-label="$t('pages.deck_alerts.dismiss_label', { card: alert.card.name })"
            v-tooltip="$t('pages.deck_alerts.dismiss')"
            @click="emit('dismiss', alert)"
        >
            <icon name="close" :size="1" />
        </button>
    </li>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.deck-alert {
    display: flex;
    align-items: center;

    gap: map.get(s.$components, "deck-alerts", "row-gap");

    &__icon {
        flex: 0 0 auto;
    }

    &--banned &__icon,
    &--game_changer &__icon {
        color: map.get(c.$components, "deck-alerts", "warning");
    }

    &__text {
        flex: 1 1 auto;
    }

    // the card's name runs on inside the sentence, not as a block of its own
    &__text :deep(.card-preview__trigger) {
        display: inline;

        padding: 0;
    }

    &__dismiss {
        flex: 0 0 auto;
    }
}
</style>
