<script setup lang="ts">
/**
 * What the nightly card data update changed under the user's finished decks: a box per page, a
 * row per change, each dismissable, and all of them at once. The decks page lists every deck
 * (`linkDecks`, each deck's name a link to it); the deck page passes its one deck and adds its
 * own lines below (the `after` slot — the bracket the cards now suggest).
 */
import { Link } from "@inertiajs/vue3";
import Icon from "Components/UI/Icon.vue";
import type { DeckAlert, DeckAlertGroup } from "Types/deckAlerts.ts";
import DeckAlertRow from "./DeckAlertRow.vue";

defineProps<{
    groups: DeckAlertGroup[];
    busy: boolean;
    /** Name each deck above its alerts, linked to it. */
    linkDecks?: boolean;
}>();
const emit = defineEmits<{ dismiss: [alert: DeckAlert]; dismissAll: [] }>();
</script>

<template>
    <section v-if="groups.length > 0" class="deck-alerts" aria-labelledby="deck-alerts-title">
        <header class="deck-alerts__head">
            <icon name="warning" :size="2" :additional-classes="['deck-alerts__icon']" />
            <strong id="deck-alerts-title">{{ $t("pages.deck_alerts.title") }}</strong>
        </header>
        <p class="deck-alerts__intro">{{ $t("pages.deck_alerts.intro") }}</p>
        <div v-for="group in groups" :key="group.deck.id" class="deck-alerts__group">
            <Link v-if="linkDecks" :href="`/decks/${group.deck.id}`" class="deck-alerts__deck">
                {{ group.deck.name }}
            </Link>
            <ul class="deck-alerts__list">
                <deck-alert-row
                    v-for="alert in group.alerts"
                    :key="alert.id"
                    :alert="alert"
                    :busy="busy"
                    @dismiss="emit('dismiss', $event)"
                />
            </ul>
        </div>
        <slot name="after" />
        <div class="deck-alerts__actions">
            <button type="button" class="btn-default" :disabled="busy" @click="emit('dismissAll')">
                <icon name="check" />
                {{ $t("pages.deck_alerts.dismiss_all") }}
            </button>
        </div>
    </section>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.deck-alerts {
    display: flex;
    flex-direction: column;

    padding: map.get(s.$components, "deck-alerts", "padding");
    border: map.get(s.$components, "deck-alerts", "border") solid map.get(c.$components, "deck-alerts", "border");
    margin: map.get(s.$components, "deck-alerts", "margin");
    gap: map.get(s.$components, "deck-alerts", "gap");

    background-color: map.get(c.$components, "deck-alerts", "background");
    border-radius: map.get(s.$components, "deck-alerts", "radius");

    &__head {
        display: flex;
        align-items: center;

        gap: map.get(s.$components, "deck-alerts", "row-gap");
    }

    &__icon {
        color: map.get(c.$components, "deck-alerts", "warning");
    }

    &__intro {
        margin: 0;
    }

    &__group {
        display: flex;
        flex-direction: column;

        gap: map.get(s.$components, "deck-alerts", "gap");
    }

    &__deck {
        font-weight: 600;
    }

    &__list {
        display: flex;
        flex-direction: column;

        padding: 0;
        margin: 0;
        gap: map.get(s.$components, "deck-alerts", "gap");

        list-style: none;
    }

    &__actions {
        display: flex;
        justify-content: flex-end;
    }
}
</style>
