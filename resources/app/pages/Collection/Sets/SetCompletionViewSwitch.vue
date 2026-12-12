<script setup lang="ts">
import { computed } from "vue";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import { useSetCompletionView } from "Composables/useSetCompletionView.ts";
import type { SetCompletionView } from "Types/setCompletion";

const { view, setView } = useSetCompletionView();

const options = computed(() =>
    (["set", "master"] as const).map(value => ({
        value,
        label: `pages.sets.view.${value}`,
        checked: view.value === value
    }))
);
</script>

<template>
    <fieldset class="set-view">
        <legend class="set-view__legend">{{ $t("pages.sets.view.label") }}</legend>
        <radio-button-group
            name="set_completion_view"
            layout="row"
            :radio-buttons="options"
            @change="setView(($event.target as HTMLInputElement).value as SetCompletionView)"
        />
        <p class="set-view__explanation">{{ $t(`pages.sets.view.${view}_explanation`) }}</p>
    </fieldset>
</template>

<style lang="scss" scoped>
.set-view {
    padding: 0;
    border: 0;
    margin: 0;

    &__legend {
        padding: 0;

        font-weight: 600;
    }

    &__explanation {
        margin: 0;

        font-size: 0.875em;
    }
}
</style>
