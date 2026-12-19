<script setup lang="ts">
/******************************************************************************
 * PasskeyRenameModal
 * Rename one of the user's passkeys — the way to tell two "Passkey" rows apart, or to call a
 * hardware key by its colour.
 *
 * An Inertia <Form>, because renaming is an ordinary save: the server answers with the page and a
 * flash, and a refused name comes back as the field's error. No password confirmation — a name
 * changes nothing about who can sign in (routes/web.auth.php).
 *
 * The submit button sits in the modal's footer, outside the <Form>, so it names the form by id,
 * and the form's own `start` / `finish` events drive its disabled state.
 *****************************************************************************/
import { Form } from "@inertiajs/vue3";
import { onMounted, ref } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import type { Passkey } from "Types/passkeys.ts";

const props = defineProps<{
    /** The passkey being renamed — its id is the URL, its name the field's starting value. */
    passkey: Passkey;
}>();

const emit = defineEmits<{ close: [] }>();

const name = ref(props.passkey.name);
/** Disables the button for the round trip, so a double press cannot send a second PATCH. */
const saving = ref(false);
const inputRef = ref<HTMLInputElement | null>(null);
onMounted(() => inputRef.value?.focus());
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ $t("pages.dashboard.passkeys.rename_modal.header") }}</template>
        <Form
            id="passkey-rename-form"
            :action="`/user/passkeys/${passkey.id}`"
            method="patch"
            class="form"
            :options="{ preserveScroll: true }"
            @start="saving = true"
            @finish="saving = false"
            @success="emit('close')"
            #default="{ errors }"
        >
            <form-group
                for-id="passkey-name"
                :label="$t('pages.dashboard.passkeys.rename_modal.label')"
                :error="errors.name ?? ''"
                :invalid="!!errors.name"
                :required="true"
                addon-icon="passkey"
            >
                <input
                    id="passkey-name"
                    ref="inputRef"
                    v-model="name"
                    type="text"
                    name="name"
                    class="form-input"
                    maxlength="60"
                    autocomplete="off"
                />
            </form-group>
        </Form>
        <template #footer>
            <button type="submit" form="passkey-rename-form" class="btn-primary" :disabled="saving || !name.trim()">
                <icon name="save" />
                {{ $t("pages.dashboard.passkeys.rename_modal.submit") }}
                <loading-spinner v-if="saving" :size="2" />
            </button>
        </template>
    </modal>
</template>
