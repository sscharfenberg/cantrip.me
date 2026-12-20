<script setup lang="ts">
/******************************************************************************
 * ApiTokenCreatedModal
 * The one time a token is shown whole: right after it was made.
 *
 * The server keeps only its hash, so once this dialog closes nobody can show it again — the
 * dialog says so first, and offers the copy button beside the token. The field is read-only and
 * selected on opening, so copying by hand works where the clipboard is refused. It also says where
 * a token belongs: on a server, never in a page's script, where every visitor could read it.
 *****************************************************************************/
import { onMounted, ref } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import { useClipboard } from "Composables/useClipboard.ts";
import type { CreatedApiToken } from "Types/apiTokens.ts";

const props = defineProps<{
    /** The token just made, with its whole value. */
    token: CreatedApiToken;
}>();

const emit = defineEmits<{ close: [] }>();

const { copied, copy } = useClipboard();
const inputRef = ref<HTMLInputElement | null>(null);

const onCopy = (): Promise<void> => copy(props.token.plain);

onMounted(() => {
    inputRef.value?.focus();
    inputRef.value?.select();
});
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ $t("pages.dashboard.api_tokens.created_modal.header") }}</template>
        <p>{{ $t("pages.dashboard.api_tokens.created_modal.intro", { name: token.name }) }}</p>
        <form-group
            for-id="api-token-value"
            :label="$t('pages.dashboard.api_tokens.created_modal.label')"
            addon-icon="key"
        >
            <input
                id="api-token-value"
                ref="inputRef"
                :value="token.plain"
                type="text"
                class="form-input api-token-value"
                readonly
                autocomplete="off"
                spellcheck="false"
            />
        </form-group>
        <p>{{ $t("pages.dashboard.api_tokens.created_modal.server") }}</p>
        <template #footer>
            <button type="button" class="btn-default" @click="onCopy">
                <icon :name="copied ? 'check' : 'copy'" />
                {{
                    copied
                        ? $t("pages.dashboard.api_tokens.created_modal.copied")
                        : $t("pages.dashboard.api_tokens.created_modal.copy")
                }}
            </button>
            <button type="button" class="btn-primary" @click="emit('close')">
                <icon name="check" />
                {{ $t("pages.dashboard.api_tokens.created_modal.done") }}
            </button>
        </template>
    </modal>
</template>

<style scoped lang="scss">
.api-token-value {
    font-family: monospace;
}
</style>
