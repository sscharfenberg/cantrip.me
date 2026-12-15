<script setup lang="ts">
/**
 * Preformatted code or data, as the help pages show a request or an answer:
 * monospace, kept as written, scrolling sideways rather than wrapping. The
 * code is the slot's text, so Vue escapes it like any other text.
 */
defineProps<{
    /** What the block shows, for screen readers ("Example request"). */
    label?: string;
}>();
</script>

<template>
    <pre class="code-block" :aria-label="label" tabindex="0"><code><slot /></code></pre>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/typography" as t;

.code-block {
    overflow-x: auto;

    padding: map.get(s.$components, "code-block", "padding");
    border: map.get(s.$components, "code-block", "border") solid map.get(c.$components, "code-block", "border");

    /* A paragraph's and a list's margin: between them the larger one wins, and a headline after the block keeps its distance. */
    margin: 1em 0;

    background-color: map.get(c.$components, "code-block", "background");
    color: map.get(c.$components, "code-block", "surface");
    border-radius: map.get(s.$components, "code-block", "radius");

    font-family: map.get(t.$components, "code-block");
    font-size: map.get(s.$components, "code-block", "font-size");
    line-height: 1.5;
    white-space: pre;
}
</style>
