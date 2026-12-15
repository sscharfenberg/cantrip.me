<script setup lang="ts">
/**
 * /help/import — what the collection and deck imports read, how to export
 * each app's file, the deck list grammar, and what becomes of a row that
 * does not come through. Public, so a visitor can check before signing up.
 *
 * The columns come from the mappers (`HelpController::import()`); each
 * origin is an anchored section the import pages link to
 * (`importHelpAnchor`).
 */
import { Head, Link } from "@inertiajs/vue3";
import { computed, onMounted } from "vue";
import { useI18n } from "vue-i18n";
import CodeBlock from "Components/UI/CodeBlock.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import StickyNav from "Components/UI/StickyNav.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import ImportHelpColumns, { type ImportColumn } from "./ImportHelpColumns.vue";

type Source = { source: string; columns: ImportColumn[] };
const props = defineProps<{
    collectionSources: Source[];
    deckSources: Source[];
    /** The sites a deck loads from by its address, by name. */
    deckSites: string[];
    /** The sites refused, by name: they answer no server. */
    refusedSites: string[];
    /** The values a cantrip.me file takes, for a file made by hand. */
    values: { condition: string[]; language: string[]; finish: string[]; role: string[]; zone: string[] };
    maxUploadBytes: number;
    maxLines: number;
    maxChars: number;
}>();
const { t } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.import.link" }]);

const CONTENTS = [
    "collections",
    "deck-files",
    "deck-lists",
    "deck-tables",
    "deck-address",
    "grammar",
    "problems",
    "report"
];
const navItems = computed(() => CONTENTS.map(id => ({ id, label: t(`pages.help.import.toc.${id}`) })));
const LIST_EXPORTS = ["moxfield", "manabox", "deckbox", "arena", "archidekt", "cantrip"];
const DECK_TABLES = ["deckbox", "delverlens", "dragonshield"];
const PROBLEMS = ["unread", "not_found", "flavor_names", "commander", "slots", "encoding", "folders"];

/**
 * The browser looks for the address's #section before the page is rendered,
 * so a link from an import page (opened in a new tab) would land at the top:
 * scroll to it once it exists.
 */
onMounted(() => {
    const id = decodeURIComponent(window.location.hash.slice(1));
    if (id) document.getElementById(id)?.scrollIntoView();
});

const uploadMegabytes = computed(() => Math.round(props.maxUploadBytes / (1024 * 1024)));
const join = (values: string[]) => values.join(", ");

const COLLECTION_EXAMPLE = [
    "Scryfall ID,Count,Name,Edition,Condition,Language,Foil,Collector Number,Proxy",
    ",4,Lightning Bolt,2x2,near_mint,en,foil,117,",
    ",1,Sol Ring,c21,played,de,nonfoil,263,true"
].join("\n");
const DECK_EXAMPLE = [
    "Role,Scryfall ID,Name,Count,Edition,Collector Number,Zone,Category",
    'commander,,"Krenko, Mob Boss",1,fdn,204,main,',
    "card,,Sol Ring,1,c21,263,main,Ramp",
    "card,,Pyroblast,1,ema,142,side,"
].join("\n");
const LIST_EXAMPLE = [
    "Commander",
    "1 Krenko, Mob Boss *F*",
    "",
    "Deck",
    "1 Sol Ring (C21) 263",
    "4x Goblin Bombardment [Sacrifice]",
    "1 Skirk Prospector #Ramp",
    "30 Mountain",
    "",
    "Sideboard",
    "1 Pyroblast",
    "",
    "Maybeboard",
    "1 Goblin Matron"
].join("\n");
</script>

