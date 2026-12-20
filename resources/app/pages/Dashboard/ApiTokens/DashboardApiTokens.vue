<script setup lang="ts">
/******************************************************************************
 * DashboardApiTokens
 * The dashboard's API tokens: what a token is for, the limits every token of the account shares,
 * the user's own tokens, and the form that makes one (docs/api.md → Tokens).
 *
 * Making a token asks for a fresh password confirmation: the password prompt is a detour, not a
 * step — a make that comes back `needs-password` is parked in `pending`, the prompt opens, and
 * confirming re-runs exactly that make. The token arrives whole in the answer and is shown once,
 * in its own dialog; the list only ever shows its last characters.
 *
 * The form is not offered where the server would refuse it: while the account's API access is
 * suspended, or while it holds the most tokens an account may. A sentence says why instead.
 *****************************************************************************/
import { usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useApiTokens } from "Composables/useApiTokens.ts";
import type { ApiTokenActionResult } from "Composables/useApiTokens.ts";
import { useFormatting } from "Composables/useFormatting.ts";
import type { ApiAccess, ApiToken, ApiTokensPageProps } from "Types/apiTokens.ts";
import PasswordConfirmModal from "../PasswordConfirmModal.vue";
import ApiTokenCreatedModal from "./ApiTokenCreatedModal.vue";
import ApiTokenDeleteModal from "./ApiTokenDeleteModal.vue";
import ApiTokenRow from "./ApiTokenRow.vue";

const page = usePage<Partial<ApiTokensPageProps>>();
const { processing, nameError, passwordError, created, create, remove, confirmPassword } = useApiTokens();
const { formatDate } = useFormatting();

/** The user's tokens, oldest first — the server's order. */
const tokens = computed<ApiToken[]>(() => page.props.apiTokens ?? []);
/** The account's standing and the limits; the fallbacks only close the type's gap. */
const access = computed<ApiAccess>(
    () =>
        page.props.apiAccess ?? {
            suspendedAt: null,
            perMinute: 60,
            perDay: 120,
            maxTokens: 5,
            suspendAfterDays: 3,
            withinDays: 7
        }
);
/** How long a password confirmation lasts; the fallback is Laravel's own default. */
const confirmedFor = computed<number>(() => page.props.passwordConfirmSeconds ?? 10800);

/** Since when the account's API access is suspended, as a date; null while it is not. */
const suspendedSince = computed<string | null>(() =>
    access.value.suspendedAt ? formatDate(access.value.suspendedAt) : null
);
/** The account holds the most tokens it may. */
const full = computed<boolean>(() => tokens.value.length >= access.value.maxTokens);
/** Whether the form is offered at all. */
const canCreate = computed<boolean>(() => suspendedSince.value === null && !full.value);

/** Legend lines: what a token is, the limits, and why the form is missing where it is. */
const legendItems = computed(() => {
    const items = [
        { slot: "intro", icon: "info" },
        { slot: "limits", icon: "security" }
    ];
    if (suspendedSince.value) items.push({ slot: "suspended", icon: "warning" });
    else if (full.value) items.push({ slot: "full", icon: "warning" });
    return items;
});

/** The name typed for the next token. */
const name = ref("");
/** The token whose delete dialog is open. */
const removing = ref<ApiToken | null>(null);
/** The make waiting for a password confirmation; the prompt is open while this is set. */
const pending = ref<(() => Promise<ApiTokenActionResult>) | null>(null);
/** The password itself is being checked. */
const confirming = ref(false);

/** Run a make; park it behind the password prompt when the server asks for one. */
const run = async (action: () => Promise<ApiTokenActionResult>): Promise<void> => {
    const result = await action();
    if (result === "needs-password") pending.value = action;
    if (result === "done") name.value = "";
};

/** The form's submit: make a token by the name typed — the name read now, not when re-run. */
const onCreate = (): void => {
    const typed = name.value.trim();
    if (!typed) return;
    void run(() => create(typed));
};

/** The delete dialog's confirmation: close it and delete; the row leaves with the reload. */
const onRemove = (): void => {
    const token = removing.value;
    removing.value = null;
    if (token) void remove(token);
};

/**
 * The prompt's confirmation: check the password, and on success run the parked make again.
 *
 * The prompt stays open with the server's message under the field when the password is wrong.
 */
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

/** Close the prompt without confirming — the parked make is dropped, nothing was made. */
const onPasswordClosed = (): void => {
    pending.value = null;
    passwordError.value = "";
};
</script>

<template>
    <headline :size="3" anchor-id="apiTokensSection">
        <icon name="key" />
        {{ $t("pages.dashboard.api_tokens.headline") }}
    </headline>
    <form class="form" novalidate @submit.prevent="onCreate">
        <form-legend :items="legendItems">
            <template #intro>{{ $t("pages.dashboard.api_tokens.intro") }}</template>
            <template #limits>
                {{
                    $t("pages.dashboard.api_tokens.limits", {
                        perMinute: access.perMinute,
                        perDay: access.perDay,
                        days: access.suspendAfterDays,
                        within: access.withinDays
                    })
                }}
                <labelled-link href="/help/api">{{ $t("pages.dashboard.api_tokens.help") }}</labelled-link>
            </template>
            <template #suspended>{{ $t("pages.dashboard.api_tokens.suspended", { date: suspendedSince }) }}</template>
            <template #full>{{ $t("pages.dashboard.api_tokens.full", { max: access.maxTokens }) }}</template>
        </form-legend>
        <!-- A list, so a screen reader announces how many before the rows. -->
        <ul v-if="tokens.length" class="api-tokens" :aria-label="$t('pages.dashboard.api_tokens.list_label')">
            <api-token-row
                v-for="token in tokens"
                :key="token.id"
                :token="token"
                :disabled="processing"
                @remove="removing = $event"
            />
        </ul>
        <template v-if="canCreate">
            <form-group
                for-id="api-token-name"
                :label="$t('pages.dashboard.api_tokens.name_label')"
                :error="nameError"
                :invalid="!!nameError"
                :required="true"
                addon-icon="key"
            >
                <input
                    id="api-token-name"
                    v-model="name"
                    type="text"
                    name="name"
                    class="form-input"
                    maxlength="60"
                    autocomplete="off"
                    :placeholder="$t('pages.dashboard.api_tokens.name_placeholder')"
                />
            </form-group>
            <form-group>
                <button type="submit" class="btn-default" :disabled="processing || !name.trim()">
                    <icon name="add" />
                    {{ $t("pages.dashboard.api_tokens.create") }}
                    <loading-spinner v-if="processing" :size="2" />
                </button>
            </form-group>
        </template>
    </form>
    <api-token-created-modal v-if="created" :token="created" @close="created = null" />
    <api-token-delete-modal
        v-if="removing"
        :token="removing"
        :processing="processing"
        @confirm="onRemove"
        @close="removing = null"
    />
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

/* The rows, stacked. */
.api-tokens {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$components, "api-tokens", "gap");

    list-style: none;
}
</style>
