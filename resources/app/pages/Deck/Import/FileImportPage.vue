<script setup lang="ts">
/******************************************************************************
 * Import a deck from a file: the file first, everything else once the server
 * has read it. The upload says what the file is — a deck CSV of a known app,
 * a deck list (a card-scanner app's deck table is read as one, naming the
 * app), or a table of unknown source — and which format it suggests
 * (a commander → Commander). A CSV is imported into a new deck and ends on
 * the report page ({@see ImportReportPage}); a deck list goes through the
 * list import's review ({@see DeckListReview}), which picks the command
 * zone and creates the deck. A pasted list has its own page, linked here.
 *
 * Instead of a file, a public deck's address on a deck-building site: the
 * server loads the deck from the site and answers like an upload of its
 * list, naming the site and the deck's name. Whichever of the two came
 * last is what the form imports.
 *****************************************************************************/
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import { postJson } from "@/utils/postJson.ts";
import FileUpload from "Components/Form/FileUpload/FileUpload.vue";
import type { UploadPhase } from "Components/Form/FileUpload/useFileUpload.ts";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import MonoSelect from "Components/Form/Select/MonoSelect.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import ProgressSteps, { type ProgressStep, type ProgressStepState } from "Components/UI/ProgressSteps.vue";
import type { BreadcrumbItem } from "Composables/useBreadcrumbs.ts";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import { useDeckListParse } from "Composables/useDeckListParse.ts";
import type { DeckListParseResult } from "Types/deckListImport.ts";
import DeckListReview from "./DeckListReview.vue";
const props = defineProps<{
    /** Maximum upload size in bytes, from config('cantrip.csv_upload.max_bytes'). */
    maxUploadBytes: number;
    /** Allowed file extensions for the upload input (e.g. [".csv", ".txt"]). */
    allowedTypes: string[];
    /** The deck CSV sources (e.g. ["cantrip", "archidekt"]); a deck list is offered beside them. */
    sources: string[];
    /** All available CardFormat values, for the format dropdown. */
    formats: string[];
    /** Maximum length of `decks.name` (Deck::NAME_MAX). */
    nameMax: number;
    /** The deck sites whose public decks load from their address, by name. */
    deckSites: string[];
}>();
/** The source a deck list file is read as — the list import's parser, not a CSV mapper. */
const LIST = "list";
/** How long "done" shows before the report opens. */
const REPORT_DELAY_MS = 800;
const { t } = useI18n();
const page = usePage();
const { setBreadcrumbs } = useBreadcrumbs();
const crumbs: BreadcrumbItem[] = [
    { labelKey: "pages.decks.link", href: "/decks", icon: "deck" },
    { labelKey: "pages.deck_import.link" }
];
setBreadcrumbs(crumbs);
const sourceOptions = computed(() =>
    [...props.sources, LIST].map(s => ({
        value: s,
        label: t(`pages.deck_import.sources.${s}`)
    }))
);
const formatOptions = computed(() =>
    props.formats
        .map(f => ({ value: f, label: t(`enums.card_formats.${f}`) }))
        .sort((a, b) => a.label.localeCompare(b.label))
);

const phase = ref<UploadPhase>("idle");
const progress = ref(0);
const uploadError = ref("");
/**
 * What the server made of the file: its kind, the CSV source, the format it
 * suggests, the app whose deck table it read as a list, and a hint for it.
 */
type UploadAnswer = {
    filename: string;
    kind: "csv" | "list";
    source: string | null;
    format: string | null;
    app?: string | null;
    hint?: string | null;
    /** The deck site a deck's address was loaded from. */
    site?: string | null;
    /** The deck's name on that site. */
    name?: string | null;
};
const upload = ref<UploadAnswer | null>(null);
const selectedSource = ref("");
const selectedFormat = ref("");
const deckName = ref("");

const importState = ref<"idle" | "running" | "done" | "failed">("idle");
const importErrors = ref<Record<string, string>>({});
const importMessage = ref("");
/** A CSV import or a list check runs or has run: the form stays as it was sent. */
const importBusy = computed(() => importState.value === "running" || importState.value === "done");
let reportTimer: number | undefined;
onBeforeUnmount(() => window.clearTimeout(reportTimer));

const { parse: parseList, errors: parseErrors } = useDeckListParse();
/** The checked deck list; its review replaces the form while it is set. */
const review = ref<DeckListParseResult | null>(null);
/** The format the shown review was resolved against. */
const reviewedFormat = ref("");

