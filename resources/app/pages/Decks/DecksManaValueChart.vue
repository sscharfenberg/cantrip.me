<script setup lang="ts">
/******************************************************************************
 * DecksManaValueChart
 * A stats tile on the decks page: how the user's decks spread over average
 * mana value, one bar per half mana value, its height the number of decks.
 * A bar's tooltip names its decks with their colours and averages. It is a
 * FloatingVue `Tooltip` with a slot, not an HTML string, because the deck
 * names are user text.
 *****************************************************************************/
import { Tooltip } from "floating-vue";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import { bucketDeckManaValues, type DeckManaValue, MANA_VALUE_STEP } from "@/utils/manaValueBuckets.ts";
import ColorIdentity from "Components/Card/ColorIdentity.vue";
import Headline from "Components/UI/Headline.vue";

const props = defineProps<{
    /** Each deck's average mana value, as `StatsService::forUserDecks` ships it. */
    decks: DeckManaValue[];
}>();

const { t, locale } = useI18n();

const buckets = computed(() => bucketDeckManaValues(props.decks));
/** The fullest bar, the others' heights relative to it. */
const max = computed(() => Math.max(1, ...buckets.value.map(bucket => bucket.decks.length)));

const formatNumber = (value: number, digits: number): string =>
    value.toLocaleString(locale.value, { minimumFractionDigits: digits, maximumFractionDigits: digits });

/** A bar's text alternative: its range, how many decks and which. */
const ariaFor = (from: number, decks: DeckManaValue[]): string =>
    t(
        "pages.decks.stats.manaValues.bar_aria",
        {
            from: formatNumber(from, 1),
            to: formatNumber(from + MANA_VALUE_STEP, 1),
            count: decks.length,
            decks: decks.map(deck => deck.name).join(", ")
        },
        decks.length
    );
</script>

<template>
    <li class="decks-mana-values">
        <headline :size="4">{{ t("pages.decks.stats.manaValues.title") }}</headline>
        <p class="decks-mana-values__explanation">{{ t("pages.decks.stats.manaValues.explanation") }}</p>
        <ol v-if="buckets.length" class="decks-mana-values__bars">
            <li v-for="bucket in buckets" :key="bucket.from" class="decks-mana-values__bar">
                <span
                    class="decks-mana-values__count"
                    :class="{ 'decks-mana-values__count--zero': bucket.decks.length === 0 }"
                    aria-hidden="true"
                    >{{ bucket.decks.length }}</span
                >
                <tooltip v-if="bucket.decks.length" class="decks-mana-values__tooltip" placement="top">
                    <button
                        type="button"
                        class="decks-mana-values__column"
                        :aria-label="ariaFor(bucket.from, bucket.decks)"
                    >
                        <span
                            class="decks-mana-values__fill"
                            :style="{ height: `${(bucket.decks.length / max) * 100}%` }"
                        ></span>
                    </button>
                    <template #popper>
                        <ul class="decks-mana-values__decks">
                            <li v-for="deck in bucket.decks" :key="deck.id" class="decks-mana-values__deck">
                                <color-identity :color-identity="deck.colors" />
                                <span class="decks-mana-values__name">{{ deck.name }}</span>
                                <span class="decks-mana-values__average">{{ formatNumber(deck.average, 2) }}</span>
                            </li>
                        </ul>
                    </template>
                </tooltip>
                <span v-else class="decks-mana-values__column" aria-hidden="true"></span>
                <span class="decks-mana-values__label" aria-hidden="true">{{ formatNumber(bucket.from, 1) }}</span>
            </li>
        </ol>
    </li>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/mixins" as m;
@use "Abstracts/sizes" as s;

.decks-mana-values {
    display: flex;
    flex-direction: column;

    padding: map.get(s.$components, "stats", "padding");
    border: map.get(s.$components, "stats", "border") solid map.get(c.$components, "stats", "border");

    background-color: map.get(c.$components, "stats", "background");
    color: map.get(c.$components, "stats", "surface");
    border-radius: map.get(s.$components, "stats", "radius");

    // as wide as a donut tile, from the breakpoint the donut widens at
    @include m.mq("portrait") {
        grid-column: span 2;
    }

    &__explanation {
        margin: 0 0 0.5rem;

        font-size: 0.9rem;
    }

    &__bars {
        display: grid;
        align-items: end;
        grid-auto-columns: minmax(0, 1fr);
        grid-auto-flow: column;

        height: map.get(s.$components, "mana-curve", "height");
        padding: 0;
        margin: auto 0 0;
        gap: map.get(s.$components, "mana-curve", "gap");

        list-style: none;
    }

    &__bar {
        display: grid;
        grid-template-rows: auto 1fr auto;

        height: 100%;
        gap: #{map.get(s.$components, "mana-curve", "gap") * 0.5};

        text-align: center;
    }

    &__count,
    &__label {
        font-variant-numeric: tabular-nums;
        line-height: 1;
    }

    &__count {
        align-self: end;

        &--zero {
            opacity: 0.4;
        }
    }

    // the tooltip's wrapper takes the bar's middle row
    &__tooltip {
        display: flex;

        height: 100%;
    }

    &__column {
        display: flex;
        align-items: flex-end;
        flex-grow: 1;

        height: 100%;
        padding: 0;
        border: 0;

        background: transparent;
        outline: 0;

        cursor: help;
    }

    &__fill {
        display: block;

        width: 100%;
        border: map.get(s.$components, "mana-curve", "border") solid
            map.get(c.$components, "mana-curve", "permanents", "border");

        background: map.get(c.$components, "mana-curve", "permanents", "background");
        border-radius: map.get(s.$components, "mana-curve", "radius");

        .decks-mana-values__column:hover &,
        .decks-mana-values__column:focus-visible & {
            background: map.get(c.$components, "mana-curve", "hover", "background");
            border-color: map.get(c.$components, "mana-curve", "hover", "border");
        }

        // the focus ring round the bar itself, not the column's whole height
        .decks-mana-values__column:focus-visible & {
            outline: map.get(s.$components, "mana-curve", "border") solid
                map.get(c.$components, "mana-curve", "hover", "border");
            outline-offset: map.get(s.$components, "mana-curve", "border");
        }
    }
}

// the tooltip renders outside this component (FloatingVue teleports it)
.decks-mana-values__decks {
    display: grid;
    grid-template-columns: auto 1fr auto;

    padding: 0;
    margin: 0;
    gap: 0.25rem 0.75ch;

    list-style: none;
}

.decks-mana-values__deck {
    display: grid;
    align-items: center;
    grid-template-columns: subgrid;
    grid-column: 1 / -1;
}

.decks-mana-values__average {
    font-variant-numeric: tabular-nums;
    text-align: end;
}
</style>
