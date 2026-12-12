<script setup lang="ts">
/**
 * One control of the set completion pages, framed as a panel: a fieldset
 * whose legend heads the panel's content instead of sitting in its border.
 */
defineProps<{
    /** The panel's heading, already translated. */
    legend: string;
}>();
</script>

<template>
    <fieldset class="set-panel">
        <legend class="set-panel__legend">{{ legend }}</legend>
        <div class="set-panel__body"><slot /></div>
    </fieldset>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.set-panel {
    min-width: 0;
    padding: map.get(s.$pages, "sets", "panel", "padding");
    border: map.get(s.$pages, "sets", "panel", "border") solid map.get(c.$pages, "sets", "panel", "border");
    margin: 0;

    background-color: map.get(c.$pages, "sets", "panel", "background");
    border-radius: map.get(s.$pages, "sets", "panel", "radius");

    // Floated, a legend leaves the fieldset's border and lays out as content.
    &__legend {
        float: left;

        width: 100%;
        padding: 0;
        margin-block-end: map.get(s.$pages, "sets", "panel", "gap");

        color: map.get(c.$pages, "sets", "panel", "legend");

        font-weight: 600;
    }

    &__body {
        display: flex;

        clear: both;
        flex-direction: column;

        gap: map.get(s.$pages, "sets", "panel", "gap");
    }
}
</style>
