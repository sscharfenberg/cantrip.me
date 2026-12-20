<script setup lang="ts">
/**
 * Scryfall's logo, sized like an `Icon`. It keeps its own colours, which the
 * icon sprite cannot, so it is an image rather than a sprite icon. Decorative
 * by default, beside a label that names Scryfall; pass `alt` where it stands
 * alone.
 */
import { computed } from "vue";
const props = withDefaults(
    defineProps<{
        /** An `Icon` size: 0 tiny … 5 max. */
        size?: 0 | 1 | 2 | 3 | 4 | 5;
        /** The image's text; empty while a label beside it names Scryfall. */
        alt?: string;
    }>(),
    { size: 2, alt: "" }
);
/** The logo as Vite serves it. */
const src = new URL("../../assets/images/scryfall.svg", import.meta.url).href;
/** The `Icon` size classes, by size. */
const SIZES = ["tiny", "small", "medium", "large", "xlarge", "max"] as const;
const classes = computed(() => ["icon", SIZES[props.size], "scryfall-logo"]);
</script>

<template>
    <img :src="src" :alt="alt" :class="classes" />
</template>
