<script setup lang="ts">
/**
 * /help/api — the public API's overview: what it reads and why it exists, how
 * a token is made and sent, its limits and the block past them, the status
 * codes, caching and the terms of use. Each endpoint has a page of its own (ApiDecksHelp,
 * ApiContainersHelp, ApiStatsHelp). The same as docs/api.md in the
 * repository; change both together, and the API with them.
 */
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import CodeBlock from "Components/UI/CodeBlock.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import ApiHelpNav from "./ApiHelpNav.vue";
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
    /** Refused requests one address may send a minute. */
    failuresPerMinute: number;
    /** Tokens one account may hold. */
    maxTokens: number;
}>();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.api.link" }]);

/** Each endpoint: its key, its help page, that page's icon (as in ApiHelpNav) and the requests it answers. */
const ENDPOINTS = [
    ["decks", "/help/api/decks", "deck", ["/decks/{id}"]],
    ["containers", "/help/api/containers", "storage", ["/containers/{id}"]],
    ["stats", "/help/api/stats", "chart", ["/stats/account", "/stats/site"]]
] as const;
/** The answers other than 200, and the key of what each means. */
const STATUSES = [
    ["304", "not_modified"],
    ["401", "unauthorized"],
    ["403", "forbidden"],
    ["404", "not_found"],
    ["405", "not_allowed"],
    ["422", "unprocessable"],
    ["429", "too_many"]
] as const;

/** The one request any token answers to, whatever is public: its own account's statistics. */
const request = computed(() => `curl -H "Authorization: Bearer cantrip_…" ${props.baseUrl}/stats/account`);
const conditional = computed(
    () =>
        `curl -H "Authorization: Bearer cantrip_…" -H 'If-None-Match: "<ETag>"' -i ${props.baseUrl}/stats/account\n\nHTTP/1.1 304 Not Modified`
);
const limited = computed(() =>
    [
        `HTTP/1.1 200 OK`,
        `X-RateLimit-Limit: ${props.perDay}`,
        `X-RateLimit-Remaining: ${props.perDay - 1}`,
        `X-RateLimit-Reset: 1798761600`
    ].join("\n")
);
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
    <api-help-nav current="overview" />

    <headline :size="3">{{ $t("pages.help.api.mission.title") }}</headline>
    <paragraph>{{ $t("pages.help.api.mission.text") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.endpoints.title") }}</headline>
    <table class="dt__table help-table">
        <thead class="dt-head">
            <tr>
                <th>{{ $t("pages.help.api.endpoints.request") }}</th>
                <th>{{ $t("pages.help.api.endpoints.reads") }}</th>
            </tr>
        </thead>
        <tbody class="dt-body">
            <tr v-for="[endpoint, href, icon, paths] in ENDPOINTS" :key="endpoint">
                <td>
                    <template v-for="(path, index) in paths" :key="path">
                        <br v-if="index > 0" />
                        <code>GET /api/v1{{ path }}</code>
                    </template>
                </td>
                <td>
                    {{ $t(`pages.help.api.endpoints.${endpoint}`) }}
                    <labelled-link :href="href" :icon="icon">{{ $t(`pages.help.api.nav.${endpoint}`) }}</labelled-link>
                </td>
            </tr>
        </tbody>
    </table>

    <headline :size="3">{{ $t("pages.help.api.tokens.title") }}</headline>
    <paragraph>
        {{ $t("pages.help.api.tokens.make", { max: maxTokens }) }}
        <labelled-link href="/dashboard#apiTokensSection">{{ $t("pages.help.api.tokens.dashboard") }}</labelled-link>
    </paragraph>
    <paragraph>{{ $t("pages.help.api.tokens.send") }}</paragraph>
    <code-block :label="$t('pages.help.api.tokens.example')">{{ request }}</code-block>
    <paragraph>{{ $t("pages.help.api.tokens.keep") }}</paragraph>
    <paragraph>{{ $t("pages.help.api.tokens.reads") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.limits.title") }}</headline>
    <ul class="list">
        <li>{{ $t("pages.help.api.limits.rate", { perMinute, perDay }) }}</li>
        <li>{{ $t("pages.help.api.limits.headers") }}</li>
        <li>{{ $t("pages.help.api.limits.too_many") }}</li>
        <li>{{ $t("pages.help.api.limits.failures", { failures: failuresPerMinute }) }}</li>
    </ul>
    <code-block :label="$t('pages.help.api.limits.headers_example')">{{ limited }}</code-block>

    <headline :size="3">{{ $t("pages.help.api.suspension.title") }}</headline>
    <paragraph>{{ $t("pages.help.api.suspension.text", { days: suspendAfterDays, within: withinDays }) }}</paragraph>
    <paragraph>
        {{ $t("pages.help.api.suspension.lift") }}
        <labelled-link href="mailto:admin@cantrip.me">admin@cantrip.me</labelled-link>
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

    <headline :size="3">{{ $t("pages.help.api.caching.title") }}</headline>
    <ul class="list">
        <li>{{ $t("pages.help.api.caching.etag") }}</li>
        <li>{{ $t("pages.help.api.caching.json") }}</li>
        <li>{{ $t("pages.help.api.caching.cors") }}</li>
    </ul>
    <code-block :label="$t('pages.help.api.caching.etag_example')">{{ conditional }}</code-block>

    <headline :size="3">{{ $t("pages.help.api.terms.title") }}</headline>
    <paragraph>{{ $t("pages.help.api.terms.intro") }}</paragraph>
    <ul class="list">
        <li>{{ $t("pages.help.api.terms.imports") }}</li>
        <li>{{ $t("pages.help.api.terms.no_selling") }}</li>
        <li>{{ $t("pages.help.api.terms.bulk") }}</li>
        <li>{{ $t("pages.help.api.terms.credit") }}</li>
        <li>{{ $t("pages.help.api.terms.private") }}</li>
        <li>{{ $t("pages.help.api.terms.account") }}</li>
        <li>{{ $t("pages.help.api.terms.cards") }}</li>
        <li>{{ $t("pages.help.api.terms.limits") }}</li>
    </ul>
    <paragraph>{{ $t("pages.help.api.terms.breach") }}</paragraph>

    <headline :size="3">{{ $t("pages.help.api.stability.title") }}</headline>
    <paragraph>{{ $t("pages.help.api.stability.text") }}</paragraph>
</template>

<style scoped lang="scss">
@use "./help-table";
</style>
