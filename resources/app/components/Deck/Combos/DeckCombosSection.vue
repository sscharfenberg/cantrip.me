<script setup lang="ts">
/**
 * DeckCombosSection
 *
 * The deck's combos as a collapsible below the deck statistics: those Commander Spellbook finds in
 * the deck, then those it is one card short of, each most popular first. They are asked for the
 * first time the section opens, so a deck list goes to Commander Spellbook only when someone wants
 * its combos, and again when the cards that play change (`listKey`): at once while the section is
 * open, a moment after the last change, else the next time it opens. The owner adds a missing card to the main deck from here, under the format's limits,
 * as Quick Add adds it; its combos then count as held. Commander Spellbook asks for credit and a
 * link back, which the section's foot gives.
 */
import { router, usePage } from "@inertiajs/vue3";
import { computed, onBeforeUnmount, reactive, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import { refusalMessageKey } from "@/utils/deckCardRefusal.ts";
import Accordion from "Components/UI/Accordion.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useDeckCombos } from "Composables/useDeckCombos.ts";
import { markRecentlyAdded } from "Composables/useRecentlyAdded.ts";
import { useToast } from "Composables/useToast.ts";
import type { DeckComboCard } from "Types/deckCombos.ts";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckComboEntry from "./DeckComboEntry.vue";

const props = defineProps<{
    deck: DeckMeta;
    /** Whether the viewer may add a missing card: the owner, on a deck that is not archived. */
    canAdd: boolean;
    /** The cards that play, as one string: a new value asks for the combos again. */
    listKey: string;
}>();

/** Combos one card short that show before the rest is asked for. */
const SHOWN = 10;

/** Quiet after the deck's last change before the combos are asked again, so a burst of edits asks once. */
const RELOAD_DELAY_MS = 1500;

/** Commander Spellbook, credited at the section's foot. */
const SPELLBOOK_URL = "https://commanderspellbook.com";

const { t } = useI18n();
const page = usePage();
const { addToast } = useToast();
const { held, missing, more, loaded, loading, failed, throttled, load, markInDeck } = useDeckCombos(
    () => props.deck.id
);

/** Whether the combos were asked for: never before the section first opens. */
const opened = ref(false);
const isOpen = ref(false);
/** The deck changed while the section was closed: the next opening asks again. */
const stale = ref(false);
const onToggle = (open: boolean): void => {
    isOpen.value = open;
    if (!open || (opened.value && !stale.value)) return;
    opened.value = true;
    stale.value = false;
    void load();
};

let reloadTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => props.listKey,
    () => {
        if (!opened.value) return;
        if (!isOpen.value) {
            stale.value = true;
            return;
        }
        clearTimeout(reloadTimer);
        reloadTimer = setTimeout(() => void load(), RELOAD_DELAY_MS);
    }
);
onBeforeUnmount(() => clearTimeout(reloadTimer));

const showAllMissing = ref(false);
const shownMissing = computed(() => (showAllMissing.value ? missing.value : missing.value.slice(0, SHOWN)));

/** Oracle ids of the cards being added right now. */
const adding = reactive(new Set<string>());

/**
 * Add a missing card to the main deck in the printing the section pictures it by, and reload what
 * the deck page derives from its cards. A refusal (copy limit, colour identity) says why.
 */
async function add(card: DeckComboCard): Promise<void> {
    const oracleId = card.oracle_id;
    if (oracleId === null || card.default_card_id === null || adding.has(oracleId)) return;
    adding.add(oracleId);
    try {
        const response = await fetch(`/api/decks/${props.deck.id}/cards`, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": page.props.csrfToken as string,
                Accept: "application/json"
            },
            body: JSON.stringify({ default_card_id: card.default_card_id, zone: "main" })
        });
        if (!response.ok) {
            addToast(
                t(response.status === 422 ? await refusalMessageKey(response) : "pages.deck.combos.add_failed"),
                "error"
            );
            return;
        }
        markInDeck(oracleId);
        addToast(t("pages.deck.combos.added", { name: card.name }), "success");
        router.reload({
            only: ["cards", "deck", "violations", "tokens", "hasUnclaimedCards"],
            onSuccess: () => markRecentlyAdded(oracleId)
        });
    } catch {
        addToast(t("pages.deck.combos.add_failed"), "error");
    } finally {
        adding.delete(oracleId);
    }
}
</script>

<template>
    <accordion class="deck-combos" @toggle="onToggle">
        <template #head>
            <span class="deck-combos__hdl"><icon name="spell" />{{ $t("pages.deck.combos.title") }}</span>
        </template>
        <template #body>
            <div class="deck-combos__body">
                <p v-if="failed" class="deck-combos__failed" role="alert">
                    <icon name="error" :size="1" />
                    {{ $t(throttled ? "pages.deck.combos.throttled" : "pages.deck.combos.failed") }}
                    <button type="button" class="btn-default" :disabled="loading" @click="load">
                        {{ $t("pages.deck.combos.retry") }}
                    </button>
                </p>
                <loading-spinner v-if="loading" :size="3" />
                <p v-if="loaded && !loading && held.length === 0 && missing.length === 0" class="deck-combos__empty">
                    {{ $t("pages.deck.combos.empty") }}
                </p>
                <section v-if="held.length" class="deck-combos__list">
                    <h3 class="deck-combos__list-hdl">{{ $t("pages.deck.combos.held", { count: held.length }) }}</h3>
                    <deck-combo-entry
                        v-for="combo in held"
                        :key="combo.id"
                        :combo="combo"
                        :can-add="canAdd"
                        :adding="adding"
                    />
                </section>
                <section v-if="missing.length" class="deck-combos__list">
                    <h3 class="deck-combos__list-hdl">
                        {{ $t("pages.deck.combos.one_away", { count: missing.length }) }}
                    </h3>
                    <deck-combo-entry
                        v-for="combo in shownMissing"
                        :key="combo.id"
                        :combo="combo"
                        :can-add="canAdd"
                        :adding="adding"
                        @add="add"
                    />
                    <button
                        v-if="!showAllMissing && missing.length > SHOWN"
                        type="button"
                        class="btn-default deck-combos__more"
                        @click="showAllMissing = true"
                    >
                        <icon name="chevron" />
                        {{ $t("pages.deck.combos.show_more", { count: missing.length - SHOWN }) }}
                    </button>
                </section>
                <p v-if="loaded && more" class="deck-combos__hint">{{ $t("pages.deck.combos.more_known") }}</p>
                <p class="deck-combos__hint">
                    <i18n-t keypath="pages.deck.combos.credit" scope="global">
                        <template #site>
                            <a :href="SPELLBOOK_URL" target="_blank" rel="noopener">Commander Spellbook</a>
                        </template>
                    </i18n-t>
                </p>
            </div>
        </template>
    </accordion>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.deck-combos {
    &__hdl {
        display: flex;
        align-items: center;

        gap: 0.5rem;
    }

    &__body {
        display: flex;
        flex-direction: column;

        gap: map.get(s.$components, "deck-combos", "list-gap");
    }

    &__failed {
        display: flex;
        align-items: center;
        flex-wrap: wrap;

        margin: 0;
        gap: 0.5ch 1ch;
    }

    &__empty {
        margin: 0;
    }

    &__list {
        display: flex;
        flex-direction: column;

        gap: map.get(s.$components, "deck-combos", "combo", "gap");
    }

    &__list-hdl {
        margin: 0;

        font-size: 1rem;
    }

    &__more {
        align-self: flex-start;
    }

    &__hint {
        margin: 0;

        color: map.get(c.$components, "deck-combos", "hint");

        font-size: 0.85rem;
    }
}
</style>
