<script setup lang="ts">
/******************************************************************************
 * A drop zone for one file — drag it in or click to choose — and, once a
 * file is picked, a chip naming it with a button to remove it. The upload
 * starts at once; where it stands is the `phase`, `progress` and `error`
 * models, which the page shows as steps ({@see ProgressSteps}).
 *****************************************************************************/
import { ref, watch } from "vue";
import Icon from "Components/UI/Icon.vue";
import { useFormatting } from "Composables/useFormatting.ts";
import { type UploadPhase, useFileUpload } from "./useFileUpload.ts";
const props = withDefaults(
    defineProps<{
        /** URL to POST the file to. */
        action: string;
        /** Accepted extensions, for the file dialog, the check before sending and the list below (e.g. [".csv"]). */
        allowedTypes?: string[];
        /** Maximum file size in bytes, checked before sending and shown below. */
        maxBytes?: number;
        /** Keeps the file while the page works with it — the remove button is disabled. */
        disabled?: boolean;
    }>(),
    { allowedTypes: () => [".csv"], maxBytes: 0, disabled: false }
);
const emit = defineEmits<{
    /** The server's answer once it has read the file. */
    success: [response: unknown];
    /** The file was removed. */
    clear: [];
}>();
const phase = defineModel<UploadPhase>("phase", { default: "idle" });
const progress = defineModel<number>("progress", { default: 0 });
const error = defineModel<string>("error", { default: "" });
const { formatBytes } = useFormatting();
const upload = useFileUpload({
    action: () => props.action,
    allowedTypes: () => props.allowedTypes,
    maxBytes: () => props.maxBytes,
    onSuccess: response => emit("success", response),
    onClear: () => emit("clear")
});
const { file, clear } = upload;
watch(upload.phase, value => (phase.value = value), { flush: "sync" });
watch(upload.progress, value => (progress.value = value), { flush: "sync" });
watch(upload.error, value => (error.value = value), { flush: "sync" });

/** Something is dragged over the zone. Counted, as entering a child leaves the parent. */
const dragDepth = ref(0);
const onDragEnter = () => dragDepth.value++;
const onDragLeave = () => (dragDepth.value = Math.max(0, dragDepth.value - 1));
const onDrop = (event: DragEvent) => {
    dragDepth.value = 0;
    const dropped = event.dataTransfer?.files?.[0];
    if (dropped && !props.disabled) upload.pick(dropped);
};
const onChange = (event: Event) => {
    const input = event.target as HTMLInputElement;
    const picked = input.files?.[0];
    if (picked) upload.pick(picked);
    input.value = "";
};
</script>

<template>
    <div class="file-upload">
        <label
            v-if="!file"
            class="file-drop"
            :class="{ 'file-drop--over': dragDepth > 0, 'file-drop--disabled': disabled }"
            @dragenter.prevent="onDragEnter"
            @dragover.prevent
            @dragleave.prevent="onDragLeave"
            @drop.prevent="onDrop"
        >
            <input
                type="file"
                class="sr-only"
                :accept="allowedTypes.join(',')"
                :disabled="disabled"
                @change="onChange"
            />
            <icon name="upload" :size="4" class="file-drop__icon" />
            <span class="file-drop__title">{{ $t("components.file_upload.drop") }}</span>
            <span class="btn-default file-drop__button">{{ $t("components.file_upload.choose") }}</span>
            <ul class="file-upload__requirements" :aria-label="$t('components.file_upload.requirements')">
                <li
                    v-for="type in allowedTypes"
                    :key="type"
                    :aria-label="$t('components.file_upload.allowed_type', { type })"
                >
                    <icon name="file" />{{ type }}
                </li>
                <li
                    v-if="maxBytes"
                    :aria-label="$t('components.file_upload.max_size', { size: formatBytes(maxBytes) })"
                >
                    {{ formatBytes(maxBytes) }}
                </li>
            </ul>
        </label>
        <div v-else class="file-upload__chip">
            <icon name="file" :size="2" />
            <span class="file-upload__name">{{ file.name }}</span>
            <span class="file-upload__size">{{ formatBytes(file.size) }}</span>
            <button type="button" class="btn-default btn-clear" :disabled="disabled" @click="clear">
                <icon name="clear" />
                {{ $t("components.file_upload.clear") }}
            </button>
        </div>
    </div>
</template>

<style lang="scss" scoped>
/*
 * styles can be found in
 * resources/app/styles/components/form/_file-upload.scss
 */
</style>
