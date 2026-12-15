<script setup lang="ts">
/**
 * A card search box's input with its (i) button inside it, at the end of
 * the field: wrap the `<input>` in this. The input keeps room for the
 * button, so typed text never runs under it.
 */
import SearchTokensHelp from "./SearchTokensHelp.vue";
defineProps<{
    /**
     * A search is running and the box's spinner shows where the (i) sits:
     * the button steps aside meanwhile — out of sight and out of the tab
     * order, its help still open if it was (the modal lives in `<body>`).
     */
    busy?: boolean;
}>();
</script>

<template>
    <div class="search-tokens-field">
        <slot />
        <search-tokens-help class="search-tokens-field__help" :class="{ 'search-tokens-field__help--hidden': busy }" />
    </div>
</template>

<style lang="scss" scoped>
.search-tokens-field {
    position: relative;

    min-width: 0;

    flex: 1 1 auto;

    :deep(input) {
        width: 100%;
        padding-inline-end: 2.5rem;
    }

    &__help {
        display: flex;
        position: absolute;
        inset: 0 0.75rem 0 auto;
        align-items: center;

        &--hidden {
            visibility: hidden;
        }
    }
}
</style>
