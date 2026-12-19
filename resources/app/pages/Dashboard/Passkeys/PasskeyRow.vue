<script setup lang="ts">
/******************************************************************************
 * PasskeyRow
 * One of the user's passkeys: what it is called, when it was added and last used, and the two
 * things a user does with one — rename it, remove it.
 *
 * The name is usually a password manager ("iCloud Keychain", "Google Password Manager"): a synced
 * passkey lives in that manager on all of the user's devices, so the manager is the answer to
 * "which one is this?". "Passkey" is what one is called when its AAGUID names nothing.
 *
 * "Last used" is the fact a user checks before removing one — a passkey never used is safe to
 * drop, one used this morning is the one they actually sign in with — so it is always shown,
 * "never" included.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import { useFormatting } from "Composables/useFormatting.ts";
import type { Passkey } from "Types/passkeys.ts";

const props = defineProps<{
    /** The passkey this row is about, as DashboardController sends it. */
    passkey: Passkey;
    /** An add or remove is in flight — the controls wait for it. */
    disabled?: boolean;
}>();

const emit = defineEmits<{
    /** Ask the section to open the rename dialog for this row. */
    rename: [passkey: Passkey];
    /** Ask the section to confirm removing this row. */
    remove: [passkey: Passkey];
}>();

const { t } = useI18n();
const { formatDate } = useFormatting();

/** When it was added, as a date in the user's locale; null when the server sent none. */
const added = computed<string | null>(() => (props.passkey.createdAt ? formatDate(props.passkey.createdAt) : null));

/** When it last signed the user in, or the word for never. */
const lastUsed = computed<string>(() =>
    props.passkey.lastUsedAt ? formatDate(props.passkey.lastUsedAt) : t("pages.dashboard.passkeys.never_used")
);
</script>

<template>
    <li class="passkeys__row">
        <icon name="passkey" />
        <span class="passkeys__identity">
            <span class="passkeys__name">{{ passkey.name }}</span>
            <span class="passkeys__facts">
                <span v-if="added">{{ t("pages.dashboard.passkeys.added_on", { date: added }) }}</span>
                <span>{{ t("pages.dashboard.passkeys.last_used", { date: lastUsed }) }}</span>
            </span>
        </span>
        <!-- Icon only, with the passkey's name in the accessible name: a column of identical
             "remove" labels tells a screen-reader user which row they are on only by counting. -->
        <span class="passkeys__controls">
            <button
                type="button"
                class="btn-default"
                :disabled="disabled"
                v-tooltip="t('pages.dashboard.passkeys.rename')"
                :aria-label="t('pages.dashboard.passkeys.rename_label', { name: passkey.name })"
                @click="emit('rename', passkey)"
            >
                <icon name="edit" />
            </button>
            <button
                type="button"
                class="btn-default"
                :disabled="disabled"
                v-tooltip="t('pages.dashboard.passkeys.remove')"
                :aria-label="t('pages.dashboard.passkeys.remove_label', { name: passkey.name })"
                @click="emit('remove', passkey)"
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

/* Glyph, identity, controls — the identity takes the slack, so the controls line up down the
   list however long a name runs. It wraps rather than shrinking. */
.passkeys__row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    padding: map.get(s.$components, "passkeys", "padding");
    border: map.get(s.$components, "passkeys", "border") solid map.get(c.$components, "passkeys", "border");
    gap: map.get(s.$components, "passkeys", "row-gap");

    background-color: map.get(c.$components, "passkeys", "background");
    border-radius: map.get(s.$components, "passkeys", "radius");
}

.passkeys__identity {
    display: flex;
    flex-direction: column;

    min-width: min-content;
    flex: 1 1 auto;
}

.passkeys__name {
    font-weight: 700;
}

.passkeys__facts {
    display: flex;
    flex-wrap: wrap;

    column-gap: map.get(s.$components, "passkeys", "row-gap");

    color: map.get(c.$components, "passkeys", "muted");

    font-size: map.get(s.$components, "passkeys", "font-size");
}

/* Pinned to the trailing edge on whichever line they end up on. */
.passkeys__controls {
    display: flex;
    align-items: center;

    margin-inline-start: auto;
    gap: map.get(s.$components, "passkeys", "row-gap");
}
</style>
