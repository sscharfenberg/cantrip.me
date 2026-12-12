<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import SetCompletionMeter from "@/pages/Collection/Sets/SetCompletionMeter.vue";
import SetCompletionViewSwitch from "@/pages/Collection/Sets/SetCompletionViewSwitch.vue";
import { progressOf } from "@/utils/setCompletion.ts";
import CardPreviewModal from "Components/Card/CardPreviewModal.vue";
import Switch from "Components/Form/Switch.vue";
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

const { view } = useSetCompletionView();
const { formatDate } = useFormatting();
const onlyMissing = ref(false);
const previewId = ref<string | null>(null);

/** The set view reads the set as printed only where Scryfall knows its size. */
const isAsPrinted = computed(() => view.value === "set" && props.progress.set !== null);
const isMissing = (printing: SetCompletionPrinting): boolean =>
    isAsPrinted.value ? printing.missing_in_set : printing.owned === 0;
const shownPrintings = computed(() =>
    props.printings.filter(
        printing => (!isAsPrinted.value || printing.in_set) && (!onlyMissing.value || isMissing(printing))
    )
);
const missingCount = computed(() => {
    const progress = progressOf(props.progress, view.value);
    return progress.total - progress.owned;
});
const missingListUrl = computed(
    () => `/collection/sets/${props.set.code}/missing?view=${isAsPrinted.value ? "set" : "master"}`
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
        <template v-if="set.printed_size"> · {{ $t("pages.sets.printed_size", { size: set.printed_size }) }}</template>
    </paragraph>
    <div class="set-toolbar">
        <set-completion-view-switch />
        <set-completion-meter class="set-toolbar__meter" :progress="progressOf(progress, view)" />
    </div>
    <paragraph v-if="view === 'set' && progress.set === null">{{ $t("pages.sets.master_only_explanation") }}</paragraph>
    <div class="set-actions">
        <Switch
            ref-id="set_completion_only_missing"
            :label="$t('pages.sets.only_missing')"
            :checked-initially="onlyMissing"
            @change="onlyMissing = $event"
        />
        <label for="set_completion_only_missing">{{ $t("pages.sets.only_missing") }}</label>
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
            <button type="button" class="printing__card" @click="previewId = printing.id">
                <img
                    v-if="printing.image"
                    :src="printing.image"
                    :alt="printing.name"
                    class="printing__image"
                    loading="lazy"
                    width="488"
                    height="680"
                />
                <span v-else class="printing__image printing__image--none">{{ printing.name }}</span>
            </button>
            <span class="printing__caption">
                <span class="printing__number">#{{ printing.collector_number }}</span>
                <span v-if="printing.owned > 0" class="printing__owned">
                    {{ $t("pages.sets.owned", { count: printing.owned }) }}
                </span>
                <span v-else-if="isMissing(printing)" class="printing__owned">{{ $t("pages.sets.missing") }}</span>
                <span v-if="printing.proxies > 0" class="printing__proxies">
                    <icon name="print" :size="1" />
                    {{ $t("pages.sets.proxies", { count: printing.proxies }) }}
                </span>
            </span>
        </li>
    </ul>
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
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;

    margin: map.get(s.$pages, "sets", "toolbar-margin");
    gap: 1rem 2rem;

    &__meter {
        flex: 0 1 25rem;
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

    &__card {
        display: block;

        width: 100%;

        padding: 0;
        border: map.get(s.$pages, "sets", "printing", "missing-border") dashed transparent;

        background: none;
        border-radius: map.get(s.$pages, "sets", "printing", "radius");

        cursor: pointer;
    }

    &__image {
        display: block;

        width: 100%;
        height: auto;

        aspect-ratio: 488 / 680;

        border-radius: map.get(s.$pages, "sets", "printing", "radius");

        &--none {
            display: flex;
            align-items: center;
            justify-content: center;

            padding: 1ch;

            text-align: center;
        }
    }

    &--missing &__card {
        border-color: map.get(c.$pages, "sets", "printing", "missing-border");
    }

    &--missing &__image {
        opacity: 0.45;

        filter: grayscale(1);
    }

    &__caption {
        display: flex;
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
