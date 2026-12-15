<script setup lang="ts">
/******************************************************************************
 * Import a collection file: the file first, everything else once the server
 * has read it. The upload says which app the file comes from, which picks
 * the source; the container picked here takes every card. The steps show
 * the upload's bar, the server reading the file, then the import, which
 * ends on the report page ({@see ImportReportPage}).
 *****************************************************************************/
import { Head, router, usePage } from "@inertiajs/vue3";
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
import LabelledLink from "Components/UI/LabelledLink.vue";
import ProgressSteps, { type ProgressStep, type ProgressStepState } from "Components/UI/ProgressSteps.vue";
import type { BreadcrumbItem } from "Composables/useBreadcrumbs.ts";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import type { Container } from "Types/container";
import type { ContainerListItem } from "Types/containerListItem";
const props = defineProps<{
    /** Pre-selected container from route model binding, or null when accessed without an ID. */
    container: Container | null;
    /** All containers belonging to the user, for the target dropdown. */
    containers: ContainerListItem[];
    /** Maximum upload size in bytes, from config('cantrip.csv_upload.max_bytes'). */
    maxUploadBytes: number;
    /** Allowed file extensions for the upload input (e.g. [".csv", ".txt"]). */
    allowedTypes: string[];
    /** Available import source format identifiers (e.g. ["cantrip", "moxfield", "archidekt"]). */
    sources: string[];
}>();
/** How long "done" shows before the report opens. */
const REPORT_DELAY_MS = 800;
/** Sources with a note on how their export is read (`pages.import.explanations.<source>`). */
const SOURCES_WITH_EXPLANATION = ["cantrip", "archidekt", "manabox", "delverlens", "dragonshield", "deckbox"];
const { t } = useI18n();
const page = usePage();
const { setBreadcrumbs } = useBreadcrumbs();
const crumbs: BreadcrumbItem[] = [{ labelKey: "pages.collection.link", href: "/collection", icon: "collection" }];
if (props.container) {
    crumbs.push({
        label: props.container.name,
        href: `/containers/${props.container.id}`,
        icon: "storage"
    });
}
crumbs.push({ labelKey: "pages.import.link" });
setBreadcrumbs(crumbs);
/** Container options formatted for MonoSelect. */
const containerOptions = computed(() =>
    props.containers.map(c => ({
        value: c.id,
        label: c.name
    }))
);
/** Source format options with translated labels for MonoSelect. */
const sourceOptions = computed(() =>
    props.sources.map(s => ({
        value: s,
        label: t(`pages.import.sources.${s}`)
    }))
);

const phase = ref<UploadPhase>("idle");
const progress = ref(0);
const uploadError = ref("");
/** What the server made of the file: its name on the tmp disk and the source it recognised. */
const upload = ref<{ filename: string; source: string | null } | null>(null);
const selectedSource = ref("");
const selectedContainer = ref(props.container?.id ?? "");

const importState = ref<"idle" | "running" | "done" | "failed">("idle");
const importErrors = ref<Record<string, string>>({});
const importMessage = ref("");
/** The import runs or has run: the form stays as it was sent. */
const importBusy = computed(() => importState.value === "running" || importState.value === "done");
let reportTimer: number | undefined;
onBeforeUnmount(() => window.clearTimeout(reportTimer));

