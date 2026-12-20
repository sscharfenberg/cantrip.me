<script setup lang="ts">
/**
 * /help/api/stats — the statistics as JSON: a token's own account's, as its
 * decks and collection pages count them, and the whole site's, as the
 * welcome page does (`PublicStatsController`, `PublicStats`). The same as
 * docs/api.md § Statistics; change both together, and the API with them.
 */
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import CodeBlock from "Components/UI/CodeBlock.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import ApiFieldTable from "./ApiFieldTable.vue";
import ApiHelpNav from "./ApiHelpNav.vue";
const props = defineProps<{
    /** The API's base address on this server, e.g. https://cantrip.me/api/v1. */
    baseUrl: string;
    /** How long the site's statistics are kept, in minutes. */
    siteCacheMinutes: number;
}>();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.api.link", href: "/help/api" }, { labelKey: "pages.help.api.nav.stats" }]);

/** Both requests, a line each: a line break in the template itself would be collapsed. */
const requests = computed(() => `GET ${props.baseUrl}/stats/account\nGET ${props.baseUrl}/stats/site`);
const request = computed(() => `curl -H "Authorization: Bearer cantrip_…" ${props.baseUrl}/stats/account`);
const answer = JSON.stringify(
    {
        data: {
            currency: "eur",
            decks: {
                total: 4,
                worth: { total: 1234.56, average: 308.64, median: 251.3 },
                formats: { commander: 3, modern: 1 },
                states: { planned: 1, built: 2, archived: 1 },
                colors: { W: 2, U: 3, B: 1, R: 1, G: 2 },
                card_types: {
                    Land: 141,
                    Creature: 112,
                    Instant: 38,
                    Sorcery: 31,
                    Artifact: 29,
                    Enchantment: 22,
                    Planeswalker: 3,
                    Battle: 0
                }
            },
            collection: {
                cards: 2817,
                unique_cards: 1934,
                containers: 6,
                worth: 4182.75,
                container_types: { binder: 3, deckbox: 2, box: 1 },
                rarities: { common: 1406, uncommon: 803, rare: 512, mythic: 96 },
                top_sets: [
                    { code: "cmm", name: "Commander Masters", cards: 214 },
                    { code: "mh3", name: "Modern Horizons 3", cards: 187 }
                ],
                most_valuable_card: { name: "The One Ring", price: 64.9, printings_owned: 1 },
                most_owned_card: { name: "Sol Ring", copies: 9, printings_owned: 4 }
            }
        }
    },
    null,
    2
);

/** The answer's fields: name and JSON type. */
const STATS_FIELDS = [
    ["currency", "string"],
    ["decks", "object"],
    ["collection", "object"]
] as const;
/** The deck statistics' fields. */
const DECK_FIELDS = [
    ["total", "integer"],
    ["worth", "object"],
    ["formats", "object"],
    ["states", "object"],
    ["colors", "object"],
    ["card_types", "object"]
] as const;
/** The collection statistics' fields. */
const COLLECTION_FIELDS = [
    ["cards", "integer"],
    ["unique_cards", "integer"],
    ["containers", "integer"],
    ["worth", "number"],
    ["container_types", "object"],
    ["rarities", "object"],
    ["top_sets", "object[]"],
    ["most_valuable_card", "object | null"],
    ["most_owned_card", "object | null"]
] as const;
</script>

<template>
    <Head
        ><title>{{ $t("pages.help.api.stats.title") }}</title></Head
    >
    <headline>
        <icon name="chart" :size="3" />
        {{ $t("pages.help.api.stats.title") }}
    </headline>
    <paragraph>{{ $t("pages.help.api.stats.intro") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.overview_hint") }}</paragraph>
    <api-help-nav current="stats" />

    <headline :size="3">{{ $t("pages.help.api.request") }}</headline>
    <code-block :label="$t('pages.help.api.request')">{{ requests }}</code-block>
    <ul class="list">
        <li>{{ $t("pages.help.api.stats.account") }}</li>
        <li>{{ $t("pages.help.api.stats.site", { minutes: siteCacheMinutes }) }}</li>
    </ul>
    <code-block :label="$t('pages.help.api.example_request')">{{ request }}</code-block>

    <headline :size="3">{{ $t("pages.help.api.answer") }}</headline>
    <paragraph>{{ $t("pages.help.api.stats.answer") }}</paragraph>
    <code-block :label="$t('pages.help.api.example_answer')">{{ answer }}</code-block>

    <headline :size="4">{{ $t("pages.help.api.stats.stats_fields") }}</headline>
    <api-field-table :fields="STATS_FIELDS" key-prefix="pages.help.api.stats.fields" />

    <headline :size="4">{{ $t("pages.help.api.stats.deck_fields") }}</headline>
    <api-field-table :fields="DECK_FIELDS" key-prefix="pages.help.api.stats.deck" />

    <headline :size="4">{{ $t("pages.help.api.stats.collection_fields") }}</headline>
    <api-field-table :fields="COLLECTION_FIELDS" key-prefix="pages.help.api.stats.collection" />
    <paragraph>{{ $t("pages.help.api.stats.not_sent") }}</paragraph>
</template>
