<script setup lang="ts">
/**
 * The API help pages link each other: the overview (tokens, limits, terms)
 * and one page for each endpoint. The page it sits on is left out.
 */
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import Icon from "Components/UI/Icon.vue";
import LinkGroup from "Components/UI/LinkGroup.vue";

export type ApiHelpPage = "overview" | "decks" | "containers" | "stats";

const props = defineProps<{
    /** The page the navigation sits on. */
    current: ApiHelpPage;
}>();

/** Every API help page: its key, address and icon. */
const PAGES = [
    ["overview", "/help/api", "docs"],
    ["decks", "/help/api/decks", "deck"],
    ["containers", "/help/api/containers", "storage"],
    ["stats", "/help/api/stats", "chart"]
] as const;

const others = computed(() => PAGES.filter(([page]) => page !== props.current));
</script>

<template>
    <link-group :label="$t('pages.help.api.nav.label')" class="api-help-nav">
        <Link v-for="[page, href, icon] in others" :key="page" :href="href" class="btn-default">
            <icon :name="icon" />
            {{ $t(`pages.help.api.nav.${page}`) }}
        </Link>
    </link-group>
</template>

<style scoped lang="scss">
.api-help-nav {
    margin: 1em 0;
}
</style>
