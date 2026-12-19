<script setup lang="ts">
/******************************************************************************
 * Login
 * Name and password, then — for an account with two-factor on — the code.
 *
 * Passkeys are the second way in, and they never replace the first
 * (docs/passkeys.md). The name field carries `webauthn` in its autocomplete, so
 * a user with a passkey finds it in the field's own autofill list beside their
 * saved passwords, and a user without one sees nothing new; the button below
 * the form covers what autofill cannot — a browser without it, a hardware key, a
 * phone signing in on someone else's computer. Both run through usePasskeyLogin.
 * A passkey sign-in asks for no two-factor code (the passkey is already two
 * factors), so passkeys are not offered at the code step, and come back with
 * its "back" button; "stay signed in" applies to both ways in. The button is
 * drawn only where the browser can do WebAuthn at all. Under it, a note says
 * what the browser will ask for and where a passkey comes from — made on the
 * dashboard after a password sign-in — because a user who presses the button
 * without one meets an empty browser dialog and nothing here explains why.
 *****************************************************************************/
import { Head, usePage } from "@inertiajs/vue3";
import { computed, nextTick, onMounted, ref, watch } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import OTPInput from "Components/Form/OTPInput/OTPInput.vue";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import Switch from "Components/Form/Switch.vue";
import NarrowLayout from "Components/Layout/NarrowLayout.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import LinkGroup from "Components/UI/LinkGroup.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useLogin } from "Composables/useLogin.ts";
import { usePasskeyLogin } from "Composables/usePasskeyLogin.ts";
import { useToast } from "Composables/useToast.ts";
defineOptions({ layout: NarrowLayout });
const props = defineProps<{
    /**
     * Fortify's session status — set after a password reset or a verification
     * email being sent. Distinct from the app's own `flash.message`, which
     * `HandleInertiaRequests` reads from `session('message')`, so it has to be
     * surfaced here rather than by the global toast bridge.
     */
    status?: string;
}>();
const { addToast } = useToast();
onMounted(() => {
    if (props.status) addToast(props.status, "success");
});
const page = usePage();
const features = computed(() => page.props.features);
const showPassword = ref(false);
const {
    errors,
    name,
    password,
    remember,
    requiresTwoFactor,
    recoveryCode,
    showRecoveryCode,
    processing,
    submit,
    backToCredentials
} = useLogin();
const passkey = usePasskeyLogin(remember);
/** Passkey refs, unwrapped for the template (it auto-unwraps only top-level refs). */
const passkeySupported = passkey.supported;
const passkeyProcessing = passkey.processing;
const passkeyError = passkey.error;
/** Whether to offer passkeys at all: the feature is on and this browser can do WebAuthn. */
const offerPasskeys = passkeySupported;
/** Either way in is in flight — both buttons wait for it, so the two cannot race each other. */
const busy = computed<boolean>(() => processing.value || passkeyProcessing.value);
/** The name field's autocomplete: `webauthn` added while passkeys are on, which is what lets the
 *  browser list them in this field's autofill. */
const nameAutocomplete = computed<string>(() => (features.value.passkeys ? "username webauthn" : "username"));
// The code step has no name field for autofill to hang off, and a passkey sign-in would skip the
// code the user is now being asked for — so passkeys stop there, and resume once "back" returns to
// the name and password.
watch(requiresTwoFactor, challenged => {
    if (challenged) passkey.stop();
    else passkey.resume();
});
/** The note under the passkey button: what the browser will ask for, then where a passkey comes from. */
const passkeyNotes = [
    { slot: "how", icon: "info" },
    { slot: "setup", icon: "user-settings" }
];
const legendItems = computed(() => {
    const items = [{ slot: "required", icon: "info" }];
    if (requiresTwoFactor.value) items.push({ slot: "twoFactor", icon: "security" });
    return items;
});
const codeTypes = [
    { value: "2fa", label: "pages.login.2fa.toggle.2fa", checked: !showRecoveryCode.value },
    { value: "recovery", label: "pages.login.2fa.toggle.recovery", checked: showRecoveryCode.value }
];
/** Back to the password step, focus on the password — the name is still filled in. */
const goBack = async (): Promise<void> => {
    backToCredentials();
    await nextTick();
    document.getElementById("password")?.focus();
};
/** Flip between 2FA TOTP code and recovery code input based on the toggle. */
const onCodeTypeChange = (event: Event) => {
    const value = (event.target as HTMLInputElement | null)?.value;
    showRecoveryCode.value = value === "recovery";
};
</script>

