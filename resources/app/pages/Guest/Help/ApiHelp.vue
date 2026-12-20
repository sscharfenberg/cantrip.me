<script setup lang="ts">
/**
 * /help/api — how another site reads a public deck as JSON. The same as
 * docs/api.md in the repository; change both together, and the API with them
 * (`PublicDeckResource`, `PublicApiResponse`).
 */
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import CodeBlock from "Components/UI/CodeBlock.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
const props = defineProps<{
    /** The API's base address on this server, e.g. https://cantrip.me/api/v1. */
    baseUrl: string;
    /** Requests a minute one account may make, all of its tokens together. */
    perMinute: number;
    /** Requests a UTC day one account may make. */
    perDay: number;
    /** On how many days over the limits suspend an account … */
    suspendAfterDays: number;
    /** … within how many days. */
    withinDays: number;
}>();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.api.link" }]);

/** A made-up id of the shape a deck has, for the examples: no deck has it. */
const EXAMPLE_ID = "0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f";
/** The site's own address, for the deck page in the example answer. */
const siteUrl = computed(() => props.baseUrl.replace(/\/api\/v1$/, ""));
const request = computed(() => `curl -H "Authorization: Bearer cantrip_…" ${props.baseUrl}/decks/${EXAMPLE_ID}`);
const conditional = computed(
    () =>
        `curl -H "Authorization: Bearer cantrip_…" -H 'If-None-Match: "<ETag>"' -i ${props.baseUrl}/decks/${EXAMPLE_ID}\n\nHTTP/1.1 304 Not Modified`
);
const answer = computed(() =>
    JSON.stringify(
        {
            data: {
                id: EXAMPLE_ID,
                name: "Atraxa Counters",
                format: "commander",
                description: "Proliferate everything.",
                colors: ["W", "U", "B", "G"],
                bracket: 3,
                url: `${siteUrl.value}/decks/${EXAMPLE_ID}`,
                updated_at: "2026-12-15T10:42:07Z",
                command_zone: {
                    commander: {
                        name: "Atraxa, Praetors' Voice",
                        quantity: 1,
                        scryfall_oracle_id: "7e6b9b59-cd68-4e3c-827b-38833c92d6eb",
                        scryfall_card_id: "b2e330dd-7cd3-445d-9c05-56e4a57526e9",
                        set: "cm2",
                        collector_number: "10",
                        finish: "foil",
                        proxy: false,
                        category: null
                    },
                    partner: null,
                    signature_spell: null,
                    partner_signature_spell: null,
                    companion: null
                },
                main: [
                    {
                        name: "Sol Ring",
                        quantity: 1,
                        scryfall_oracle_id: "6ad8011d-3471-4369-9d68-b264cc027487",
                        scryfall_card_id: "46ca0b66-a000-4483-b916-f5b89e710244",
                        set: "cmm",
                        collector_number: "410",
                        finish: "nonfoil",
                        proxy: false,
                        category: "Ramp"
                    }
                ],
                sideboard: [],
                maybeboard: []
            }
        },
        null,
        2
    )
);

/** The deck's fields: name, JSON type, and the key of its description. */
const DECK_FIELDS = [
    ["id", "string (UUID)"],
    ["name", "string"],
    ["format", "string"],
    ["description", "string | null"],
    ["colors", "string[]"],
    ["bracket", "integer | null"],
    ["url", "string"],
    ["updated_at", "string (ISO 8601)"],
    ["command_zone", "object"],
    ["main", "card[]"],
    ["sideboard", "card[]"],
    ["maybeboard", "card[]"]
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
    ["proxy", "boolean"],
    ["category", "string | null"]
] as const;
/** The answers other than 200, and the key of what each means. */
const STATUSES = [
    ["304", "not_modified"],
    ["401", "unauthorized"],
    ["403", "forbidden"],
    ["404", "not_found"],
    ["405", "not_allowed"],
    ["429", "too_many"]
] as const;
</script>

