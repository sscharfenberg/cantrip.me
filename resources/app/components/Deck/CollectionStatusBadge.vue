<script setup lang="ts">
/******************************************************************************
 * Per-deck-card collection-integration status flag.
 *
 * Renders a small icon-as-badge (mirroring `card__illegal` /
 * `card__game-changer`) that summarises whether the deck card is backed by a
 * physical card stack in the user's collection. Shown only in mode C — the
 * controller leaves `card.collection_status` unset for modes A and B.
 *
 * The tooltip carries what the icon cannot: how many of the row's copies a
 * partial claim covers, and which deck's deckbox holds a copy.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import type { CollectionStatus } from "Types/deckPage.ts";
const props = defineProps<{
    status: CollectionStatus;
    /** Layout variant — text rows use `inline`, image grid uses `corner`. */
    variant?: "inline" | "corner";
}>();
const { t } = useI18n();
const iconName = computed(() => {
    switch (props.status.state) {
        case "claimed_for_this_deck":
            return "check";
        case "partially_claimed":
            return "claimed";
        case "available":
            return "edit";
        case "claimed_by_other_deck":
            return "swords";
        case "in_other_deckbox":
            return "storage";
        case "wrong_printing":
            return "planned";
        case "not_owned":
        default:
            return "money";
    }
});
const colorClass = computed(() => `collection-status--${props.status.state}`);
const variantClass = computed(() => `collection-status--${props.variant ?? "inline"}`);
const tooltip = computed(() =>
    t(`pages.deck.collection_status.${props.status.state}`, {
        claimed: props.status.claimed,
        quantity: props.status.quantity,
        deck: props.status.deck_name ?? ""
    })
);
</script>

<template>
    <icon
        v-tooltip="tooltip"
        :name="iconName"
        :size="1"
        :additional-classes="['collection-status', colorClass, variantClass]"
    />
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.collection-status {
    flex-basis: map.get(s.$pages, "deck", "flags", "size");

    width: map.get(s.$pages, "deck", "flags", "size");
    height: map.get(s.$pages, "deck", "flags", "size");
    padding: map.get(s.$pages, "deck", "flags", "padding");
    border: map.get(s.$pages, "deck", "flags", "border") solid transparent;

    border-radius: map.get(s.$pages, "deck", "flags", "radius", "text");

    &--claimed_for_this_deck,
    &--available {
        background-color: map.get(c.$state, "success", "background");
        color: map.get(c.$state, "success", "surface");
        border-color: map.get(c.$state, "success", "border");
    }

    &--partially_claimed {
        background-color: map.get(c.$state, "pending", "background");
        color: map.get(c.$state, "pending", "surface");
        border-color: map.get(c.$state, "pending", "border");
    }

    &--claimed_by_other_deck,
    &--in_other_deckbox {
        background-color: map.get(c.$state, "warning", "background");
        color: map.get(c.$state, "warning", "surface");
        border-color: map.get(c.$state, "warning", "border");
    }

    &--wrong_printing {
        background-color: map.get(c.$state, "warning", "background");
        color: map.get(c.$state, "warning", "surface");
        border-color: map.get(c.$state, "warning", "border");
    }

    &--not_owned {
        background-color: map.get(c.$state, "error", "background");
        color: map.get(c.$state, "error", "surface");
        border-color: map.get(c.$state, "error", "border");
    }

    &--corner {
        position: absolute;
        bottom: 0.25rem;
        left: 0.25rem;

        width: 1.5rem;
        height: 1.5rem;

        border-radius: map.get(s.$pages, "deck", "flags", "radius", "image");
    }
}
</style>
