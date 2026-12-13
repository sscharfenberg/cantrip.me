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
 *****************************************************************************/
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { computed, onBeforeUnmount, ref } from "vue";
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

const onUploaded = (response: unknown) => {
    const answer = response as UploadAnswer;
    upload.value = answer;
    const source = answer.kind === LIST ? LIST : answer.source;
    selectedSource.value = source && (source === LIST || props.sources.includes(source)) ? source : "";
    if (answer.format && props.formats.includes(answer.format)) selectedFormat.value = answer.format;
    importState.value = "idle";
    importErrors.value = {};
};
const onCleared = () => {
    upload.value = null;
    selectedSource.value = "";
    importState.value = "idle";
    importErrors.value = {};
};

const isList = computed(() => selectedSource.value === LIST);
const uploadState = computed<ProgressStepState>(() => {
    if (phase.value === "uploading") return "active";
    if (phase.value === "upload_failed") return "failed";
    return phase.value === "idle" ? "pending" : "done";
});
const analyseState = computed<ProgressStepState>(() => {
    if (phase.value === "analysing") return "active";
    if (phase.value === "analysed") return "done";
    return phase.value === "analysis_failed" ? "failed" : "pending";
});
const analyseDetail = computed(() => {
    if (phase.value === "analysis_failed") return uploadError.value;
    if (phase.value !== "analysed" || !upload.value) return undefined;
    const recognised = upload.value.kind === LIST ? LIST : upload.value.source;
    if (!recognised) return t("pages.deck_import.steps.not_detected");
    const source = upload.value.app
        ? t(`pages.deck_import.apps.${upload.value.app}`)
        : t(`pages.deck_import.sources.${recognised}`);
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
    {
        key: "upload",
        label: t("pages.deck_import.steps.upload"),
        state: uploadState.value,
        progress: progress.value,
        detail: phase.value === "upload_failed" ? uploadError.value : undefined
    },
    {
        key: "analyse",
        label: t("pages.deck_import.steps.analyse"),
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
                v-model:phase="phase"
                v-model:progress="progress"
                v-model:error="uploadError"
                action="/decks/import/upload"
                :allowed-types="allowedTypes"
                :max-bytes="maxUploadBytes"
                :disabled="importBusy"
                @success="onUploaded"
                @clear="onCleared"
            />
            <template #text>
                <p class="paste-hint">
                    {{ $t("pages.deck_import.paste_hint") }}
                    <Link class="text-link" href="/decks/import-list">{{ $t("pages.deck_import.paste_link") }}</Link>
                </p>
            </template>
        </form-group>
        <form-group v-if="phase !== 'idle'">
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
.paste-hint {
    margin: 0;
}
</style>
