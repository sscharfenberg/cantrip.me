<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { computed } from "vue";
import SetCompletionMeter from "@/pages/Collection/Sets/SetCompletionMeter.vue";
import SetCompletionViewSwitch from "@/pages/Collection/Sets/SetCompletionViewSwitch.vue";
import { progressOf, sortSets } from "@/utils/setCompletion.ts";
import type { SetCompletionSort } from "@/utils/setCompletion.ts";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import { useFormatting } from "Composables/useFormatting.ts";
import { useSetCompletionView } from "Composables/useSetCompletionView.ts";
import type { SetCompletionRow } from "Types/setCompletion";

const props = defineProps<{
    sets: SetCompletionRow[];
}>();

const { view, sort, setSort } = useSetCompletionView();
const { formatDate } = useFormatting();

const sortedSets = computed(() => sortSets(props.sets, sort.value, view.value));
const sortOptions = computed(() =>
    (["completion", "released", "name"] as const).map(value => ({
        value,
        label: `pages.sets.sort.${value}`,
        checked: sort.value === value
    }))
);

const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    { labelKey: "pages.collection.link", href: "/collection", icon: "collection" },
    { labelKey: "pages.sets.link", href: "/collection/sets" }
]);
</script>

<template>
    <Head
        ><title>{{ $t("pages.sets.title") }}</title></Head
    >
    <headline>
        <icon name="collection" :size="3" />
        {{ $t("pages.sets.title") }}
    </headline>
    <paragraph>{{ $t("pages.sets.explanation") }}</paragraph>
    <template v-if="sets.length">
        <div class="sets-toolbar">
            <set-completion-view-switch />
            <fieldset class="sets-toolbar__sort">
                <legend class="sets-toolbar__legend">{{ $t("pages.sets.sort.label") }}</legend>
                <radio-button-group
                    name="set_completion_sort"
                    layout="row"
                    :radio-buttons="sortOptions"
                    @change="setSort(($event.target as HTMLInputElement).value as SetCompletionSort)"
                />
            </fieldset>
        </div>
        <ul class="sets">
            <li v-for="set in sortedSets" :key="set.code" class="sets__row">
                <img v-if="set.path" :src="set.path" alt="" class="sets__icon" />
                <span v-else class="sets__icon" />
                <span class="sets__name">
                    <Link :href="`/collection/sets/${set.code}`" class="sets__link">{{ set.name }}</Link>
                    <span class="sets__meta">
                        {{ set.code.toUpperCase() }}
                        <template v-if="set.released_at"> · {{ formatDate(set.released_at) }}</template>
                        · {{ $t(`pages.sets.type.${set.set_type}`) }}
                        <template v-if="view === 'set' && set.set === null">
                            · {{ $t("pages.sets.master_only") }}
                        </template>
                    </span>
                </span>
                <set-completion-meter class="sets__meter" :progress="progressOf(set, view)" />
            </li>
        </ul>
    </template>
    <template v-else>
        <paragraph>{{ $t("pages.sets.none") }}</paragraph>
        <Link href="/collection/add" class="btn-default">
            <icon name="add" />
            {{ $t("pages.add_cards.link") }}
        </Link>
    </template>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.sets-toolbar {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;

    margin: map.get(s.$pages, "sets", "toolbar-margin");
    gap: 1rem 2rem;

    &__sort {
        padding: 0;
        border: 0;
        margin: 0;
    }

    &__legend {
        padding: 0;

        font-weight: 600;
    }
}

.sets {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;

    list-style: none;

    &__row {
        display: grid;
        align-items: center;
        grid-template-columns: auto minmax(0, 1fr) minmax(10rem, 20rem);

        padding: map.get(s.$pages, "sets", "row", "padding");
        border: map.get(s.$pages, "sets", "row", "border") solid map.get(c.$pages, "sets", "row", "border");
        border-block-end-width: 0;
        gap: map.get(s.$pages, "sets", "row", "gap");

        background-color: map.get(c.$pages, "sets", "row", "background", "odd");

        &:nth-child(even) {
            background-color: map.get(c.$pages, "sets", "row", "background", "even");
        }

        &:first-child {
            border-start-start-radius: map.get(s.$pages, "sets", "row", "radius");
            border-start-end-radius: map.get(s.$pages, "sets", "row", "radius");
        }

        &:last-child {
            border-block-end-width: map.get(s.$pages, "sets", "row", "border");

            border-end-end-radius: map.get(s.$pages, "sets", "row", "radius");
            border-end-start-radius: map.get(s.$pages, "sets", "row", "radius");
        }

        @media (width < 40rem) {
            grid-template-columns: auto minmax(0, 1fr);
        }
    }

    &__icon {
        width: map.get(s.$pages, "sets", "row", "icon");
        height: map.get(s.$pages, "sets", "row", "icon");
    }

    &__name {
        display: flex;
        flex-direction: column;
    }

    &__meta {
        color: map.get(c.$pages, "sets", "row", "muted");

        font-size: 0.875em;
    }

    &__meter {
        @media (width < 40rem) {
            grid-column: 1 / -1;
        }
    }
}
</style>

<style lang="scss">
// Set icons are black-filled SVGs; dark mode needs them inverted (doesn't work scoped).
@use "Abstracts/mixins" as m;

@include m.theme-dark(".sets__icon") {
    filter: invert(1);
}
</style>
