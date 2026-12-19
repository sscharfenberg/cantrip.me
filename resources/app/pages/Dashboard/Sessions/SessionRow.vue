<script setup lang="ts">
/******************************************************************************
 * SessionRow
 * One of the user's signed-in devices: the browser and system it runs ("Firefox 133 on Windows"),
 * its address, when it was last active — or "This device" — and the button that signs it out.
 *
 * This device has no button: signing out here is the user menu's job, and the server refuses to
 * end the current session from the list (404).
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import { describeUserAgent } from "@/utils/userAgent.ts";
import Icon from "Components/UI/Icon.vue";
import { useFormatting } from "Composables/useFormatting.ts";
import type { UserSession } from "Types/userSessions.ts";

const props = defineProps<{
    session: UserSession;
    /** A sign-out is in flight — the button waits for it. */
    disabled?: boolean;
}>();

const emit = defineEmits<{
    /** Ask the section to sign this device out. */
    signOut: [session: UserSession];
}>();

const { t } = useI18n();
const { formatDateTime } = useFormatting();

/** "Firefox 133 on Windows", as much of it as the browser string tells. */
const device = computed<string>(() => {
    const { browser, os } = describeUserAgent(props.session.userAgent);
    const name = browser ?? t("pages.dashboard.sessions.unknown_browser");
    return os ? t("pages.dashboard.sessions.device", { browser: name, os }) : name;
});
</script>

<template>
    <li class="sessions__row" :class="{ 'sessions__row--current': session.current }">
        <icon name="system" />
        <span class="sessions__identity">
            <span class="sessions__name">{{ device }}</span>
            <span class="sessions__facts">
                <span v-if="session.current" class="sessions__current">{{ t("pages.dashboard.sessions.this_device") }}</span>
                <span v-else>{{
                    t("pages.dashboard.sessions.last_active", { date: formatDateTime(session.lastActiveAt) })
                }}</span>
                <span v-if="session.ipAddress">{{ t("pages.dashboard.sessions.ip", { ip: session.ipAddress }) }}</span>
            </span>
        </span>
        <!-- Icon only, with the device in the accessible name: a column of identical "sign out"
             labels tells a screen-reader user which row they are on only by counting. -->
        <span v-if="!session.current" class="sessions__controls">
            <button
                type="button"
                class="btn-default"
                :disabled="disabled"
                v-tooltip="t('pages.dashboard.sessions.sign_out')"
                :aria-label="t('pages.dashboard.sessions.sign_out_label', { device })"
                @click="emit('signOut', session)"
            >
                <icon name="logout" />
            </button>
        </span>
    </li>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

/* Glyph, identity, control — framed like the passkey rows above. */
.sessions__row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    padding: map.get(s.$components, "devices", "padding");
    border: map.get(s.$components, "devices", "border") solid map.get(c.$components, "devices", "border");
    gap: map.get(s.$components, "devices", "row-gap");

    background-color: map.get(c.$components, "devices", "background");
    border-radius: map.get(s.$components, "devices", "radius");
}

.sessions__identity {
    display: flex;
    flex-direction: column;

    min-width: min-content;
    flex: 1 1 auto;
}

.sessions__name {
    font-weight: 700;
}

.sessions__facts {
    display: flex;
    flex-wrap: wrap;

    column-gap: map.get(s.$components, "devices", "row-gap");

    color: map.get(c.$components, "devices", "muted");

    font-size: map.get(s.$components, "devices", "font-size");
}

.sessions__current {
    font-weight: 700;
}

.sessions__controls {
    display: flex;
    align-items: center;

    margin-inline-start: auto;
    gap: map.get(s.$components, "devices", "row-gap");
}
</style>
