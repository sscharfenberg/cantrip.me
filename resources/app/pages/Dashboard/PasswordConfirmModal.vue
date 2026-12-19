<script setup lang="ts">
/******************************************************************************
 * PasswordConfirmModal
 * "Confirm it is you" — shown only when the server has asked for it, in front of an action that
 * sits behind `password.confirm`: adding or removing a passkey, signing out a device.
 *
 * Only when asked: `password.confirm` stays satisfied for `auth.password_timeout` after any
 * confirmation, so a section first simply tries and opens this on a 423 (usePasskeyManagement,
 * useSignedInDevices). Once confirmed, the section re-runs the action from this dialog's own button
 * press — so for "add a passkey", the browser's passkey dialog follows a click the user just made.
 *
 * Why the password at all: a session left open on a shared computer must not be enough to plant a
 * passkey, or to sign its owner out everywhere else.
 *
 * It says how long: "for the next 3 hours", from the server's own setting, rather than a "for a
 * while" that leaves the user guessing when they will be asked again.
 *****************************************************************************/
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useFormatting } from "Composables/useFormatting.ts";

const props = defineProps<{
    /** The server's refusal of the last attempt, shown under the field; '' for none. */
    error: string;
    /** A confirmation — or the action it unlocked — is in flight. */
    processing: boolean;
    /** How long a confirmation lasts, in seconds — the server's `auth.password_timeout`. */
    confirmedFor: number;
}>();

const emit = defineEmits<{
    /** The user entered their password; the section checks it. */
    confirm: [password: string];
    close: [];
}>();

const { t } = useI18n();
const { formatDuration } = useFormatting();

/** The intro, naming how long the confirmation lasts in the user's language ("3 Stunden"). */
const intro = computed(() =>
    t("pages.dashboard.password_confirm.intro", { duration: formatDuration(props.confirmedFor) })
);

const password = ref("");
const showPassword = ref(false);
const passwordRef = ref<HTMLInputElement | null>(null);
onMounted(() => passwordRef.value?.focus());
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ $t("pages.dashboard.password_confirm.header") }}</template>
        <form id="password-confirm-form" class="form" novalidate @submit.prevent="emit('confirm', password)">
            <form-legend :items="[{ slot: 'intro', icon: 'security' }]">
                <template #intro>{{ intro }}</template>
            </form-legend>
            <form-group
                for-id="password-confirm"
                :label="$t('pages.dashboard.password_confirm.label')"
                :required="true"
                addon-icon="key"
                :error="error"
                :invalid="!!error"
            >
                <input
                    id="password-confirm"
                    ref="passwordRef"
                    v-model="password"
                    :type="showPassword ? 'text' : 'password'"
                    name="password"
                    class="form-input"
                    autocomplete="current-password"
                />
                <template #button>
                    <button
                        type="button"
                        @mousedown.prevent
                        @click="showPassword = !showPassword"
                        :aria-label="showPassword ? $t('components.password.hide') : $t('components.password.show')"
                        tabindex="-1"
                    >
                        <icon :name="showPassword ? 'visibility-off' : 'visibility-on'" />
                        <span>{{
                            showPassword ? $t("components.password.hide") : $t("components.password.show")
                        }}</span>
                    </button>
                </template>
            </form-group>
        </form>
        <template #footer>
            <button
                type="submit"
                form="password-confirm-form"
                class="btn-primary"
                :disabled="processing || !password"
            >
                <icon name="check" />
                {{ $t("pages.dashboard.password_confirm.submit") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </template>
    </modal>
</template>