<template>
    <Head
        ><title>{{ $t("pages.login.title") }}</title></Head
    >
    <headline>
        <icon name="key" :size="3" />
        {{ $t("pages.login.title") }}
    </headline>
    <form class="form" @submit.prevent="submit">
        <form-legend :items="legendItems">
            <template #required>
                <i18n-t keypath="form.legend.required" scope="global">
                    <template #icon><icon name="required" /></template>
                </i18n-t>
            </template>
            <template #twoFactor>{{ $t("form.legend.2fa") }}</template>
        </form-legend>
        <form-group
            v-if="!requiresTwoFactor"
            for-id="name"
            :label="$t('form.fields.username')"
            :error="errors.name ?? ''"
            addon-icon="register"
            :required="true"
            :invalid="!!errors?.name"
        >
            <input
                v-model="name"
                type="text"
                name="name"
                id="name"
                class="form-input"
                :autocomplete="nameAutocomplete"
            />
        </form-group>
        <form-group
            v-if="!requiresTwoFactor"
            for-id="password"
            :label="$t('form.fields.password')"
            :error="errors.password ?? ''"
            :invalid="!!errors?.password"
            :required="true"
            addon-icon="key"
        >
            <input
                v-model="password"
                :type="showPassword ? 'text' : 'password'"
                name="password"
                id="password"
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
                    <span>{{ showPassword ? $t("components.password.hide") : $t("components.password.show") }}</span>
                </button>
            </template>
        </form-group>
        <form-group v-if="!requiresTwoFactor" for-id="remember" :label="$t('form.fields.remember')">
            <template #addon>
                <Switch
                    :label="$t('form.fields.remember')"
                    ref-id="remember"
                    value="true"
                    :checked-initially="remember"
                    @change="remember = $event"
                />
            </template>
        </form-group>
        <form-group
            v-if="requiresTwoFactor"
            for-id="code"
            :label="showRecoveryCode ? $t('pages.login.2fa.recovery_code') : $t('pages.login.2fa.2fa_code')"
            :error="showRecoveryCode ? (errors.recovery_code ?? '') : (errors.code ?? '')"
            :invalid="showRecoveryCode ? !!errors.recovery_code : !!errors.code"
            :required="true"
        >
            <OTPInput
                v-if="!showRecoveryCode"
                id="code"
                v-model="recoveryCode"
                name="code"
                inputmode="numeric"
                autocomplete="one-time-code"
                :maxlength="6"
                autofocus
                @complete="() => submit()"
            />
            <input
                v-else
                id="code"
                v-model="recoveryCode"
                type="text"
                name="code"
                class="form-input"
                autocomplete="one-time-code"
                autofocus
            />
        </form-group>
        <form-group v-if="requiresTwoFactor">
            <radio-button-group name="type" :radio-buttons="codeTypes" @change="onCodeTypeChange" />
        </form-group>
        <form-group>
            <button type="submit" class="btn-primary" :disabled="busy">
                <icon name="key" />
                {{ requiresTwoFactor ? $t("pages.login.2fa.verify") : $t("pages.login.submit") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </form-group>
        <!-- The second way in. `type="button"`, so Enter in the password field still submits the
             password. -->
        <form-group v-if="offerPasskeys && !requiresTwoFactor" :error="passkeyError ?? ''" :invalid="!!passkeyError">
            <button type="button" class="btn-default" :disabled="busy" @click="passkey.signIn">
                <icon name="passkey" />
                {{ $t("pages.login.passkey.button") }}
                <loading-spinner v-if="passkeyProcessing" :size="2" />
            </button>
            <template #text>
                <form-legend :items="passkeyNotes">
                    <template #how>{{ $t("pages.login.passkey.hint") }}</template>
                    <template #setup>{{ $t("pages.login.passkey.setup") }}</template>
                </form-legend>
            </template>
        </form-group>
        <form-group v-if="requiresTwoFactor">
            <button type="button" class="btn-default" :disabled="processing" @click="goBack">
                <icon name="login" />
                {{ $t("pages.login.2fa.back") }}
            </button>
        </form-group>
        <form-group>
            <link-group :label="$t('pages.login.nav_label')">
                <labelled-link v-if="features.registration" href="/register">{{
                    $t("pages.register.link")
                }}</labelled-link>
                <labelled-link v-if="features.resetPasswords" href="/forgot">{{
                    $t("pages.forgot.link")
                }}</labelled-link>
                <labelled-link v-if="features.emailVerification" href="/resend-verification">{{
                    $t("pages.resend_verification.link")
                }}</labelled-link>
            </link-group>
        </form-group>
    </form>
</template>
