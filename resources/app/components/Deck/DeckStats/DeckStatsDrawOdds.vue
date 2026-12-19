<script setup lang="ts">
/******************************************************************************
 * DeckStatsDrawOdds
 * How likely the deck is to have drawn at least 1, 2 or 3 cards of a group
 * by each of its first eight turns, on the play or on the draw — in a
 * multiplayer format every player draws on turn 1, so it asks neither
 * (`playsMultiplayer`). A group is
 * one of the deck view's groups (card types or the user's own groups) or
 * all lands, wherever they are grouped. The library is the main deck: the
 * command zone and the companion start outside it, the sideboard and
 * maybeboard are no part of it.
 *****************************************************************************/
import { computed, ref, useId } from "vue";
import { useI18n } from "vue-i18n";
import { DRAW_ODDS_AT_LEAST, drawOddsTable } from "@/utils/drawOdds.ts";
import { playsMultiplayer } from "@/utils/formatGame.ts";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import MonoSelect from "Components/Form/Select/MonoSelect.vue";
import Headline from "Components/UI/Headline.vue";
import { useDeckSections } from "Composables/useDeckSections.ts";
import type { DeckCardRow, DeckCategoryRow } from "Types/deckPage.ts";

const props = defineProps<{
    cards: DeckCardRow[];
    categories: DeckCategoryRow[];
    /** The deck's format: whether its games are multiplayer. */
    format: string;
}>();

const { t, locale } = useI18n();

/** The option counting every land of the main deck, whatever its group. */
const LANDS = "lands";

const mainDeck = computed(() => props.cards.filter(card => card.zone === "main"));
const library = computed(() => mainDeck.value.reduce((sum, card) => sum + card.quantity, 0));

/** The deck view's main-deck groups, as the text view shows them. */
const { allGroups } = useDeckSections(
    () => mainDeck.value,
    () => [],
    () => null,
    () => props.categories,
    () => "name",
    () => false,
    t,
    ref(null)
);

/** What can be counted: all lands, then each group but the lands' type group, which "all lands" covers. */
const choices = computed(() => [
    {
        value: LANDS,
        label: t("pages.deck.groups.land"),
        count: mainDeck.value
            .filter(card => card.type_line.includes("Land"))
            .reduce((sum, card) => sum + card.quantity, 0)
    },
    ...allGroups.value
        .filter(group => group.zone === "main" && group.key !== "land")
        .map(group => ({ value: group.key, label: group.label, count: group.count }))
]);

const selected = ref(LANDS);
/** The choice counted: the selected one while it exists, else all lands. */
const choice = computed(() => choices.value.find(c => c.value === selected.value) ?? choices.value[0]);
const options = computed(() => choices.value.map(c => ({ value: c.value, label: `${c.label} (${c.count})` })));

/** Every player draws on turn 1 of a multiplayer game, as on the draw. */
const multiplayer = computed(() => playsMultiplayer(props.format));
const onThePlay = ref(true);
const playName = useId();
const playOptions = computed(() => [
    { value: "play", label: "pages.deck.stats.draw_odds.play", checked: onThePlay.value },
    { value: "draw", label: "pages.deck.stats.draw_odds.draw", checked: !onThePlay.value }
]);
const onPlayChange = (event: Event): void => {
    onThePlay.value = (event.target as HTMLInputElement).value === "play";
};

const rows = computed(() => drawOddsTable(library.value, choice.value.count, onThePlay.value && !multiplayer.value));

/** A chance as a whole percentage, never rounding a possible draw to 0 % or an uncertain one to 100 %. */
const formatChance = (chance: number): string => {
    const percent = (value: number): string =>
        value.toLocaleString(locale.value, { style: "percent", maximumFractionDigits: 0 });
    if (chance > 0 && chance < 0.005) return `<${percent(0.01)}`;
    if (chance < 1 && chance >= 0.995) return `>${percent(0.99)}`;
    return percent(chance);
};
</script>

