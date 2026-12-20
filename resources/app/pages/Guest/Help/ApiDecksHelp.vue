<script setup lang="ts">
/**
 * /help/api/decks — how another site reads a public deck as JSON
 * (`PublicDeckController`, `PublicDeckResource`). The same as docs/api.md
 * § Decks; change both together, and the API with them.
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
}>();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.api.link", href: "/help/api" }, { labelKey: "pages.help.api.nav.decks" }]);

/** A made-up id of the shape a deck has, for the examples: no deck has it. */
const EXAMPLE_ID = "0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f";
/** The site's own address, for the deck page in the example answer. */
const siteUrl = computed(() => props.baseUrl.replace(/\/api\/v1$/, ""));
const request = computed(() => `curl -H "Authorization: Bearer cantrip_…" ${props.baseUrl}/decks/${EXAMPLE_ID}`);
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

/** The deck's fields: name and JSON type. */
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
</script>

<template>
    <Head
        ><title>{{ $t("pages.help.api.decks.title") }}</title></Head
    >
    <headline>
        <icon name="deck" :size="3" />
        {{ $t("pages.help.api.decks.title") }}
    </headline>
    <paragraph>{{ $t("pages.help.api.decks.intro") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.overview_hint") }}</paragraph>
    <api-help-nav current="decks" />

    <headline :size="3">{{ $t("pages.help.api.request") }}</headline>
    <code-block :label="$t('pages.help.api.request')">GET {{ baseUrl }}/decks/{id}</code-block>
    <paragraph>{{ $t("pages.help.api.decks.id", { id: "{id}" }) }}</paragraph>
    <code-block :label="$t('pages.help.api.example_request')">{{ request }}</code-block>
    <paragraph>{{ $t("pages.help.api.decks.made_up") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.decks.scope") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.answer") }}</headline>
    <paragraph>{{ $t("pages.help.api.decks.answer") }}</paragraph>
    <code-block :label="$t('pages.help.api.example_answer')">{{ answer }}</code-block>

    <headline :size="4">{{ $t("pages.help.api.decks.deck_fields") }}</headline>
    <api-field-table :fields="DECK_FIELDS" key-prefix="pages.help.api.decks.deck" />

    <headline :size="4">{{ $t("pages.help.api.decks.card_fields") }}</headline>
    <paragraph>{{ $t("pages.help.api.decks.card_intro") }}</paragraph>
    <api-field-table :fields="CARD_FIELDS" key-prefix="pages.help.api.decks.card" />
    <paragraph>{{ $t("pages.help.api.decks.not_sent") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.images.title") }}</headline>
    <paragraph>
        <i18n-t keypath="pages.help.api.images.text" scope="global">
            <template #scryfall>
                <labelled-link href="https://scryfall.com/docs/api/cards/id">Scryfall API</labelled-link>
            </template>
        </i18n-t>
    </paragraph>
</template>