<template>
    <Head
        ><title>{{ $t("pages.help.import.title") }}</title></Head
    >
    <headline>
        <icon name="upload" :size="3" />
        {{ $t("pages.help.import.title") }}
    </headline>
    <paragraph>{{ $t("pages.help.import.intro") }}</paragraph>
    <sticky-nav :items="navItems" :label="$t('pages.help.import.contents')" />

    <section id="collections" class="help-section">
        <headline :size="3">{{ $t("pages.help.import.collections.title") }}</headline>
        <paragraph>
            <i18n-t keypath="pages.help.import.collections.intro" scope="global">
                <template #link>
                    <Link class="text-link" href="/collection/import">{{ $t("pages.import.title") }}</Link>
                </template>
            </i18n-t>
        </paragraph>
        <paragraph>{{ $t("pages.help.import.columns") }}</paragraph>
        <paragraph>{{ $t("pages.help.import.collections.containers") }}</paragraph>
        <section
            v-for="source in collectionSources"
            :id="`collection-${source.source}`"
            :key="source.source"
            class="help-section"
        >
            <headline :size="4">{{ $t(`pages.import.sources.${source.source}`) }}</headline>
            <paragraph>{{ $t(`pages.help.import.collections.export.${source.source}`) }}</paragraph>
            <import-help-columns :columns="source.columns" />
            <template v-if="source.source === 'cantrip'">
                <paragraph>{{ $t("pages.help.import.collections.by_hand") }}</paragraph>
                <ul class="list">
                    <li>{{ $t("pages.help.import.values.condition", { values: join(values.condition) }) }}</li>
                    <li>{{ $t("pages.help.import.values.language", { values: join(values.language) }) }}</li>
                    <li>{{ $t("pages.help.import.values.finish", { values: join(values.finish) }) }}</li>
                    <li>{{ $t("pages.help.import.values.proxy") }}</li>
                </ul>
                <code-block :label="$t('pages.help.import.example')">{{ COLLECTION_EXAMPLE }}</code-block>
            </template>
        </section>
    </section>

    <section id="decks" class="help-section">
        <headline :size="3">{{ $t("pages.help.import.decks.title") }}</headline>
        <paragraph>{{ $t("pages.help.import.decks.intro") }}</paragraph>

        <section id="deck-files" class="help-section">
            <headline :size="4">{{ $t("pages.help.import.toc.deck-files") }}</headline>
            <paragraph>
                <i18n-t keypath="pages.help.import.decks.files" scope="global">
                    <template #link>
                        <Link class="text-link" href="/decks/import">{{ $t("pages.deck_import.title") }}</Link>
                    </template>
                </i18n-t>
            </paragraph>
            <paragraph>{{ $t("pages.help.import.columns") }}</paragraph>
            <section
                v-for="source in deckSources"
                :id="`deck-${source.source}`"
                :key="source.source"
                class="help-section"
            >
                <headline :size="4">{{ $t(`pages.deck_import.sources.${source.source}`) }}</headline>
                <paragraph>{{ $t(`pages.help.import.decks.export.${source.source}`) }}</paragraph>
                <import-help-columns :columns="source.columns" />
                <template v-if="source.source === 'cantrip'">
                    <ul class="list">
                        <li>{{ $t("pages.help.import.values.deck_identifiers") }}</li>
                        <li>{{ $t("pages.help.import.values.role", { values: join(values.role) }) }}</li>
                        <li>{{ $t("pages.help.import.values.zone", { values: join(values.zone) }) }}</li>
                        <li>{{ $t("pages.help.import.values.deck_plan") }}</li>
                    </ul>
                    <code-block :label="$t('pages.help.import.example')">{{ DECK_EXAMPLE }}</code-block>
                </template>
            </section>
        </section>

        <section id="deck-lists" class="help-section">
            <headline :size="4">{{ $t("pages.help.import.toc.deck-lists") }}</headline>
            <paragraph>
                <i18n-t keypath="pages.help.import.decks.lists" scope="global">
                    <template #link>
                        <Link class="text-link" href="/decks/import-list">{{
                            $t("pages.deck_list_import.title")
                        }}</Link>
                    </template>
                </i18n-t>
            </paragraph>
            <ul class="list">
                <li v-for="app in LIST_EXPORTS" :key="app">{{ $t(`pages.help.import.decks.list_exports.${app}`) }}</li>
            </ul>
            <paragraph>{{ $t("pages.help.import.decks.lists_review") }}</paragraph>
        </section>

        <section id="deck-tables" class="help-section">
            <headline :size="4">{{ $t("pages.help.import.toc.deck-tables") }}</headline>
            <paragraph>{{ $t("pages.help.import.decks.tables") }}</paragraph>
            <ul class="list">
                <li v-for="app in DECK_TABLES" :key="app">{{ $t(`pages.help.import.decks.table_exports.${app}`) }}</li>
            </ul>
        </section>

        <section id="deck-address" class="help-section">
            <headline :size="4">{{ $t("pages.help.import.toc.deck-address") }}</headline>
            <paragraph>{{ $t("pages.help.import.decks.address", { sites: join(deckSites) }) }}</paragraph>
            <paragraph>{{ $t("pages.help.import.decks.address_moxfield") }}</paragraph>
            <paragraph v-if="refusedSites.length > 0">{{
                $t("pages.help.import.decks.address_refused", { sites: join(refusedSites) })
            }}</paragraph>
        </section>
    </section>

    <section id="grammar" class="help-section">
        <headline :size="3">{{ $t("pages.help.import.toc.grammar") }}</headline>
        <paragraph>{{ $t("pages.help.import.grammar.intro") }}</paragraph>
        <code-block :label="$t('pages.help.import.example')">{{ LIST_EXAMPLE }}</code-block>
        <ul class="list">
            <li>{{ $t("pages.help.import.grammar.quantity") }}</li>
            <li>{{ $t("pages.help.import.grammar.printing") }}</li>
            <li>{{ $t("pages.help.import.grammar.finish") }}</li>
            <li>{{ $t("pages.help.import.grammar.sections") }}</li>
            <li>{{ $t("pages.help.import.grammar.categories") }}</li>
            <li>{{ $t("pages.help.import.grammar.skipped") }}</li>
            <li>{{ $t("pages.help.import.grammar.commander") }}</li>
        </ul>
    </section>

    <section id="problems" class="help-section">
        <headline :size="3">{{ $t("pages.help.import.toc.problems") }}</headline>
        <ul class="list">
            <li v-for="problem in PROBLEMS" :key="problem">{{ $t(`pages.help.import.problems.${problem}`) }}</li>
            <li>
                {{
                    $t("pages.help.import.problems.limits", { size: uploadMegabytes, lines: maxLines, chars: maxChars })
                }}
            </li>
        </ul>
    </section>

    <section id="report" class="help-section">
        <headline :size="3">{{ $t("pages.help.import.toc.report") }}</headline>
        <paragraph>{{ $t("pages.help.import.report.intro") }}</paragraph>
        <ul class="list">
            <li>{{ $t("pages.help.import.report.counts") }}</li>
            <li>{{ $t("pages.help.import.report.skipped") }}</li>
            <li>{{ $t("pages.help.import.report.adjusted") }}</li>
            <li>{{ $t("pages.help.import.report.moved") }}</li>
        </ul>
        <paragraph>{{ $t("pages.help.import.report.kept") }}</paragraph>
    </section>
</template>

<style scoped lang="scss">
.help-section {
    scroll-margin-top: 1rem;
}
</style>
