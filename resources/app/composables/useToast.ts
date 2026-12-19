import type { Ref } from "vue";
import { ref } from "vue";

/** Severity level of a toast notification. */
export type ToastType = "info" | "success" | "warning" | "error";

/**
 * A link drawn inside a toast — for a message that offers somewhere to go next, such as the
 * passkey offer after a password sign-in (App\Http\Responses\Concerns\OffersPasskey).
 */
export type ToastAction = {
    /** The link's text, already translated. */
    label: string;
    /** Where it leads — an app path, visited through Inertia. */
    href: string;
};

/** A single toast notification entry. */
export type Toast = {
    id: string;
    message: string;
    type: ToastType;
    /** Auto-dismiss delay in milliseconds. `0` disables auto-dismiss. */
    duration: number;
    /** An optional link inside the toast. */
    action?: ToastAction;
};

/** Return type of the {@link useToast} composable. */
export type UseToastReturn = {
    activeToasts: Ref<Toast[]>;
    addToast: (message: string, type?: ToastType, duration?: number, action?: ToastAction) => void;
    removeToast: (id: string) => void;
    /** Stop a toast's clock while the user is on it (pointer over it, or focus inside it). */
    pauseToast: (id: string) => void;
    /** Start it again with whatever time it had left. */
    resumeToast: (id: string) => void;
};

/** Maximum number of toasts shown simultaneously. Additional toasts are queued. */
const MAX_VISIBLE = 5;

/** Default auto-dismiss delay in milliseconds. */
const DEFAULT_DURATION = 5000;

// Module-level state — all consumers share the same singleton instance,
// so toasts triggered from composables, plain .ts files, and Vue components
// all appear in the same rendered list.
const activeToasts = ref<Toast[]>([]);
const queue = ref<Toast[]>([]);
const timers = new Map<string, ReturnType<typeof setTimeout>>();
/** When each running toast is due to go, so a pause can work out how much time it had left. */
const deadlines = new Map<string, number>();
/** What a paused toast had left when it was paused, waiting for {@link resumeToast}. */
const remaining = new Map<string, number>();

/**
 * Schedule automatic removal of a toast after `duration` milliseconds.
 * Does nothing when `duration` is 0 (manual-dismiss only).
 *
 * @param id       - UUID of the toast to remove.
 * @param duration - Delay in milliseconds before removal.
 */
function scheduleRemoval(id: string, duration: number) {
    if (duration > 0) {
        deadlines.set(id, Date.now() + duration);
        timers.set(
            id,
            setTimeout(() => removeToast(id), duration)
        );
    }
}

/**
 * Stop a toast's countdown, remembering how much of it was left.
 *
 * Why a toast pauses at all: one carrying a link has to stay while the user moves to it and reads
 * it — a timer that keeps running under the pointer takes the link away mid-reach, and a keyboard
 * user tabbing into it would lose it the same way (WCAG 2.2.1, timing adjustable). A toast with no
 * timer, or one already paused, is left alone, so a second `mouseenter` cannot shorten what the
 * first one saved.
 *
 * @param id - UUID of the toast to pause.
 */
function pauseToast(id: string) {
    const timer = timers.get(id);
    const deadline = deadlines.get(id);
    if (timer === undefined || deadline === undefined) return;
    clearTimeout(timer);
    timers.delete(id);
    deadlines.delete(id);
    remaining.set(id, Math.max(0, deadline - Date.now()));
}

/**
 * Restart a paused toast's countdown from where it stopped.
 *
 * A floor of one second, so a toast paused in its last moment does not vanish the instant the
 * pointer leaves it — the user has just looked away from it, not finished with it.
 *
 * @param id - UUID of the toast to resume.
 */
function resumeToast(id: string) {
    const left = remaining.get(id);
    if (left === undefined) return;
    remaining.delete(id);
    scheduleRemoval(id, Math.max(left, 1000));
}

/**
 * Remove a toast by ID, cancel its timer, and promote the next queued toast
 * into the active list (if any).
 *
 * Defined at module level so it can be referenced by {@link scheduleRemoval}
 * before the composable function is called.
 *
 * @param id - UUID of the toast to remove.
 */
function removeToast(id: string) {
    const timer = timers.get(id);
    if (timer) {
        clearTimeout(timer);
        timers.delete(id);
    }
    deadlines.delete(id);
    remaining.delete(id);
    activeToasts.value = activeToasts.value.filter(t => t.id !== id);
    // Promote the next queued toast now that a slot has freed up.
    if (queue.value.length > 0) {
        const next = queue.value.shift()!;
        activeToasts.value.push(next);
        scheduleRemoval(next.id, next.duration);
    }
}

/**
 * Composable for displaying toast notifications from anywhere in the app.
 *
 * State lives at module level, so calling `useToast()` from a plain `.ts`
 * file, a composable, or a Vue component all share the same active list and
 * queue. The `ToastContainer` component (mounted once in each layout) reads
 * `activeToasts` and renders the visible toasts.
 *
 * At most {@link MAX_VISIBLE} toasts are shown at the same time. Any excess
 * toasts are queued and promoted automatically as slots free up.
 * Auto-dismiss timers only start when a toast becomes active, never while
 * it sits in the queue.
 *
 * @example
 * ```ts
 * const { addToast } = useToast()
 * addToast('Saved!', 'success')
 * addToast('Something went wrong', 'error', 8000)
 * addToast('Stays until closed', 'warning', 0)
 * ```
 */
export function useToast(): UseToastReturn {
    /**
     * Add a new toast notification.
     *
     * If fewer than {@link MAX_VISIBLE} toasts are currently active the toast
     * is shown immediately; otherwise it is added to the queue and will appear
     * once an active slot becomes available.
     *
     * @param message  - Text to display inside the toast.
     * @param type     - Severity level; defaults to `"info"`.
     * @param duration - Auto-dismiss delay in ms; `0` disables auto-dismiss. Defaults to {@link DEFAULT_DURATION}.
     * @param action   - Optional link drawn inside the toast.
     */
    function addToast(
        message: string,
        type: ToastType = "info",
        duration: number = DEFAULT_DURATION,
        action?: ToastAction
    ) {
        const toast: Toast = { id: crypto.randomUUID(), message, type, duration, ...(action ? { action } : {}) };
        if (activeToasts.value.length < MAX_VISIBLE) {
            activeToasts.value.push(toast);
            scheduleRemoval(toast.id, duration);
        } else {
            queue.value.push(toast);
        }
    }

    return { activeToasts, addToast, removeToast, pauseToast, resumeToast };
}
