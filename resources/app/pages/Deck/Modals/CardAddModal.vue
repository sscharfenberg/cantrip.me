<script setup lang="ts">
import { router, usePage } from "@inertiajs/vue3";
import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from "vue";
import { useI18n } from "vue-i18n";
import { refusalMessageKey } from "@/utils/deckCardRefusal.ts";
import SearchSyntax from "Components/Card/SearchSyntax.vue";
import SearchTokensField from "Components/Card/SearchTokens/SearchTokensField.vue";
import FormGroup from "Components/Form/FormGroup.vue";
import Switch from "Components/Form/Switch.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import { useDeckSearch } from "Composables/useDeckSearch.ts";
import { useToast } from "Composables/useToast.ts";
import type { DeckMeta, DeckSearchResult } from "Types/deckPage.ts";
import CardAddModalResults from "./CardAddModalResults.vue";
const props = defineProps<{
    /** Deck metadata — scopes card search by format and color identity, and carries the zone counts. */
    deck: DeckMeta;
}>();
/** @emits close — Fired when the modal finishes its close animation. */
const emit = defineEmits<{ close: [] }>();
/** Deck-scoped card search state and actions (printings endpoint). */
const { query, results, processing, searchPrintings, reset } = useDeckSearch(props.deck.id);
/** When true, the printings endpoint is called with `include_non_legal=1`. */
const includeNonLegal = ref(false);
/**
 * When true, the printings endpoint is called with `only_available=1` and
 * results are narrowed to printings this deck has a free copy of. Defaults
 * to off — a search that silently hid most of Magic would be a surprise.
 */
const onlyAvailable = ref(false);
/**
 * When true, a picked card goes straight to the maybeboard instead of the
 * main deck (or the zone picker): candidates collected while browsing.
 */
const toMaybeboard = ref(false);
const page = usePage();
const { t } = useI18n();
const { addToast } = useToast();
/**
 * Whether to offer the availability filter at all. The whole notion of
 * "available" comes from collection integration, so with the master switch
 * off the toggle would promise a filter the backend refuses to apply.
 */
const collectionIntegrationEnabled = computed<boolean>(
    () =>
        (page.props.auth as { user?: { collection_integration_enabled?: boolean } } | undefined)?.user
            ?.collection_integration_enabled === true
);
/** True while a card-add POST is in flight. */
const adding = ref(false);
/** Inline feedback shown after a successful add. */
const feedback = ref<{ name: string; zone: string } | null>(null);
/** Timer for auto-clearing the feedback message. */
let feedbackTimer: ReturnType<typeof setTimeout> | null = null;
/**
 * Whether the format has a sideboard at all (Commander-likes have none). Its
 * size is not checked, and neither is the main deck's: both always take
 * another card, even past the format's maximum — building big and cutting down
 * is allowed, and the legality panel reports an oversized zone.
 */
const hasSideboard = computed(() => props.deck.max_sideboard_size > 0);
/**
 * Add a card to the deck via the API.
 * Clears results and shows inline feedback on success.
 */
async function addCard(result: DeckSearchResult, zone: string): Promise<void> {
    if (!result.printing || adding.value) return;
    adding.value = true;
    feedback.value = null;
    try {
        const response = await fetch(`/api/decks/${props.deck.id}/cards`, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": page.props.csrfToken as string,
                Accept: "application/json"
            },
            body: JSON.stringify({
                default_card_id: result.printing.id,
                zone
            })
        });
        if (response.ok) {
            results.value = [];
            if (feedbackTimer) clearTimeout(feedbackTimer);
            feedback.value = { name: result.name, zone };
            feedbackTimer = setTimeout(() => {
                feedback.value = null;
            }, 5000);
            // Refocus the search input and pre-select its contents so the
            // user can immediately type a new query — typing replaces the
            // current text in one motion.
            void nextTick(() => {
                searchInput.value?.focus();
                searchInput.value?.select();
            });
            router.reload({ only: ["cards", "deck", "violations", "tokens", "hasUnclaimedCards"] });
        } else if (response.status === 422) {
            addToast(t(await refusalMessageKey(response)), "error");
        }
    } finally {
        adding.value = false;
    }
}
/** Debounce timer for auto-search on input changes. */
let debounceTimer: ReturnType<typeof setTimeout> | null = null;
/** Template ref for focusing the search input on mount. */
const searchInput = useTemplateRef<HTMLInputElement>("searchInput");
/**
 * Fire the search immediately, cancelling any pending debounce.
 * Used by the form submit handler and the non-legal toggle.
 */
