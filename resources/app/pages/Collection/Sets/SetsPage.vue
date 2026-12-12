<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import SetCompletionMeter from "@/pages/Collection/Sets/SetCompletionMeter.vue";
import SetCompletionPanel from "@/pages/Collection/Sets/SetCompletionPanel.vue";
import SetCompletionViewSwitch from "@/pages/Collection/Sets/SetCompletionViewSwitch.vue";
import { filterSets, progressOf, SET_COMPLETION_SORTS, setsInView, sortSets } from "@/utils/setCompletion.ts";
import type { SetCompletionSort } from "@/utils/setCompletion.ts";
import MonoSelect from "Components/Form/Select/MonoSelect.vue";
import Badge from "Components/UI/Badge.vue";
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

const { view, sort, query, setSort } = useSetCompletionView();
const { formatDate, formatPrice } = useFormatting();
const { t } = useI18n();

const listedSets = computed(() => setsInView(props.sets, view.value));
const shownSets = computed(() => sortSets(filterSets(listedSets.value, query.value), sort.value, view.value));
const sortOptions = computed(() =>
    SET_COMPLETION_SORTS.map(value => ({ value, label: t(`pages.sets.sort.${value}`) }))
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
            <set-completion-panel :legend="$t('pages.sets.search.label')" class="sets-toolbar__search">
                <div class="form-group sets-search">
                    <div class="form-group__addon"><icon name="search" /></div>
                    <input
                        v-model="query"
                        type="search"
                        class="form-input"
                        :placeholder="$t('pages.sets.search.placeholder')"
                        :aria-label="$t('pages.sets.search.placeholder')"
                    />
                </div>
            </set-completion-panel>
            <set-completion-view-switch class="sets-toolbar__view" />
            <set-completion-panel :legend="$t('pages.sets.sort.label')" class="sets-toolbar__sort">
                <mono-select
                    class="sets-sort"
                    :options="sortOptions"
                    :selected="sort"
                    :sort="false"
                    :clearable="false"
                    addon-icon="sort"
                    @change="setSort($event as SetCompletionSort)"
                />
            </set-completion-panel>
        </div>
        <paragraph v-if="listedSets.length === 0">{{ $t("pages.sets.none_in_view") }}</paragraph>
        <paragraph v-else-if="shownSets.length === 0">{{ $t("pages.sets.search.none", { query }) }}</paragraph>
        <ul v-else class="sets">
            <li v-for="set in shownSets" :key="set.code" class="sets__row">
                <img v-if="set.path" :src="set.path" alt="" class="sets__icon" />
                <span v-else class="sets__icon" />
                <span class="sets__name">
                    <Link :href="`/collection/sets/${set.code}`" class="sets__link">{{ set.name }}</Link>
                    <span class="sets__meta">
                        {{ set.code.toUpperCase() }}
                        <template v-if="set.released_at"> · {{ formatDate(set.released_at) }}</template>
                        · {{ $t(`pages.sets.type.${set.set_type}`) }}
                        <span v-if="set.value > 0" class="sets__value">· {{ formatPrice(set.value) }}</span>
                        <badge
                            v-if="view === 'set' && set.set === null"
                            v-tooltip="$t('pages.sets.master_only.explanation')"
                            type="info"
                            tabindex="0"
                            class="sets__badge"
                        >
                            {{ $t("pages.sets.master_only.label") }}
                        </badge>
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
    flex-wrap: wrap;

    margin: map.get(s.$pages, "sets", "toolbar-margin");
    gap: map.get(s.$pages, "sets", "toolbar-gap");

    &__search {
        flex: 1 1 16rem;
    }

    &__view {
        flex: 1 1 20rem;
    }

    // A size of its own: sized by its content, the panel would shrink to the
    // label picked, and the dropdown's list, as wide as the select, cut the
    // longer ones off.
    &__sort {
        flex: 1 1 16rem;
    }
}

.sets-search {
    flex-wrap: nowrap;

    gap: 0;

    .form-input {
        min-width: 0;

        flex: 1;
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
        position: relative;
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

        &:hover,
        &:focus-within {
            background-color: map.get(c.$pages, "sets", "row", "background", "hover");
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

    // The whole row is the set's link: the link's box stretches over it.
    &__link::after {
        position: absolute;
        inset: 0;

        content: "";
    }

    &__meta {
        display: flex;
        align-items: center;
        flex-wrap: wrap;

        gap: 0 0.5ch;

        color: map.get(c.$pages, "sets", "row", "muted");

        font-size: 0.875em;
    }

    // Above the row's stretched link, so its tooltip opens on hover.
    &__badge {
        position: relative;
        z-index: 1;

        padding: map.get(s.$pages, "sets", "badge", "padding");

        font-size: 0.875em;
        font-weight: 600;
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