<template>
    <section class="draw-odds">
        <headline :size="4">{{ t("pages.deck.stats.draw_odds.title") }}</headline>
        <p v-if="library === 0" class="draw-odds__empty">{{ t("pages.deck.stats.draw_odds.empty") }}</p>
        <template v-else>
            <div class="draw-odds__controls">
                <mono-select
                    class="draw-odds__group"
                    :options="options"
                    :selected="choice.value"
                    :placeholder="t('pages.deck.stats.draw_odds.group')"
                    :sort="false"
                    :clearable="false"
                    @change="(value: string) => (selected = value)"
                />
                <radio-button-group
                    v-if="!multiplayer"
                    :name="playName"
                    :radio-buttons="playOptions"
                    layout="row"
                    @change="onPlayChange"
                />
                <p v-else class="draw-odds__multiplayer">{{ t("pages.deck.stats.draw_odds.multiplayer") }}</p>
            </div>
            <table class="dt__table draw-odds__table">
                <caption class="draw-odds__caption">
                    {{ t("pages.deck.stats.draw_odds.summary", { count: choice.count, library, group: choice.label }) }}
                </caption>
                <thead class="dt-head">
                    <tr>
                        <th scope="col">{{ t("pages.deck.stats.draw_odds.turn") }}</th>
                        <th scope="col">{{ t("pages.deck.stats.draw_odds.seen") }}</th>
                        <th v-for="atLeast in DRAW_ODDS_AT_LEAST" :key="atLeast" scope="col">
                            {{ t("pages.deck.stats.draw_odds.at_least", { count: atLeast }) }}
                        </th>
                    </tr>
                </thead>
                <tbody class="dt-body">
                    <tr v-for="row in rows" :key="row.turn">
                        <th scope="row">{{ row.turn }}</th>
                        <td>{{ row.seen }}</td>
                        <td v-for="(chance, index) in row.chances" :key="index">{{ formatChance(chance) }}</td>
                    </tr>
                </tbody>
            </table>
            <p class="draw-odds__explanation">{{ t("pages.deck.stats.draw_odds.explanation") }}</p>
        </template>
    </section>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

$radius: map.get(s.$components, "code-block", "radius");
$inner-radius: calc(#{$radius} - #{map.get(s.$components, "datatable", "border")});

.draw-odds {
    &__controls {
        display: flex;
        align-items: center;
        flex-wrap: wrap;

        margin-bottom: 0.5rem;
        gap: 0.5rem 1rem;
    }

    &__group {
        min-width: 14rem;
    }

    &__multiplayer {
        margin: 0;

        font-size: 0.9rem;
    }

    // a data table's look, rounded like the help pages' tables; shown at every
    // width (the data table hides itself in a narrow container for its cards)
    &__table {
        display: table;

        width: 100%;
        max-width: 36rem;

        border-radius: $radius;

        font-variant-numeric: tabular-nums;

        th,
        td {
            text-align: end;
        }

        th:first-child {
            text-align: start;
        }

        thead th:first-child {
            border-top-left-radius: $inner-radius;
        }

        thead th:last-child {
            border-top-right-radius: $inner-radius;
        }

        // the turn: a row header, styled as the row's other cells
        tbody th {
            padding: map.get(s.$components, "datatable", "padding", "td");
            border-right: map.get(s.$components, "datatable", "border") solid
                map.get(c.$components, "datatable", "border");

            color: map.get(c.$components, "datatable", "td", "surface");

            font-weight: 600;
        }

        tbody tr:nth-child(odd) th {
            background-color: map.get(c.$components, "datatable", "td", "background", "odd");
        }

        tbody tr:nth-child(even) th {
            background-color: map.get(c.$components, "datatable", "td", "background", "even");
        }

        tbody tr:not(:last-child) th {
            border-bottom: map.get(s.$components, "datatable", "border") solid
                map.get(c.$components, "datatable", "border");
        }

        tbody tr:last-child th {
            border-bottom-left-radius: $inner-radius;
        }

        tbody tr:last-child td:last-child {
            border-bottom-right-radius: $inner-radius;
        }
    }

    &__caption {
        margin-bottom: 0.25rem;

        text-align: start;
    }

    &__explanation,
    &__empty {
        margin: 0.5rem 0 0;

        font-size: 0.9rem;
    }
}
</style>
