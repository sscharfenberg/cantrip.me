<script setup lang="ts">
/******************************************************************************
 * The steps of a longer task, each pending, running, done or failed: a
 * measurable step shows a bar with its percentage, one the server works on
 * shows a spinner, a finished one a check. Steps stay listed once done, so
 * a task that finishes in a blink still shows what happened.
 *
 * The bar is a gradient from red to green the full width of its track,
 * uncovered from the left as the step goes on: a cover over what is still to
 * come shrinks to nothing, with the percentage on top.
 *****************************************************************************/
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";

export type ProgressStepState = "pending" | "active" | "done" | "failed";

export type ProgressStep = {
    key: string;
    label: string;
    state: ProgressStepState;
    /** 0–100 for a step whose progress is known; leave it out for a spinner. */
    progress?: number | null;
    /** A line below the label: what was found, or why the step failed. */
    detail?: string;
};

defineProps<{
    steps: ProgressStep[];
}>();
</script>

<template>
    <ol class="progress-steps" aria-live="polite">
        <li
            v-for="step in steps"
            :key="step.key"
            class="progress-steps__step"
            :class="`progress-steps__step--${step.state}`"
            :aria-current="step.state === 'active' ? 'step' : undefined"
        >
            <span class="progress-steps__marker" aria-hidden="true">
                <icon v-if="step.state === 'done'" name="check" />
                <icon v-else-if="step.state === 'failed'" name="error" />
                <loading-spinner v-else-if="step.state === 'active' && step.progress == null" :size="1.5" branded />
                <span v-else class="progress-steps__dot" />
            </span>
            <span class="progress-steps__body">
                <span class="progress-steps__label">
                    {{ step.label }}
                    <span class="sr-only">({{ $t(`components.progress_steps.states.${step.state}`) }})</span>
                </span>
                <span
                    v-if="step.progress != null && step.state !== 'pending'"
                    class="progress-steps__bar"
                    role="progressbar"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-valuenow="step.progress"
                    :aria-label="step.label"
                    :style="{ '--progress': `${step.progress}%` }"
                >
                    <span class="progress-steps__fill"><span class="progress-steps__cover" /></span>
                    <span class="progress-steps__value" aria-hidden="true">{{ step.progress }}%</span>
                </span>
                <span v-if="step.detail" class="progress-steps__detail">
                    {{ step.detail }}
                </span>
            </span>
        </li>
    </ol>
</template>

<style lang="scss" scoped>
/*
 * styles can be found in
 * resources/app/styles/components/pogress/_progress-steps.scss
 */
</style>
