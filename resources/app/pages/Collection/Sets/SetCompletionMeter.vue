<script setup lang="ts">
import { computed } from "vue";
import { completionOf, percentOf } from "@/utils/setCompletion.ts";
import type { SetProgress } from "Types/setCompletion";

const props = defineProps<{
    progress: SetProgress;
}>();

const percent = computed(() => percentOf(props.progress));
const isComplete = computed(() => props.progress.total > 0 && props.progress.owned >= props.progress.total);
/** The bar's width, unrounded so a few cards of a big set still show. */
const width = computed(() => `${completionOf(props.progress) * 100}%`);
</script>

<template>
    <span class="set-meter" :class="{ 'set-meter--complete': isComplete }">
        <span class="set-meter__track" aria-hidden="true">
            <span class="set-meter__bar" :style="{ width }" />
        </span>
        <span class="set-meter__text">
            {{ $t("pages.sets.progress", { owned: progress.owned, total: progress.total, percent }) }}
        </span>
    </span>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.set-meter {
    display: flex;
    align-items: center;

    gap: 1ch;

    &__track {
        overflow: hidden;

        min-width: 4rem;
        height: map.get(s.$pages, "sets", "meter", "height");
        flex: 1 1 auto;

        background-color: map.get(c.$pages, "sets", "meter", "track");
        border-radius: map.get(s.$pages, "sets", "meter", "radius");
    }

    &__bar {
        display: block;

        height: 100%;

        background-color: map.get(c.$pages, "sets", "meter", "bar");
    }

    &--complete &__bar {
        background-color: map.get(c.$pages, "sets", "meter", "complete");
    }

    &__text {
        min-width: 16ch;
        flex: 0 0 auto;

        font-variant-numeric: tabular-nums;
        text-align: end;
        white-space: nowrap;
    }
}
</style>
