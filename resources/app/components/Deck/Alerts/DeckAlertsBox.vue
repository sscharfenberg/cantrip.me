<script setup lang="ts">
/**
 * What the nightly card data update changed under the user's finished decks: a collapsible per
 * page, open on every visit so that no new alert stays hidden, a row per change, each
 * dismissable, and all of them at once. The decks page lists every deck (`linkDecks`, each
 * deck's name a link to it); the deck page passes its one deck and adds its own lines below (the
 * `after` slot — the bracket the cards now suggest).
 */
import { computed } from "vue";
import Accordion from "Components/UI/Accordion.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import type { DeckAlert, DeckAlertGroup } from "Types/deckAlerts.ts";
import DeckAlertRow from "./DeckAlertRow.vue";

const props = defineProps<{
    groups: DeckAlertGroup[];
    busy: boolean;
    /** Name each deck above its alerts, linked to it. */
    linkDecks?: boolean;
}>();
const emit = defineEmits<{ dismiss: [alert: DeckAlert]; dismissAll: [] }>();

/** How many alerts the box holds, shown in its head. */
const count = computed(() => props.groups.reduce((sum, group) => sum + group.alerts.length, 0));
</script>

<template>
    <section v-if="groups.length > 0" class="deck-alerts" aria-labelledby="deck-alerts-title">
        <accordion :initial-open="true">
            <template #head>
                <span class="deck-alerts__head">
                    <icon name="warning" :additional-classes="['deck-alerts__icon']" />
                    <span id="deck-alerts-title">{{ $t("pages.deck_alerts.title") }}</span>
                    <span class="deck-alerts__count">{{ count }}</span>
                </span>
            </template>
            <template #body>
                <div class="deck-alerts__body">
                    <p class="deck-alerts__intro">{{ $t("pages.deck_alerts.intro") }}</p>
                    <div v-for="group in groups" :key="group.deck.id" class="deck-alerts__group">
                        <labelled-link
                            v-if="linkDecks"
                            :href="`/decks/${group.deck.id}`"
                            icon="deck"
                            class="deck-alerts__deck"
                        >
                            {{ group.deck.name }}
                        </labelled-link>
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
                </div>
            </template>
        </accordion>
    </section>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.deck-alerts {
    margin: map.get(s.$components, "deck-alerts", "margin");

    &__head {
        display: flex;
        align-items: center;

        gap: map.get(s.$components, "deck-alerts", "row-gap");

        font-weight: 600;
    }

    &__icon {
        color: map.get(c.$components, "deck-alerts", "warning");
    }

    &__count {
        min-width: 1.5em;
        padding: 0 0.5ch;

        background-color: map.get(c.$components, "deck-alerts", "count-background");
        color: map.get(c.$components, "deck-alerts", "count-surface");
        border-radius: 100vw;

        font-size: 0.85rem;
        font-variant-numeric: tabular-nums;
        text-align: center;
    }

    &__body,
    &__group,
    &__list {
        display: flex;
        flex-direction: column;

        gap: map.get(s.$components, "deck-alerts", "gap");
    }

    &__body {
        gap: map.get(s.$components, "deck-alerts", "group-gap");
    }

    &__intro {
        margin: 0;
    }

    &__deck {
        align-self: flex-start;

        font-weight: 600;
    }

    &__list {
        padding: 0;
        margin: 0;

        list-style: none;
    }

    &__actions {
        display: flex;
        justify-content: flex-end;
    }
}
</style>
