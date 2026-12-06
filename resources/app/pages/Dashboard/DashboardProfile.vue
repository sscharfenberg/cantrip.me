<script setup lang="ts">
import { Form, usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
const user = usePage().props.auth.user;
const name = ref(user?.name ?? "");
const email = ref(user?.email ?? "");
/** The server asks for the current password whenever the address changes. */
const emailChanges = computed(() => email.value.trim() !== (user?.email ?? ""));
const showCurrentPassword = ref(false);
</script>

<template>
    <headline :size="3" anchor-id="profileSection"
        ><icon name="mail" />{{ $t("pages.dashboard.profile.headline") }}</headline
    >
    <Form
        action="/user/profile-information"
        method="put"
        class="form"
        #default="{ errors, valid, invalid, validating, validate, processing }"
    >
        <form-legend
            :items="[
                { slot: 'intro', icon: 'info' },
                { slot: 'required', icon: 'info' }
            ]"
        >
            <template #intro>{{ $t("pages.dashboard.profile.intro") }}</template>
            <template #required>
                <i18n-t keypath="form.legend.required" scope="global">
                    <template #icon><icon name="required" /></template>
                </i18n-t>
            </template>
        </form-legend>
        <form-group
            for-id="name"
            :label="$t('form.fields.username')"
            :error="errors.name"
            :invalid="invalid('name')"
            :validated="valid('name')"
            :validating="validating"
            addon-icon="register"
            :required="true"
        >
            <input type="text" name="name" id="name" v-model="name" @change="validate('name')" class="form-input" />
        </form-group>
        <form-group
            for-id="email"
            :label="$t('form.fields.email')"
            :error="errors.email"
            :invalid="invalid('email')"
            :validated="valid('email')"
            :validating="validating"
            addon-icon="mail"
            :required="true"
        >
            <input
                type="email"
                name="email"
                id="email"
                v-model="email"
                @change="validate('email')"
                class="form-input"
            />
        </form-group>
        <form-group
            v-if="emailChanges"
            for-id="profile_current_password"
            :label="$t('form.fields.current_password')"
            :error="errors.current_password"
            :invalid="invalid('current_password')"
            :required="true"
            addon-icon="key"
        >
            <input
                :type="showCurrentPassword ? 'text' : 'password'"
                name="current_password"
                id="profile_current_password"
                autocomplete="current-password"
                class="form-input"
            />
            <template #button>
                <button
                    type="button"
                    @mousedown.prevent
                    @click="showCurrentPassword = !showCurrentPassword"
                    :aria-label="showCurrentPassword ? $t('components.password.hide') : $t('components.password.show')"
                    tabindex="-1"
                >
                    <icon :name="showCurrentPassword ? 'visibility-off' : 'visibility-on'" />
                    <span>{{
                        showCurrentPassword ? $t("components.password.hide") : $t("components.password.show")
                    }}</span>
                </button>
            </template>
            <template #text>{{ $t("pages.dashboard.profile.email_needs_password") }}</template>
        </form-group>
        <form-group>
            <button type="submit" class="btn-default" :disabled="processing">
                <icon name="save" />
                {{ $t("pages.dashboard.profile.submit") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </form-group>
    </Form>
</template>

<style scoped lang="scss">
.form {
    margin: 1em 0;
}
</style>
