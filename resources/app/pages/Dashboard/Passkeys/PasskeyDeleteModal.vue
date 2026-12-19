<script setup lang="ts">
/******************************************************************************
 * PasskeyDeleteModal
 * The confirmation in front of removing a passkey — and, mostly, what removing one does not do.
 *
 * It exists to say what is safe. The fear a user brings to this button is locking themselves out;
 * they cannot, because the password keeps working, and the dialog says so first. Then the one
 * thing that is not obvious: the passkey is gone from this account, but the password manager may
 * still hold it. Where the browser supports the Signal API the section tells it to drop the
 * passkey (usePasskeyManagement); where it does not, the manager keeps offering a passkey that no
 * longer opens anything, and the user is told where to delete it.
 *
 * It names the passkey, because a list of similar rows is where a per-row button hits the
 * neighbour of the one meant. The removal itself is the section's (it may need a password
 * first), so this only asks.
 *****************************************************************************/
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import type { Passkey } from "Types/passkeys.ts";

defineProps<{
    /** The passkey about to be removed, for the sentence that names it. */
    passkey: Passkey;
    /** A removal is in flight — the button waits for it. */
    processing: boolean;
}>();

const emit = defineEmits<{
    /** The user confirmed; the section removes it. */
    confirm: [];
    close: [];
}>();
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ $t("pages.dashboard.passkeys.delete_modal.header") }}</template>
        <p>{{ $t("pages.dashboard.passkeys.delete_modal.intro", { name: passkey.name }) }}</p>
        <p>{{ $t("pages.dashboard.passkeys.delete_modal.manager") }}</p>
        <template #footer>
            <button type="button" class="btn-primary" :disabled="processing" @click="emit('confirm')">
                <icon name="delete" />
                {{ $t("pages.dashboard.passkeys.delete_modal.confirm") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </template>
    </modal>
</template>
