<script setup lang="ts">
import { Link } from "@inertiajs/vue3";

const emit = defineEmits(["close"]);

defineProps<{
    /** Currency code (e.g. `"eur"`, `"usd"`). */
    currency: string;
    /** Display label for the currency option. */
    label: string;
    /** Whether this option is currently active. */
    selected: boolean;
}>();
</script>

<template>
    <Link
        class="menu-switch__item"
        :class="{ 'menu-switch__item--selected': selected }"
        :href="'/currency/' + currency"
        method="post"
        @click="emit('close')"
        as="button"
    >
        {{ label }}
    </Link>
</template>
