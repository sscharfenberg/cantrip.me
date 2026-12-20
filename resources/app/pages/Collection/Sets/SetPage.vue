<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import SetCompletionPanel from "@/pages/Collection/Sets/SetCompletionPanel.vue";
import SetCompletionProgress from "@/pages/Collection/Sets/SetCompletionProgress.vue";
import SetCompletionViewSwitch from "@/pages/Collection/Sets/SetCompletionViewSwitch.vue";
import SetPrintingImage from "@/pages/Collection/Sets/SetPrintingImage.vue";
import { progressOf } from "@/utils/setCompletion.ts";
import CardPreviewModal from "Components/Card/CardPreviewModal/CardPreviewModal.vue";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import Badge from "Components/UI/Badge.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import { useFormatting } from "Composables/useFormatting.ts";
import { useSetCompletionView } from "Composables/useSetCompletionView.ts";
import type { SetCompletionPrinting, SetCompletionSet, SetProgress } from "Types/setCompletion";

const props = defineProps<{
    set: SetCompletionSet;
    progress: { set: SetProgress | null; master: SetProgress };
    printings: SetCompletionPrinting[];
}>();

type PrintingFilter = "all" | "missing" | "collected";

const { view } = useSetCompletionView();
const { formatDate } = useFormatting();
const filter = ref<PrintingFilter>("all");
const previewId = ref<string | null>(null);

/** The main set view shows the main set where the set has one, else the master set. */
const isMainSet = computed(() => view.value === "set" && props.progress.set !== null);
const isMissing = (printing: SetCompletionPrinting): boolean =>
    isMainSet.value ? printing.missing_in_set : printing.owned === 0;
const isShownByFilter = (printing: SetCompletionPrinting): boolean => {
    if (filter.value === "missing") return isMissing(printing);
    if (filter.value === "collected") return printing.owned > 0;
    return true;
};
const shownPrintings = computed(() =>
    props.printings.filter(printing => (!isMainSet.value || printing.in_set) && isShownByFilter(printing))
);
const filterOptions = computed(() =>
    (["all", "missing", "collected"] as const).map(value => ({
        value,
        label: `pages.sets.filter.${value}`,
        checked: filter.value === value
    }))
);
const missingCount = computed(() => {
    const progress = progressOf(props.progress, view.value);
    return progress.total - progress.owned;
});
const missingListUrl = computed(
    () => `/collection/sets/${props.set.code}/missing?view=${isMainSet.value ? "set" : "master"}`
);

const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    { labelKey: "pages.collection.link", href: "/collection", icon: "collection" },
    { labelKey: "pages.sets.link", href: "/collection/sets" },
    { label: props.set.name, href: `/collection/sets/${props.set.code}` }
]);
</script>

<template>
    <Head
        ><title>{{ set.name }}</title></Head
    >
    <headline>
        <img v-if="set.path" :src="set.path" alt="" class="set-heading-icon" />
        {{ set.name }}
    </headline>
    <paragraph>
        {{ set.code.toUpperCase() }}
        <template v-if="set.released_at"> · {{ formatDate(set.released_at) }}</template>
        · {{ $t(`pages.sets.type.${set.set_type}`) }}
    </paragraph>
    <div class="set-toolbar">
        <set-completion-progress class="set-toolbar__progress" :progress="progressOf(progress, view)" />
        <set-completion-view-switch class="set-toolbar__view" />
        <set-completion-panel :legend="$t('pages.sets.filter.label')" class="set-toolbar__filter">
            <radio-button-group
                name="set_completion_filter"
                layout="row"
                :radio-buttons="filterOptions"
                @change="filter = ($event.target as HTMLInputElement).value as PrintingFilter"
            />
        </set-completion-panel>
    </div>
    <paragraph v-if="view === 'set' && progress.set === null">{{ $t("pages.sets.master_only.explanation") }}</paragraph>
    <div class="set-actions">
        <a v-if="missingCount > 0" :href="missingListUrl" class="btn-default" download>
            <icon name="download" />
            {{ $t("pages.sets.download_missing", { count: missingCount }) }}
        </a>
        <Link :href="`/collection/add?set=${set.code}`" class="btn-default">
            <icon name="add" />
            {{ $t("pages.sets.add_cards") }}
        </Link>
    </div>
    <ul v-if="shownPrintings.length" class="printings">
        <li
            v-for="printing in shownPrintings"
            :key="printing.id"
            class="printing"
            :class="{ 'printing--missing': isMissing(printing) }"
        >
            <set-printing-image
                :name="printing.name"
                :image="printing.image"
                :image-back="printing.image_back"
                :missing="isMissing(printing)"
                @preview="previewId = printing.id"
            />
            <span class="printing__caption">
                <span class="printing__number">#{{ printing.collector_number }}</span>
                <span v-if="printing.owned > 0" class="printing__owned">
                    {{ $t("pages.sets.owned", { count: printing.owned }) }}
                </span>
                <badge v-else-if="isMissing(printing)" type="error" class="printing__missing">
                    <icon name="warning" :size="0" />
                    {{ $t("pages.sets.missing") }}
                </badge>
                <span v-if="printing.proxies > 0" class="printing__proxies">
                    <icon name="print" :size="1" />
                    {{ $t("pages.sets.proxies", { count: printing.proxies }) }}
                </span>
            </span>
        </li>
    </ul>
    <paragraph v-else-if="filter === 'collected'">{{ $t("pages.sets.none_collected") }}</paragraph>
    <paragraph v-else>{{ $t("pages.sets.complete") }}</paragraph>
    <card-preview-modal v-if="previewId" :preview-url="`/cards/${previewId}/preview`" @close="previewId = null" />
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.set-heading-icon {
    width: 3rem;
    height: 3rem;
}

.set-toolbar {
    display: flex;
    flex-wrap: wrap;

    margin: map.get(s.$pages, "sets", "toolbar-margin");
    gap: map.get(s.$pages, "sets", "toolbar-gap");

    &__progress {
        flex: 1 1 100%;
    }

    &__view {
        flex: 2 1 20rem;
    }

    &__filter {
        flex: 1 1 16rem;
    }
}

.set-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    margin: map.get(s.$pages, "sets", "toolbar-margin");
    gap: 1rem;

    > .btn-default:first-of-type {
        margin-inline-start: auto;
    }
}

.printings {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(map.get(s.$pages, "sets", "printings", "column"), 1fr));

    padding: 0;
    margin: 0;
    gap: map.get(s.$pages, "sets", "printings", "gap");

    list-style: none;
}

.printing {
    display: flex;
    flex-direction: column;

    gap: 0.25rem;

    &__caption {
        display: flex;
        align-items: center;
        flex-wrap: wrap;

        gap: 0 1ch;

        font-size: 0.875em;
    }

    &__number {
        font-variant-numeric: tabular-nums;
    }

    &__owned,
    &__proxies {
        color: map.get(c.$pages, "sets", "row", "muted");
    }

    &__missing {
        padding: map.get(s.$pages, "sets", "badge", "padding");

        font-size: 0.875em;
        font-weight: 600;
    }

    &__proxies {
        display: inline-flex;
        align-items: center;

        gap: 0.5ch;
    }
}
</style>

<style lang="scss">
// Set icons are black-filled SVGs; dark mode needs them inverted (doesn't work scoped).
@use "Abstracts/mixins" as m;

@include m.theme-dark(".set-heading-icon") {
    filter: invert(1);
}
</style>
