<script setup lang="ts">
/******************************************************************************
 * ApiTokenDeleteModal
 * The confirmation in front of deleting an API token.
 *
 * It names the token, because a list of similar rows is where a per-row button hits the neighbour
 * of the one meant, and says what deleting does: a server still using it is refused from then on.
 * The deletion itself is the section's, so this only asks.
 *****************************************************************************/
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import type { ApiToken } from "Types/apiTokens.ts";

defineProps<{
    /** The token about to be deleted, for the sentence that names it. */
    token: ApiToken;
    /** A request is in flight — the button waits for it. */
    processing: boolean;
}>();

const emit = defineEmits<{
    /** The user confirmed; the section deletes it. */
    confirm: [];
    close: [];
}>();
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ $t("pages.dashboard.api_tokens.delete_modal.header") }}</template>
        <p>{{ $t("pages.dashboard.api_tokens.delete_modal.intro", { name: token.name }) }}</p>
        <template #footer>
            <button type="button" class="btn-primary" :disabled="processing" @click="emit('confirm')">
                <icon name="delete" />
                {{ $t("pages.dashboard.api_tokens.delete_modal.confirm") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </template>
    </modal>
</template>