/** Where the deck comes from: a file dropped or picked, or a deck's address. */
const origin = ref<"file" | "address">("file");
/** Remounts the drop zone, which drops its file, when a deck's address is loaded after it. */
const fileKey = ref(0);
const address = ref("");
const addressState = ref<"idle" | "loading" | "loaded" | "failed">("idle");
const addressError = ref("");
/** The deck name a loaded address filled in; replaced or cleared with the next deck while it stands unedited. */
let filledName = "";

/** Take what the server made of the file or the address: the fields follow, preselected. */
const accept = (answer: UploadAnswer) => {
    upload.value = answer;
    const source = answer.kind === LIST ? LIST : answer.source;
    selectedSource.value = source && (source === LIST || props.sources.includes(source)) ? source : "";
    if (answer.format && props.formats.includes(answer.format)) selectedFormat.value = answer.format;
    importState.value = "idle";
    importErrors.value = {};
};
const onUploaded = (response: unknown) => accept(response as UploadAnswer);
const onCleared = () => {
    upload.value = null;
    selectedSource.value = "";
    importState.value = "idle";
    importErrors.value = {};
};
/** A file picked after an address takes its place. */
watch(phase, value => {
    if (value === "idle" || origin.value === "file") return;
    origin.value = "file";
    addressState.value = "idle";
    addressError.value = "";
    upload.value = null;
    if (deckName.value === filledName) deckName.value = "";
    filledName = "";
});

const addressLoading = computed(() => addressState.value === "loading");
/** The deck sites as alternatives: "A, B or C". */
const deckSiteList = computed(() => {
    const sites = props.deckSites;
    if (sites.length < 2) return sites.join("");
    return `${sites.slice(0, -1).join(", ")} ${t("pages.deck_import.address.or")} ${sites[sites.length - 1]}`;
});
const canLoadAddress = computed(() => address.value.trim() !== "" && !addressLoading.value && !importBusy.value);

/** Load the deck at the address; it takes the place of a file picked before. */
const loadAddress = async (): Promise<void> => {
    if (!canLoadAddress.value) return;
    origin.value = "address";
    addressState.value = "loading";
    addressError.value = "";
    onCleared();
    if (phase.value !== "idle") {
        fileKey.value++;
        phase.value = "idle";
        progress.value = 0;
        uploadError.value = "";
    }
    const result = await postJson<UploadAnswer>(
        "/decks/import/address",
        { address: address.value.trim() },
        page.props.csrfToken as string,
        t
    );
    if (origin.value !== "address") return;
    if (!result.ok) {
        addressState.value = "failed";
        addressError.value = result.errors.address ?? result.message;
        return;
    }
    addressState.value = "loaded";
    accept(result.data);
    const name = result.data.name?.slice(0, props.nameMax) ?? "";
    if (deckName.value.trim() === "" || deckName.value === filledName) deckName.value = name;
    filledName = name;
};

const isList = computed(() => selectedSource.value === LIST);
/** The help page's section about where this deck comes from (`ImportHelp`'s anchors). */
const helpAnchor = computed(() => {
    if (origin.value === "address") return "deck-address";
    if (!upload.value) return "deck-files";
    if (upload.value.app) return "deck-tables";
    if (selectedSource.value === LIST) return "deck-lists";
    return selectedSource.value ? `deck-${selectedSource.value}` : "deck-files";
});
const uploadState = computed<ProgressStepState>(() => {
    if (origin.value === "address") {
        return { idle: "pending", loading: "active", loaded: "done", failed: "failed" }[
            addressState.value
        ] as ProgressStepState;
    }
    if (phase.value === "uploading") return "active";
    if (phase.value === "upload_failed") return "failed";
    return phase.value === "idle" ? "pending" : "done";
});
const analyseState = computed<ProgressStepState>(() => {
    if (origin.value === "address") return addressState.value === "loaded" ? "done" : "pending";
    if (phase.value === "analysing") return "active";
    if (phase.value === "analysed") return "done";
    return phase.value === "analysis_failed" ? "failed" : "pending";
});
const analyseDetail = computed(() => {
    if (origin.value === "file" && phase.value === "analysis_failed") return uploadError.value;
    const answered = origin.value === "address" ? addressState.value === "loaded" : phase.value === "analysed";
    if (!answered || !upload.value) return undefined;
    const recognised = upload.value.kind === LIST ? LIST : upload.value.source;
    if (!recognised) return t("pages.deck_import.steps.not_detected");
    let source = t(`pages.deck_import.sources.${recognised}`);
    if (upload.value.site) source = t(`pages.deck_import.sites.${upload.value.site}`);
    else if (upload.value.app) source = t(`pages.deck_import.apps.${upload.value.app}`);
    return upload.value.format
        ? t("pages.deck_import.steps.detected_with_format", {
              source,
              format: t(`enums.card_formats.${upload.value.format}`)
          })
        : t("pages.deck_import.steps.detected", { source });
});
const lastStepDetail = computed(() => {
    if (importState.value === "failed") return importMessage.value;
    if (importState.value !== "done") return undefined;
    return t(isList.value ? "pages.deck_import.steps.checked" : "pages.deck_import.steps.done");
});
const steps = computed<ProgressStep[]>(() => [
    origin.value === "address"
        ? {
              key: "upload",
              label: t("pages.deck_import.steps.load"),
              state: uploadState.value,
              detail: addressState.value === "failed" ? addressError.value : undefined
          }
        : {
              key: "upload",
              label: t("pages.deck_import.steps.upload"),
              state: uploadState.value,
              progress: progress.value,
              detail: phase.value === "upload_failed" ? uploadError.value : undefined
          },
    {
        key: "analyse",
        label: t(origin.value === "address" ? "pages.deck_import.steps.read" : "pages.deck_import.steps.analyse"),
        state: analyseState.value,
        detail: analyseDetail.value
    },
    {
        key: "import",
        label: t(isList.value ? "pages.deck_import.steps.check" : "pages.deck_import.steps.import"),
        state: { idle: "pending", running: "active", done: "done", failed: "failed" }[
            importState.value
        ] as ProgressStepState,
        detail: lastStepDetail.value
    }
]);