const onUploaded = (response: unknown) => {
    const answer = response as { filename: string; source: string | null };
    upload.value = { filename: answer.filename, source: answer.source };
    selectedSource.value = answer.source && props.sources.includes(answer.source) ? answer.source : "";
    importState.value = "idle";
    importErrors.value = {};
};
/** The help page's section about the picked source (`ImportHelp`'s anchors). */
const helpAnchor = computed(() => (selectedSource.value ? `collection-${selectedSource.value}` : "collections"));
const onCleared = () => {
    upload.value = null;
    selectedSource.value = "";
    importState.value = "idle";
    importErrors.value = {};
};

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
    return upload.value.source
        ? t("pages.import.steps.detected", { source: t(`pages.import.sources.${upload.value.source}`) })
        : t("pages.import.steps.not_detected");
});
const steps = computed<ProgressStep[]>(() => [
    {
        key: "upload",
        label: t("pages.import.steps.upload"),
        state: uploadState.value,
        progress: progress.value,
        detail: phase.value === "upload_failed" ? uploadError.value : undefined
    },
    { key: "analyse", label: t("pages.import.steps.analyse"), state: analyseState.value, detail: analyseDetail.value },
    {
        key: "import",
        label: t("pages.import.steps.import"),
        state: { idle: "pending", running: "active", done: "done", failed: "failed" }[
            importState.value
        ] as ProgressStepState,
        detail:
            importState.value === "done"
                ? t("pages.import.steps.done")
                : importState.value === "failed"
                  ? importMessage.value
                  : undefined
    }
]);

const canSubmit = computed(() => upload.value !== null && selectedSource.value !== "" && !importBusy.value);
/** Import the file; on success show "done" a moment, then open the report. */
const submit = async (): Promise<void> => {
    if (!canSubmit.value || !upload.value) return;
    importState.value = "running";
    importErrors.value = {};
    importMessage.value = "";
    const result = await postJson<{ redirect: string }>(
        "/collection/import",
        { source: selectedSource.value, container: selectedContainer.value || null, filename: upload.value.filename },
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
</script>

<template>
    <Head
        ><title>{{ $t("pages.import.title") }}</title></Head
    >
    <headline>
        <icon name="upload" :size="3" />
        {{ $t("pages.import.title") }}
    </headline>
    <form class="form" @submit.prevent="submit">
        <form-group :label="$t('pages.import.file')">
            <file-upload
                v-model:phase="phase"
                v-model:progress="progress"
                v-model:error="uploadError"
                action="/collection/import/upload"
                :allowed-types="allowedTypes"
                :max-bytes="maxUploadBytes"
                :disabled="importBusy"
                @success="onUploaded"
                @clear="onCleared"
            />
            <template #text>
                <p class="import-help">
                    <labelled-link :href="`/help/import#${helpAnchor}`" new-tab>{{
                        $t(selectedSource ? "pages.help.import.link_source" : "pages.help.import.link_here")
                    }}</labelled-link>
                </p>
            </template>
        </form-group>
        <form-group v-if="phase !== 'idle'">
            <progress-steps :steps="steps" />
        </form-group>
        <template v-if="upload">
            <form-group
                :label="$t('pages.import.source')"
                for-id="source"
                :required="true"
                :error="importErrors.source ?? (selectedSource === '' ? $t('pages.import.source_missing') : '')"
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
            <form-group v-if="SOURCES_WITH_EXPLANATION.includes(selectedSource)">
                <form-legend
                    :items="[
                        { slot: 'line1', icon: 'info' },
                        { slot: 'line2', icon: 'info' }
                    ]"
                >
                    <template #line1>{{ $t(`pages.import.explanations.${selectedSource}.line1`) }}</template>
                    <template #line2>{{ $t(`pages.import.explanations.${selectedSource}.line2`) }}</template>
                </form-legend>
            </form-group>
            <form-group
                :label="$t('pages.import.target')"
                for-id="container"
                :error="importErrors.container ?? ''"
                :invalid="!!importErrors.container"
            >
                <mono-select
                    :options="containerOptions"
                    :selected="selectedContainer"
                    addon-icon="storage"
                    :disabled="importBusy"
                    @change="selectedContainer = $event"
                />
            </form-group>
            <form-group>
                <button type="submit" class="btn-primary" :disabled="!canSubmit">
                    <icon name="save" />
                    {{ $t("pages.import.submit") }}
                </button>
            </form-group>
        </template>
    </form>
</template>

<style scoped lang="scss">
.import-help {
    margin: 0;
}
</style>
