<script setup lang="ts">
/******************************************************************************
 * ToastContainer
 * Renders useToast()'s active list, and bridges Laravel's session flash into it.
 *
 * A toast may carry a link (`action`) — the passkey offer after a password
 * sign-in is one. Its countdown therefore pauses while the pointer is over the
 * toast or focus is inside it, so the link cannot be taken away mid-reach;
 * following the link dismisses the toast, since its offer has been taken up.
 *
 * Styles live in @/styles/components/_toast.scss (the content is teleported to
 * <body>, so it is styled globally rather than scoped here).
 *****************************************************************************/
import { Link, usePage } from "@inertiajs/vue3";
import { watch } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import { useToast } from "Composables/useToast";
import type { ToastType } from "Composables/useToast";
const { t } = useI18n();
const { activeToasts, addToast, removeToast, pauseToast, resumeToast } = useToast();
const page = usePage();
/** How long a flashed toast stays when the flash names no duration of its own. */
const FLASH_DURATION = 7000;
// Bridge Inertia session flash messages into the toast queue.
// We watch `flash.nonce` (a fresh per-response token set by HandleInertiaRequests
// whenever a message is flashed) instead of the `flash` object itself. Two
// consecutive submits with an identical message would otherwise share the same
// object reference after Inertia's merge, silencing the watcher.
// A flash may set its own duration (the passkey offer stays longer); otherwise
// 7000ms. { immediate: true } catches messages that arrive on the initial page load.
watch(
    () => page.props.flash?.nonce,
    nonce => {
        if (nonce === null || nonce === undefined) return;
        const flash = page.props.flash;
        if (flash?.message) {
            addToast(
                flash.message,
                (flash.type as ToastType) ?? "info",
                flash.duration ?? FLASH_DURATION,
                flash.action ?? undefined
            );
        }
    },
    { immediate: true }
);
/**
 * Restart a toast's clock when the user leaves it — unless they are still on it the other way.
 *
 * Pointer and focus each hold a toast open, and leaving by one must not restart the clock while
 * the other still holds it: a keyboard user whose mouse happens to drift off, or a pointer resting
 * on the toast while focus moves between its link and its close button (a `focusout` whose
 * `relatedTarget` is still inside).
 */
function onLeave(event: MouseEvent | FocusEvent, id: string): void {
    const item = event.currentTarget as HTMLElement | null;
    if (item) {
        const next = event instanceof FocusEvent ? (event.relatedTarget as Node | null) : null;
        if (event.type === "focusout" && (item.contains(next) || item.matches(":hover"))) return;
        if (event.type === "mouseleave" && item.contains(document.activeElement)) return;
    }
    resumeToast(id);
}

/** Map a toast severity level to its icon asset name. */
function iconName(type: ToastType): string {
    switch (type) {
        case "success":
            return "check";
        case "warning":
            return "warning";
        case "error":
            return "error";
        case "info":
        default:
            return "info";
    }
}
</script>

<template>
    <Teleport to="body">
        <div
            class="toast-container"
            role="region"
            :aria-label="t('toast.region')"
            aria-live="polite"
            aria-atomic="false"
        >
            <TransitionGroup name="toast">
                <div
                    v-for="toast in activeToasts"
                    :key="toast.id"
                    class="toast-container__item"
                    :class="`toast-container__item--${toast.type}`"
                    :style="toast.duration > 0 ? { '--toast-duration': `${toast.duration}ms` } : {}"
                    role="alert"
                    @mouseenter="pauseToast(toast.id)"
                    @mouseleave="onLeave($event, toast.id)"
                    @focusin="pauseToast(toast.id)"
                    @focusout="onLeave($event, toast.id)"
                >
                    <icon :name="iconName(toast.type)" />
                    <div class="toast-container__message">
                        <span>{{ toast.message }}</span>
                        <Link
                            v-if="toast.action"
                            class="toast-container__action"
                            :href="toast.action.href"
                            @click="removeToast(toast.id)"
                        >
                            {{ toast.action.label }}
                        </Link>
                    </div>
                    <button class="btn-close" :aria-label="t('toast.close')" @click="removeToast(toast.id)">
                        <icon name="close" />
                    </button>
                    <div v-if="toast.duration > 0" class="toast-container__progress" />
                </div>
            </TransitionGroup>
        </div>
    </Teleport>
</template>

<style lang="scss" scoped>
/**
 * styles for this component are located in
 * @/styles/components/_toast.scss
 */
</style>
