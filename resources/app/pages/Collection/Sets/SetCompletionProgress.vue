<script setup lang="ts">
/******************************************************************************
 * A set page's completion at a glance: the percentage large, a thick
 * framed bar, and how many cards are owned and missing. The set list's rows
 * keep the compact `SetCompletionMeter`.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import SetCompletionPanel from "@/pages/Collection/Sets/SetCompletionPanel.vue";
import { completionOf, percentOf } from "@/utils/setCompletion.ts";
import Icon from "Components/UI/Icon.vue";
import type { SetProgress } from "Types/setCompletion";

const props = defineProps<{
    progress: SetProgress;
}>();

const percent = computed(() => percentOf(props.progress));
const missing = computed(() => Math.max(props.progress.total - props.progress.owned, 0));
const isComplete = computed(() => props.progress.total > 0 && missing.value === 0);
const { t } = useI18n();
/** "2 of 303 cards owned · 301 missing"; a complete set names nothing missing. */
const counts = computed(() => {
    const owned = t("pages.sets.summary.owned", { owned: props.progress.owned, total: props.progress.total });
    return missing.value > 0 ? `${owned} · ${t("pages.sets.summary.missing", missing.value)}` : owned;
});
/** The bar's width, unrounded so a few cards of a big set still show. */
const width = computed(() => `${completionOf(props.progress) * 100}%`);
</script>

<template>
    <set-completion-panel :legend="$t('pages.sets.summary.label')">
        <div class="set-progress" :class="{ 'set-progress--complete': isComplete }">
            <span class="set-progress__percent">
                <icon v-if="isComplete" name="check" :size="2" />
                {{ $t("pages.sets.summary.percent", { percent }) }}
            </span>
            <span class="set-progress__counts">{{ counts }}</span>
            <span class="set-progress__track" aria-hidden="true">
                <span class="set-progress__bar" :style="{ width }" />
            </span>
        </div>
    </set-completion-panel>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.set-progress {
    display: grid;
    align-items: baseline;
    grid-template-columns: auto minmax(0, 1fr);

    gap: map.get(s.$pages, "sets", "progress", "gap");

    &__percent {
        display: inline-flex;
        align-items: center;

        gap: 0.5ch;

        font-size: map.get(s.$pages, "sets", "progress", "percent");
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        line-height: 1;
    }

    &__counts {
        color: map.get(c.$pages, "sets", "panel", "muted");

        font-variant-numeric: tabular-nums;
        text-align: end;
    }

    &__track {
        grid-column: 1 / -1;

        overflow: hidden;

        height: map.get(s.$pages, "sets", "progress", "track");

        border: map.get(s.$pages, "sets", "progress", "border") solid map.get(c.$pages, "sets", "meter", "border");

        background-color: map.get(c.$pages, "sets", "meter", "track");
        border-radius: map.get(s.$pages, "sets", "progress", "radius");
    }

    &__bar {
        display: block;

        height: 100%;

        background-color: map.get(c.$pages, "sets", "meter", "bar");
    }

    &--complete &__percent {
        color: map.get(c.$pages, "sets", "meter", "complete");
    }

    &--complete &__bar {
        background-color: map.get(c.$pages, "sets", "meter", "complete");
    }
}
</style>