const runSearch = () => {
    if (debounceTimer) {
        clearTimeout(debounceTimer);
        debounceTimer = null;
    }
    if (feedbackTimer) clearTimeout(feedbackTimer);
    feedback.value = null;
    searchPrintings(query.value, {
        includeNonLegal: includeNonLegal.value,
        onlyAvailable: onlyAvailable.value
    });
};
/** Debounce input changes — wait 750ms after the last keystroke before searching. */
watch(query, () => {
    if (debounceTimer) clearTimeout(debounceTimer);
    debounceTimer = setTimeout(runSearch, 750);
});
/** Re-run the search when the user toggles the non-legal switch. */
const onIncludeNonLegalChange = (checked: boolean) => {
    includeNonLegal.value = checked;
    runSearch();
};
/** Re-run the search when the user toggles the availability filter. */
const onOnlyAvailableChange = (checked: boolean) => {
    onlyAvailable.value = checked;
    runSearch();
};
/** Close the modal and clear search state so reopening starts fresh. */
const onClose = () => {
    if (feedbackTimer) clearTimeout(feedbackTimer);
    reset();
    emit("close");
};
onMounted(() => searchInput.value?.focus());
</script>

<template>
    <modal @close="onClose">
        <template #header>
            {{ $t("pages.deck.add.title") }}
        </template>
        <form class="form" @submit.prevent="runSearch">
            <form-group
                :label="$t('pages.deck.add.search_label')"
                :validating="processing"
                addon-icon="search"
                for-id="card_add_query"
            >
                <search-tokens-field>
                    <input
                        ref="searchInput"
                        v-model="query"
                        type="text"
                        name="card_add_query"
                        id="card_add_query"
                        class="form-input"
                        autocomplete="off"
                    />
                </search-tokens-field>
            </form-group>
            <form-group for-id="card_add_include_non_legal" :label="$t('pages.deck.add.include_non_legal')">
                <template #addon>
                    <Switch
                        ref-id="card_add_include_non_legal"
                        :label="$t('pages.deck.add.include_non_legal')"
                        :checked-initially="includeNonLegal"
                        @change="onIncludeNonLegalChange"
                    />
                </template>
            </form-group>
            <form-group
                v-if="collectionIntegrationEnabled"
                for-id="card_add_only_available"
                :label="$t('pages.deck.add.only_available')"
            >
                <template #addon>
                    <Switch
                        ref-id="card_add_only_available"
                        :label="$t('pages.deck.add.only_available')"
                        :checked-initially="onlyAvailable"
                        @change="onOnlyAvailableChange"
                    />
                </template>
            </form-group>
            <form-group for-id="card_add_to_maybeboard" :label="$t('pages.deck.add.to_maybeboard')">
                <template #addon>
                    <Switch
                        ref-id="card_add_to_maybeboard"
                        :label="$t('pages.deck.add.to_maybeboard')"
                        :checked-initially="toMaybeboard"
                        @change="(checked: boolean) => (toMaybeboard = checked)"
                    />
                </template>
            </form-group>
            <form-group>
                <button type="submit" class="btn-primary" :disabled="processing">
                    <icon name="search" />
                    {{ $t("pages.deck.add.submit") }}
                    <loading-spinner v-if="processing" :size="2" />
                </button>
            </form-group>
            <search-syntax v-if="!results.length && !processing && !feedback" />
            <card-add-modal-results
                v-if="results.length"
                :results="results"
                :has-sideboard="hasSideboard"
                :to-maybeboard="toMaybeboard"
                :adding="adding"
                @add="addCard"
            />
            <paragraph v-else-if="feedback && !processing">
                {{ $t("pages.deck.add.added", { name: feedback.name, zone: $t(`enums.zone.${feedback.zone}`) }) }}
            </paragraph>
            <paragraph v-else-if="query.length >= 2 && !processing && !feedback">
                {{ $t("pages.deck.add.no_results") }}
            </paragraph>
        </form>
    </modal>
</template>