const canSubmit = computed(
    () => upload.value !== null && selectedSource.value !== "" && selectedFormat.value !== "" && !importBusy.value
);

/** Import a deck CSV into a new deck; on success show "done" a moment, then open the report. */
const importCsv = async (filename: string): Promise<void> => {
    const result = await postJson<{ redirect: string }>(
        "/decks/import",
        { source: selectedSource.value, format: selectedFormat.value, deck_name: deckName.value.trim(), filename },
        page.props.csrfToken as string,
        t
    );
    if (!result.ok) {
        importState.value = "failed";
        importErrors.value = result.errors;
        importMessage.value = result.message;
        return;
    }
    importState.value = "done";
    reportTimer = window.setTimeout(() => router.visit(result.data.redirect), REPORT_DELAY_MS);
};

/** Check a deck list file like a paste, then show its review. */
const checkList = async (filename: string): Promise<void> => {
    const result = await parseList({ format: selectedFormat.value, filename });
    if (!result) {
        importState.value = "failed";
        importErrors.value = parseErrors.value;
        importMessage.value = Object.values(parseErrors.value)[0] ?? t("pages.deck_list_import.paste.failed");
        return;
    }
    if (deckName.value.trim() === "" && result.command_zone.commander) {
        deckName.value = result.command_zone.commander.name;
    }
    reviewedFormat.value = selectedFormat.value;
    importState.value = "done";
    review.value = result;
};

const submit = async (): Promise<void> => {
    if (!canSubmit.value || !upload.value) return;
    importState.value = "running";
    importErrors.value = {};
    importMessage.value = "";
    await (isList.value ? checkList(upload.value.filename) : importCsv(upload.value.filename));
};

/** Back from the review to the form, to change the format or the source. */
const leaveReview = () => {
    review.value = null;
    importState.value = "idle";
};
</script>

