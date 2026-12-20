<script setup lang="ts">
/******************************************************************************
 * ApiTokenRow
 * One of the user's API tokens: its name, its last characters, when it was made and last used,
 * and the one thing a user does with one — delete it.
 *
 * The token itself is never here: the server keeps only its hash. The last four characters are
 * what the user compares with the configuration of a server to find out which token it holds.
 *
 * "Last used" is the fact a user checks before deleting one — a token never used is safe to drop,
 * one used a minute ago is a server still reading the API — so it is always shown, "never"
 * included.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import { useFormatting } from "Composables/useFormatting.ts";
import type { ApiToken } from "Types/apiTokens.ts";

const props = defineProps<{
    /** The token this row is about, as DashboardController sends it. */
    token: ApiToken;
    /** A request is in flight — the control waits for it. */
    disabled?: boolean;
}>();

const emit = defineEmits<{
    /** Ask the section to confirm deleting this row. */
    remove: [token: ApiToken];
}>();

const { t } = useI18n();
const { formatDate } = useFormatting();

/** When it was made, as a date in the user's locale; null when the server sent none. */
const added = computed<string | null>(() => (props.token.createdAt ? formatDate(props.token.createdAt) : null));

/** When a request last used it, or the word for never. */
const lastUsed = computed<string>(() =>
    props.token.lastUsedAt ? formatDate(props.token.lastUsedAt) : t("pages.dashboard.api_tokens.never_used")
);
</script>

<template>
    <li class="api-tokens__row">
        <icon name="key" />
        <span class="api-tokens__identity">
            <span class="api-tokens__name">{{ token.name }}</span>
            <span class="api-tokens__facts">
                <code class="api-tokens__hint">{{ t("pages.dashboard.api_tokens.hint", { hint: token.hint }) }}</code>
                <span v-if="added">{{ t("pages.dashboard.api_tokens.added_on", { date: added }) }}</span>
                <span>{{ t("pages.dashboard.api_tokens.last_used", { date: lastUsed }) }}</span>
            </span>
        </span>
        <!-- Icon only, with the token's name in the accessible name: a column of identical
             "delete" labels tells a screen-reader user which row they are on only by counting. -->
        <span class="api-tokens__controls">
            <button
                type="button"
                class="btn-default"
                :disabled="disabled"
                v-tooltip="t('pages.dashboard.api_tokens.remove')"
                :aria-label="t('pages.dashboard.api_tokens.remove_label', { name: token.name })"
                @click="emit('remove', token)"
            >
                <icon name="delete" />
            </button>
        </span>
    </li>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

/* Glyph, identity, control — framed like the passkey rows above. */
.api-tokens__row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    padding: map.get(s.$components, "api-tokens", "padding");
    border: map.get(s.$components, "api-tokens", "border") solid map.get(c.$components, "api-tokens", "border");
    gap: map.get(s.$components, "api-tokens", "row-gap");

    background-color: map.get(c.$components, "api-tokens", "background");
    border-radius: map.get(s.$components, "api-tokens", "radius");
}

.api-tokens__identity {
    display: flex;
    flex-direction: column;

    min-width: min-content;
    flex: 1 1 auto;
}

.api-tokens__name {
    overflow-wrap: anywhere;

    font-weight: 700;
}

.api-tokens__facts {
    display: flex;
    flex-wrap: wrap;

    column-gap: map.get(s.$components, "api-tokens", "row-gap");

    color: map.get(c.$components, "api-tokens", "muted");

    font-size: map.get(s.$components, "api-tokens", "font-size");
}

.api-tokens__controls {
    display: flex;
    align-items: center;

    margin-inline-start: auto;
    gap: map.get(s.$components, "api-tokens", "row-gap");
}
</style>