<template>
    <Head
        ><title>{{ $t("pages.help.api.title") }}</title></Head
    >
    <headline>
        <icon name="docs" :size="3" />
        {{ $t("pages.help.api.title") }}
    </headline>
    <paragraph>{{ $t("pages.help.api.intro") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.intro_scope") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.request.title") }}</headline>
    <code-block :label="$t('pages.help.api.request.title')">GET {{ baseUrl }}/decks/{id}</code-block>
    <paragraph>{{ $t("pages.help.api.request.id", { id: "{id}" }) }}</paragraph>
    <paragraph>
        {{ $t("pages.help.api.request.token") }}
        <labelled-link href="/dashboard#apiTokensSection">{{ $t("pages.help.api.request.dashboard") }}</labelled-link>
    </paragraph>
    <code-block :label="$t('pages.help.api.request.example')">{{ request }}</code-block>
    <paragraph>{{ $t("pages.help.api.request.made_up") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.answer.title") }}</headline>
    <paragraph>{{ $t("pages.help.api.answer.intro") }}</paragraph>
    <code-block :label="$t('pages.help.api.answer.example')">{{ answer }}</code-block>

    <headline :size="4">{{ $t("pages.help.api.answer.deck_fields") }}</headline>
    <table class="dt__table help-table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.help.api.table.field") }}</th>
                <th>{{ $t("pages.help.api.table.type") }}</th>
                <th>{{ $t("pages.help.api.table.meaning") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="[field, type] in DECK_FIELDS" :key="field">
                <td><code>{{ field }}</code></td>
                <td>{{ type }}</td>
                <td>{{ $t(`pages.help.api.deck.${field}`) }}</td>
            </tr>
        </tbody>
    </table>

    <headline :size="4">{{ $t("pages.help.api.answer.card_fields") }}</headline>
    <paragraph>{{ $t("pages.help.api.answer.card_intro") }}</paragraph>
    <table class="dt__table help-table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.help.api.table.field") }}</th>
                <th>{{ $t("pages.help.api.table.type") }}</th>
                <th>{{ $t("pages.help.api.table.meaning") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="[field, type] in CARD_FIELDS" :key="field">
                <td><code>{{ field }}</code></td>
                <td>{{ type }}</td>
                <td>{{ $t(`pages.help.api.card.${field}`) }}</td>
            </tr>
        </tbody>
    </table>
    <paragraph>{{ $t("pages.help.api.answer.not_sent") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.images.title") }}</headline>
    <paragraph>
        <i18n-t keypath="pages.help.api.images.text" scope="global">
            <template #scryfall>
                <labelled-link href="https://scryfall.com/docs/api/cards/id">Scryfall API</labelled-link>
            </template>
        </i18n-t>
    </paragraph>

    <headline :size="3">{{ $t("pages.help.api.status.title") }}</headline>
    <table class="dt__table help-table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.help.api.status.code") }}</th>
                <th>{{ $t("pages.help.api.table.meaning") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="[code, key] in STATUSES" :key="code">
                <td>{{ code }}</td>
                <td>{{ $t(`pages.help.api.status.${key}`) }}</td>
            </tr>
        </tbody>
    </table>
    <paragraph>{{ $t("pages.help.api.status.errors") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.limits.title") }}</headline>
    <ul class="list">
        <li>{{ $t("pages.help.api.limits.rate", { perMinute, perDay }) }}</li>
        <li>{{ $t("pages.help.api.limits.suspension", { days: suspendAfterDays, within: withinDays }) }}</li>
        <li>{{ $t("pages.help.api.limits.etag") }}</li>
        <li>{{ $t("pages.help.api.limits.cors") }}</li>
        <li>{{ $t("pages.help.api.limits.json") }}</li>
    </ul>
    <code-block :label="$t('pages.help.api.limits.etag_example')">{{ conditional }}</code-block>

    <headline :size="3">{{ $t("pages.help.api.stability.title") }}</headline>
    <paragraph>{{ $t("pages.help.api.stability.text") }}</paragraph>
</template>

<style scoped lang="scss">
@use "./help-table";
</style>