<template>
    <Head
        ><title>{{ $t("pages.deck_import.title") }}</title></Head
    >
    <headline>
        <icon name="upload" :size="3" />
        {{ $t("pages.deck_import.title") }}
    </headline>
    <deck-list-review
        v-if="review"
        v-model:deck-name="deckName"
        :result="review"
        :format="reviewedFormat"
        :name-max="nameMax"
        @back="leaveReview"
    />
    <!-- hidden, not unmounted, during the review: the drop zone keeps its file for "Back" -->
    <form v-show="!review" class="form" @submit.prevent="submit">
        <form-group :label="$t('pages.deck_import.file')">
            <file-upload
                :key="fileKey"
                v-model:phase="phase"
                v-model:progress="progress"
                v-model:error="uploadError"
                action="/decks/import/upload"
                :allowed-types="allowedTypes"
                :max-bytes="maxUploadBytes"
                :disabled="importBusy || addressLoading"
                @success="onUploaded"
                @clear="onCleared"
            />
            <template #text>
                <div class="import-actions">
                    <div class="import-actions__paste">
                        <span>{{ $t("pages.deck_import.paste_hint") }}</span>
                        <Link class="btn-default" href="/decks/import-list">
                            <icon name="copy" />
                            {{ $t("pages.deck_import.paste_link") }}
                        </Link>
                    </div>
                    <!-- a new tab, so an upload or a loaded address stays where it is -->
                    <a class="btn-default" :href="`/help/import#${helpAnchor}`" target="_blank" rel="noopener">
                        <icon name="external-link" />
                        {{
                            $t(
                                upload || origin === "address"
                                    ? "pages.help.import.link_source"
                                    : "pages.help.import.link_here"
                            )
                        }}
                        <span class="sr-only">{{ $t("components.labelled_link.new_tab") }}</span>
                    </a>
                </div>
            </template>
        </form-group>
        <p class="address-divider" role="separator">
            <span>{{ $t("pages.deck_import.address.or") }}</span>
        </p>
        <form-group
            for-id="deck_address"
            :label="$t('pages.deck_import.address.label')"
            :error="addressState === 'failed' ? addressError : ''"
            :invalid="addressState === 'failed'"
            addon-icon="external-link"
        >
            <input
                id="deck_address"
                v-model="address"
                type="text"
                inputmode="url"
                name="address"
                class="form-input"
                autocomplete="off"
                spellcheck="false"
                maxlength="2048"
                :disabled="importBusy || addressLoading"
                :placeholder="$t('pages.deck_import.address.placeholder')"
                @keydown.enter.prevent="loadAddress"
            />
            <template #text>
                <p class="address-sites">
                    {{ $t("pages.deck_import.address.sites", { sites: deckSiteList }) }}
                </p>
            </template>
        </form-group>
        <form-group>
            <button type="button" class="btn-default" :disabled="!canLoadAddress" @click="loadAddress">
                <icon name="download" />
                {{ $t("pages.deck_import.address.load") }}
            </button>
        </form-group>
        <form-group v-if="phase !== 'idle' || (origin === 'address' && addressState !== 'idle')">
            <progress-steps :steps="steps" />
        </form-group>
        <template v-if="upload">
            <form-group
                :label="$t('pages.deck_import.source')"
                for-id="source"
                :required="true"
                :error="importErrors.source ?? (selectedSource === '' ? $t('pages.deck_import.source_missing') : '')"
                :invalid="!!importErrors.source || selectedSource === ''"
            >
                <mono-select
                    :options="sourceOptions"
                    :selected="selectedSource"
                    :clearable="false"
                    :disabled="importBusy"
                    @change="selectedSource = $event"
                />
            </form-group>
            <form-group v-if="selectedSource !== ''">
                <form-legend
                    :items="[
                        { slot: 'line1', icon: 'info' },
                        { slot: 'hint', icon: 'warning' }
                    ]"
                >
                    <template #line1>{{ $t(`pages.deck_import.explanations.${selectedSource}.line1`) }}</template>
                    <template v-if="upload.hint && isList" #hint>{{
                        $t(`pages.deck_import.hints.${upload.hint}`)
                    }}</template>
                </form-legend>
            </form-group>
            <form-group
                :label="$t('pages.deck_import.format')"
                :error="importErrors.format ?? ''"
                :invalid="!!importErrors.format"
                :required="true"
                for-id="format"
            >
                <mono-select
                    :options="formatOptions"
                    :selected="selectedFormat"
                    :clearable="false"
                    :disabled="importBusy"
                    addon-icon="spell"
                    @change="selectedFormat = $event"
                />
            </form-group>
            <form-group
                for-id="deck_name"
                :label="$t('form.fields.deck_name')"
                :error="importErrors.deck_name ?? ''"
                :invalid="!!importErrors.deck_name"
                addon-icon="container-name"
            >
                <input
                    id="deck_name"
                    v-model="deckName"
                    type="text"
                    name="deck_name"
                    class="form-input"
                    :maxlength="nameMax"
                    :disabled="importBusy"
                    :placeholder="
                        $t(
                            isList
                                ? 'pages.deck_list_import.paste.deck_name_placeholder'
                                : 'pages.deck_import.deck_name_placeholder'
                        )
                    "
                />
            </form-group>
            <form-group>
                <button type="submit" class="btn-primary" :disabled="!canSubmit">
                    <icon :name="isList ? 'search' : 'save'" />
                    {{ $t(isList ? "pages.deck_import.check" : "pages.deck_import.submit") }}
                </button>
            </form-group>
        </template>
    </form>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;

.address-sites {
    margin: 0;
}

.import-actions {
    display: flex;
    align-items: flex-start;
    flex-direction: column;

    gap: 0.5rem;

    &__paste {
        display: flex;
        align-items: center;
        flex-wrap: wrap;

        gap: 0.5rem 1ch;
    }
}

.address-divider {
    display: flex;
    align-items: center;

    margin: 0;
    gap: 1ch;

    text-transform: uppercase;

    &::before,
    &::after {
        flex: 1;

        border-top: 1px solid map.get(c.$components, "input", "border");

        content: "";
    }
}
</style>
