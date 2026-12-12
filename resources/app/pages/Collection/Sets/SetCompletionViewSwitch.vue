<script setup lang="ts">
import { computed } from "vue";
import SetCompletionPanel from "@/pages/Collection/Sets/SetCompletionPanel.vue";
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
    <set-completion-panel :legend="$t('pages.sets.view.label')">
        <radio-button-group
            name="set_completion_view"
            layout="row"
            :radio-buttons="options"
            @change="setView(($event.target as HTMLInputElement).value as SetCompletionView)"
        />
        <p class="set-view__explanation">{{ $t(`pages.sets.view.${view}_explanation`) }}</p>
    </set-completion-panel>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;

.set-view__explanation {
    margin: 0;

    color: map.get(c.$pages, "sets", "panel", "muted");

    font-size: 0.875em;
}
</style>
