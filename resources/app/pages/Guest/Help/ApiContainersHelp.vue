<script setup lang="ts">
/**
 * /help/api/containers — how another site reads a public container's cards
 * as JSON, a page at a time (`PublicContainerController`,
 * `PublicContainerResource`). The same as docs/api.md § Containers; change
 * both together, and the API with them.
 */
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import CodeBlock from "Components/UI/CodeBlock.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import ApiFieldTable from "./ApiFieldTable.vue";
import ApiHelpNav from "./ApiHelpNav.vue";
const props = defineProps<{
    /** The API's base address on this server, e.g. https://cantrip.me/api/v1. */
    baseUrl: string;
    /** Card stacks a page holds unless the request asks otherwise. */
    perPage: number;
    /** The most card stacks a page may hold. */
    maxPerPage: number;
}>();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.api.link", href: "/help/api" }, { labelKey: "pages.help.api.nav.containers" }]);

/** A made-up id of the shape a container has, for the examples: no container has it. */
const EXAMPLE_ID = "0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f";
/** The site's own address, for the container page in the example answer. */
const siteUrl = computed(() => props.baseUrl.replace(/\/api\/v1$/, ""));
const request = computed(
    () =>
        `curl -H "Authorization: Bearer cantrip_…" "${props.baseUrl}/containers/${EXAMPLE_ID}?page=2&per_page=${props.maxPerPage}"`
);
const answer = computed(() =>
    JSON.stringify(
        {
            data: {
                id: EXAMPLE_ID,
                name: "Trade binder",
                type: "binder",
                custom_type: null,
                description: "Everything here is for trade.",
                url: `${siteUrl.value}/containers/${EXAMPLE_ID}`,
                updated_at: "2026-12-20T10:15:00Z",
                card_count: 2,
                cards: [
                    {
                        name: "Sol Ring",
                        quantity: 2,
                        scryfall_oracle_id: "6ad8011d-3471-4369-9d68-b264cc027487",
                        scryfall_card_id: "46ca0b66-a000-4483-b916-f5b89e710244",
                        set: "cmm",
                        collector_number: "410",
                        finish: "foil",
                        language: "de",
                        condition: "near_mint",
                        proxy: false
                    }
                ]
            },
            meta: {
                page: 1,
                per_page: props.perPage,
                total: 1,
                last_page: 1
            }
        },
        null,
        2
    )
);

/** The container's fields: name and JSON type. */
const CONTAINER_FIELDS = [
    ["id", "string (UUID)"],
    ["name", "string"],
    ["type", "string"],
    ["custom_type", "string | null"],
    ["description", "string | null"],
    ["url", "string"],
    ["updated_at", "string (ISO 8601)"],
    ["card_count", "integer"],
    ["cards", "card[]"]
] as const;
/** A card's fields. */
const CARD_FIELDS = [
    ["name", "string"],
    ["quantity", "integer"],
    ["scryfall_oracle_id", "string (UUID)"],
    ["scryfall_card_id", "string (UUID)"],
    ["set", "string"],
    ["collector_number", "string"],
    ["finish", "string"],
    ["language", "string"],
    ["condition", "string | null"],
    ["proxy", "boolean"]
] as const;
/** The page's fields. */
const PAGE_FIELDS = [
    ["page", "integer"],
    ["per_page", "integer"],
    ["total", "integer"],
    ["last_page", "integer"]
] as const;
</script>

<template>
    <Head
        ><title>{{ $t("pages.help.api.containers.title") }}</title></Head
    >
    <headline>
        <icon name="storage" :size="3" />
        {{ $t("pages.help.api.containers.title") }}
    </headline>
    <paragraph>{{ $t("pages.help.api.containers.intro") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.overview_hint") }}</paragraph>
    <api-help-nav current="containers" />

    <headline :size="3">{{ $t("pages.help.api.request") }}</headline>
    <code-block :label="$t('pages.help.api.request')"
        >GET {{ baseUrl }}/containers/{id}?page=1&amp;per_page={{ perPage }}</code-block
    >
    <paragraph>{{ $t("pages.help.api.containers.id", { id: "{id}" }) }}</paragraph>
    <paragraph>{{ $t("pages.help.api.containers.pages", { perPage, maxPerPage }) }}</paragraph>
    <code-block :label="$t('pages.help.api.example_request')">{{ request }}</code-block>
    <paragraph>{{ $t("pages.help.api.containers.made_up") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.containers.scope") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.answer") }}</headline>
    <paragraph>{{ $t("pages.help.api.containers.answer") }}</paragraph>
    <code-block :label="$t('pages.help.api.example_answer')">{{ answer }}</code-block>

    <headline :size="4">{{ $t("pages.help.api.containers.container_fields") }}</headline>
    <api-field-table :fields="CONTAINER_FIELDS" key-prefix="pages.help.api.containers.container" />

    <headline :size="4">{{ $t("pages.help.api.containers.card_fields") }}</headline>
    <paragraph>{{ $t("pages.help.api.containers.card_intro") }}</paragraph>
    <api-field-table :fields="CARD_FIELDS" key-prefix="pages.help.api.containers.card" />

    <headline :size="4">{{ $t("pages.help.api.containers.page_fields") }}</headline>
    <api-field-table :fields="PAGE_FIELDS" key-prefix="pages.help.api.containers.page" />
    <paragraph>{{ $t("pages.help.api.containers.not_sent") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.images.title") }}</headline>
    <paragraph>
        <i18n-t keypath="pages.help.api.images.text" scope="global">
            <template #scryfall>
                <labelled-link href="https://scryfall.com/docs/api/cards/id">Scryfall API</labelled-link>
            </template>
        </i18n-t>
    </paragraph>
</template>
