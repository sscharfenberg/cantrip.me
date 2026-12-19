<script setup lang="ts">
/**
 * One entry of a deck's history as a line: what happened to which card, and how many copies when
 * more than one.
 */
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import type { DeckHistoryEvent, DeckHistoryPlan, DeckHistoryPrinting } from "Types/deckHistory.ts";

const props = defineProps<{ event: DeckHistoryEvent }>();
const { t } = useI18n();

const details = computed(() => props.event.details);
const card = computed<string>(() => props.event.card?.name ?? t("pages.deck.history.unknown_card"));
const count = computed<number>(() => Math.abs(props.event.quantity ?? 0));

const zone = (value: unknown): string => t(`pages.deck.history.zones.${String(value)}`);
const printing = (value: unknown): string => {
    const label = value as DeckHistoryPrinting | null;
    return label ? `${label.set} #${label.number}` : t("pages.deck.history.unknown_printing");
};
/** A plan as its values in words: "Foil, German, proxy". */
const plan = (value: unknown): string => {
    const values = value as DeckHistoryPlan;
    return [
        values.finish ? t(`enums.finishes.${values.finish}`) : null,
        t(`enums.card_languages.${values.language}`),
        values.proxy ? t("pages.deck.history.proxy") : null
    ]
        .filter(part => part !== null)
        .join(", ");
};
const group = (value: unknown): string =>
    typeof value === "string" && value !== "" ? value : t("pages.deck.history.no_group");

/** The two sides of a change, for the kinds that read "card: from → to". */
const change = computed<{ from: string; to: string } | null>(() => {
    switch (props.event.kind) {
        case "zone":
            return { from: zone(details.value.from), to: zone(details.value.to) };
        case "printing":
            return { from: printing(details.value.from), to: printing(details.value.to) };
        case "plan":
            return { from: plan(details.value.from), to: plan(details.value.to) };
        case "group":
            return { from: group(details.value.from), to: group(details.value.to) };
        default:
            return null;
    }
});

/** The sentence for every other kind. */
const sentence = computed<string>(() => {
    const event = props.event;
    switch (event.kind) {
        case "quantity": {
            const key = (event.quantity ?? 0) > 0 ? "added" : "removed";
            const where = details.value.zone === "main" ? "" : ` (${zone(details.value.zone)})`;
            return t(`pages.deck.history.${key}`, { count: count.value, card: card.value }) + where;
        }
        case "claims":
            return t(`pages.deck.history.${(event.quantity ?? 0) > 0 ? "claimed" : "unclaimed"}`, {
                count: count.value,
                card: card.value
            });
        case "role": {
            const role = t(`pages.deck.history.roles.${String(details.value.role)}`);
            const from = typeof details.value.from === "string" ? details.value.from : null;
            const to = event.card ? card.value : null;
            if (from && to) return t("pages.deck.history.role_changed", { role, from, to });
            if (to) return t("pages.deck.history.role_set", { role, card: to });
            return t("pages.deck.history.role_cleared", { role, card: from ?? t("pages.deck.history.unknown_card") });
        }
        case "created": {
            const source = String(details.value.source);
            return t(`pages.deck.history.created.${source}`, {
                count: event.quantity ?? 0,
                from: typeof details.value.from === "string" ? details.value.from : ""
            });
        }
        default:
            return "";
    }
});
</script>

<template>
    <span class="history-entry">
        <template v-if="change">
            <i18n-t keypath="pages.deck.history.change" scope="global" tag="span">
                <template #card
                    ><strong>{{ card }}</strong></template
                >
                <template #from
                    ><span class="history-entry__value">{{ change.from }}</span></template
                >
                <template #to
                    ><span class="history-entry__value">{{ change.to }}</span></template
                >
            </i18n-t>
            <span v-if="count > 1" class="history-entry__count"> ×{{ count }}</span>
        </template>
        <template v-else>{{ sentence }}</template>
    </span>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.history-entry {
    // the two sides of a move or switch, set off from the sentence around them
    &__value {
        padding: map.get(s.$components, "deck-history", "value", "padding");
        border: map.get(s.$components, "deck-history", "value", "border") solid
            map.get(c.$components, "deck-history", "value", "border");

        background-color: map.get(c.$components, "deck-history", "value", "background");
        color: map.get(c.$components, "deck-history", "value", "surface");
        border-radius: map.get(s.$components, "deck-history", "value", "radius");

        white-space: nowrap;

        box-decoration-break: clone;
    }

    &__count {
        opacity: 0.8;
    }
}
</style>
