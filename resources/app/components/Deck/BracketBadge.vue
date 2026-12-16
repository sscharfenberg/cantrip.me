<script setup lang="ts">
/******************************************************************************
 * Deck-header badge naming the deck's Commander Bracket, doubling as the
 * owner's picker for it — the same popover the collection-mode badge uses.
 *
 * The menu lists the five brackets and "No bracket", says what the deck's
 * cards suggest (`suggestion`, the edit form's hint) and links to
 * /help/brackets, which explains how the brackets differ.
 *
 * Read-only for everyone else: a plain badge, shown only while a bracket is
 * set. A disabled button would swallow the tooltip (see `RulebreakerBadge`).
 *****************************************************************************/
import { Link, router } from "@inertiajs/vue3";
import { computed, ref, useId } from "vue";
import { useI18n } from "vue-i18n";
import Badge from "Components/UI/Badge.vue";
import Icon from "Components/UI/Icon.vue";
import type { BracketSuggestion } from "Types/deckPage.ts";

const props = defineProps<{
    /** Deck UUID — used in the PATCH endpoint. */
    deckId: string;
    /** The deck's bracket, 1 to 5, or null when none is set. */
    bracket: number | null;
    /** Whether the viewer may change it: the owner, on a deck that is not archived. */
    canEdit: boolean;
    /** The lowest bracket the deck's cards allow, or null when they suggest none. */
    suggestion: BracketSuggestion | null;
}>();

const BRACKETS = [1, 2, 3, 4, 5] as const;

const { t } = useI18n();
const popoverId = useId();
const reference = ref("--" + popoverId);
/** True while a PATCH is in flight — prevents a double-submit. */
const processing = ref(false);
/** Server-side rejection, surfaced in the popover rather than swallowed. */
const error = ref<string | null>(null);

const tooltip = computed(() =>
    props.bracket === null
        ? t("form.fields.deck_bracket_unset")
        : `${t("pages.deck.bracket")} ${props.bracket}: ${t(`enums.bracket.${props.bracket}`)}`
);

/** The edit form's hint, in the same words. */
const hint = computed(() => {
    const suggestion = props.suggestion;
    if (suggestion === null) return "";
    switch (suggestion.reason) {
        case "mld":
            return t("form.fields.deck_bracket_suggested_mld", { minimum: suggestion.minimum });
        case "fast_mana":
            return t("form.fields.deck_bracket_suggested_fast_mana", {
                minimum: suggestion.minimum,
                count: suggestion.fast_mana
            });
        default:
            return t("form.fields.deck_bracket_suggested_gc", {
                minimum: suggestion.minimum,
                count: suggestion.game_changers
            });
    }
});

function closePopover(): void {
    const el = document.getElementById(popoverId);
    if (el !== null) el.hidePopover();
}

function onSelect(target: number | null): void {
    if (target === props.bracket || processing.value) {
        closePopover();
        return;
    }

    processing.value = true;
    router.patch(
        `/decks/${props.deckId}/bracket`,
        { bracket: target },
        {
            preserveScroll: true,
            // Closed on success only: the error paragraph lives inside the
            // popover, so closing first would hide the only place it shows.
            onError: errors => {
                error.value = errors.bracket ?? t("pages.deck.bracket_picker.error");
            },
            onSuccess: () => {
                error.value = null;
                closePopover();
            },
            onFinish: () => {
                processing.value = false;
            }
        }
    );
}
</script>

<template>
    <div class="bracket-badge">
        <button
            v-if="canEdit"
            :popovertarget="popoverId"
            class="badge info bracket-badge__trigger"
            v-tooltip="tooltip"
            :disabled="processing"
        >
            <icon name="swords" :size="1" />{{ bracket ?? "–" }}
        </button>
        <badge v-else v-tooltip="tooltip"><icon name="swords" :size="1" />{{ bracket ?? "–" }}</badge>

        <dialog v-if="canEdit" :id="popoverId" popover class="popover-content bracket-badge__menu">
            <p v-if="hint !== ''" class="bracket-badge__hint">{{ hint }}</p>
            <p v-if="error !== null" class="bracket-badge__error">{{ error }}</p>
            <ul class="popover-list">
                <li v-for="n in BRACKETS" :key="n">
                    <button
                        type="button"
                        class="popover-list-item"
                        :class="{ 'popover-list-item--selected': n === bracket }"
                        :disabled="processing"
                        @click.prevent="onSelect(n)"
                    >
                        <icon name="swords" :size="1" />
                        {{ $t(`form.fields.deck_bracket_${n}`) }}
                    </button>
                </li>
                <li>
                    <button
                        type="button"
                        class="popover-list-item"
                        :class="{ 'popover-list-item--selected': bracket === null }"
                        :disabled="processing"
                        @click.prevent="onSelect(null)"
                    >
                        <icon name="clear" :size="1" />
                        {{ $t("form.fields.deck_bracket_unset") }}
                    </button>
                </li>
                <li>
                    <Link href="/help/brackets" class="popover-list-item" @click="closePopover">
                        <icon name="question" :size="1" />
                        {{ $t("pages.help.brackets.link_form") }}
                    </Link>
                </li>
            </ul>
        </dialog>
    </div>
</template>

<style scoped lang="scss">
.bracket-badge {
    /* A flex container, so the trigger stretches to the badge row's height like every other badge. */
    display: inline-flex;

    &__trigger {
        cursor: pointer;
        anchor-name: v-bind(reference);
    }

    &__menu {
        /* A paragraph above the list: stack them, as `RulebreakerBadge` does. */
        flex-direction: column;

        max-width: min(90dvw, 26rem);

        position-anchor: v-bind(reference);
    }

    &__hint,
    &__error {
        max-width: 22rem;
        padding: 0 0.5rem;
        margin: 0 0 0.5rem;

        font-size: 0.8rem;
    }

    &__error {
        color: var(--color-error-text, currentcolor);
    }
}
</style>
