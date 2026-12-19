<script setup lang="ts">
/******************************************************************************
 * DashboardSessions
 * The dashboard's "Signed-in devices": every device the account is signed in on right now, this
 * one first, each but this one with a button that signs it out, and "Sign out everywhere else".
 *
 * Both sign-outs also end "remember me" on every other device (UserSessions), which the intro
 * says — a device that is not listed, because its session has lapsed, can otherwise still sign
 * itself in with its cookie, and "Sign out everywhere else" is how to stop that too. So that
 * button is there even when this is the only device listed.
 *
 * The password prompt is a detour, not a step: a sign-out that comes back `needs-password` is
 * parked in `pending`, the prompt opens, and confirming re-runs exactly that sign-out.
 *****************************************************************************/
import { usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useSignedInDevices } from "Composables/useSignedInDevices.ts";
import type { DeviceActionResult } from "Composables/useSignedInDevices.ts";
import type { UserSession, UserSessionsPageProps } from "Types/userSessions.ts";
import PasswordConfirmModal from "../PasswordConfirmModal.vue";
import SessionRow from "./SessionRow.vue";

const page = usePage<Partial<UserSessionsPageProps>>();
const { processing, passwordError, signOut, signOutOthers, confirmPassword } = useSignedInDevices();

/** The user's live sessions, this device first — the server's order. */
const sessions = computed<UserSession[]>(() => page.props.sessions ?? []);
/** How long a password confirmation lasts; the fallback is Laravel's own default. */
const confirmedFor = computed<number>(() => page.props.passwordConfirmSeconds ?? 10800);

/** The sign-out waiting for a password confirmation; the prompt is open while this is set. */
const pending = ref<(() => Promise<DeviceActionResult>) | null>(null);
/** The password itself is being checked. */
const confirming = ref(false);

/** Run a sign-out; park it behind the password prompt when the server asks for one. */
const run = async (action: () => Promise<DeviceActionResult>): Promise<void> => {
    if ((await action()) === "needs-password") pending.value = action;
};

const onSignOut = (session: UserSession): Promise<void> => run(() => signOut(session));
const onSignOutOthers = (): Promise<void> => run(signOutOthers);

/** The prompt's confirmation: check the password, and on success run the parked sign-out again. */
const onPasswordConfirmed = async (password: string): Promise<void> => {
    if (confirming.value) return;
    confirming.value = true;
    try {
        if (!(await confirmPassword(password))) return;
        const action = pending.value;
        pending.value = null;
        if (action) await run(action);
    } finally {
        confirming.value = false;
    }
};

/** Close the prompt without confirming — the parked sign-out is dropped. */
const onPasswordClosed = (): void => {
    pending.value = null;
    passwordError.value = "";
};
</script>

<template>
    <headline :size="3" anchor-id="sessionsSection">
        <icon name="system" />
        {{ $t("pages.dashboard.sessions.headline") }}
    </headline>
    <div class="form">
        <form-legend :items="[{ slot: 'intro', icon: 'info' }]">
            <template #intro>{{ $t("pages.dashboard.sessions.intro") }}</template>
        </form-legend>
        <ul class="sessions" :aria-label="$t('pages.dashboard.sessions.list_label')">
            <session-row
                v-for="session in sessions"
                :key="session.key"
                :session="session"
                :disabled="processing"
                @sign-out="onSignOut"
            />
        </ul>
        <form-group>
            <button type="button" class="btn-default" :disabled="processing" @click="onSignOutOthers">
                <icon name="logout" />
                {{ $t("pages.dashboard.sessions.sign_out_others") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </form-group>
    </div>
    <password-confirm-modal
        v-if="pending"
        :error="passwordError"
        :processing="confirming || processing"
        :confirmed-for="confirmedFor"
        @confirm="onPasswordConfirmed"
        @close="onPasswordClosed"
    />
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/sizes" as s;

.form {
    margin: 1em 0;
}

.sessions {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$components, "devices", "gap");

    list-style: none;
}
</style>
