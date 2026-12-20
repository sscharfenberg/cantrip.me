<script setup lang="ts">
/**
 * DeckCombosSection
 *
 * The deck's combos as a collapsible below the deck statistics and tokens, its head naming Commander Spellbook
 * as their source, and the credit and link back Commander Spellbook asks for heading its body. Two
 * tabs, each only while it has combos: those Commander Spellbook finds in the deck, and those it is
 * one card short of, each most popular first — ten of the latter at first, twenty more per click
 * on the button below them. Every combo arrives with the first answer, so showing more asks
 * nothing of Commander Spellbook. They are asked for the first time the section opens, so a deck list
 * goes to Commander Spellbook only when someone wants its combos, and again when the cards that
 * play change (`listKey`): a moment after the last change while the section is open, else the next
 * time it opens. The owner adds a missing card to the main deck from here, under the format's
 * limits, as Quick Add adds it; its combos then count as held.
 */
import { router, usePage } from "@inertiajs/vue3";
import { computed, nextTick, onBeforeUnmount, reactive, ref, useId, watch } from "vue";
import { useI18n } from "vue-i18n";
import { refusalMessageKey } from "@/utils/deckCardRefusal.ts";
import Accordion from "Components/UI/Accordion.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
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

/** Combos one card short shown at first, and how many more each click on "Load more" shows. */
const FIRST_SHOWN = 10;
const PAGE_SIZE = 20;

/** Quiet after the deck's last change before the combos are asked again, so a burst of edits asks once. */
const RELOAD_DELAY_MS = 1500;

/** Commander Spellbook, credited at the head of the section's body. */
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

type ComboTab = "held" | "missing";
/** The tab picked; while it has no combos, the first tab that has shows instead. */
const pickedTab = ref<ComboTab>("held");
const tabs = computed(() => [
    ...(held.value.length
        ? [{ key: "held" as const, label: t("pages.deck.combos.held", { count: held.value.length }) }]
        : []),
    ...(missing.value.length
        ? [{ key: "missing" as const, label: t("pages.deck.combos.one_away", { count: missing.value.length }) }]
        : [])
]);
const activeTab = computed<ComboTab | null>(
    () => tabs.value.find(tab => tab.key === pickedTab.value)?.key ?? tabs.value[0]?.key ?? null
);
const uid = useId();
const tabId = (tab: ComboTab): string => `${uid}-tab-${tab}`;
const panelId = `${uid}-panel`;

/** Arrow keys, Home and End move between the tabs, as the tablist pattern has it. */
async function onTabKeydown(event: KeyboardEvent): Promise<void> {
    if (event.altKey || event.ctrlKey || event.metaKey || activeTab.value === null) return;
    const keys = tabs.value.map(tab => tab.key);
    const index = keys.indexOf(activeTab.value);
    const target = {
        ArrowRight: keys[(index + 1) % keys.length],
        ArrowLeft: keys[(index - 1 + keys.length) % keys.length],
        Home: keys[0],
        End: keys[keys.length - 1]
    }[event.key];
    if (target === undefined) return;
    event.preventDefault();
    pickedTab.value = target;
    await nextTick();
    document.getElementById(tabId(target))?.focus();
}

const shownCount = ref(FIRST_SHOWN);
const shownMissing = computed(() => missing.value.slice(0, shownCount.value));
/** How many the next click shows: a page, or what is left. */
const nextCount = computed(() => Math.min(PAGE_SIZE, missing.value.length - shownCount.value));
const showMore = (): void => {
    shownCount.value += nextCount.value;
};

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
            <span class="deck-combos__hdl">
                <icon name="spell" />{{ $t("pages.deck.combos.title") }}
                <i18n-t keypath="pages.deck.combos.source" tag="span" class="deck-combos__source" scope="global">
                    <template #logo><icon name="commander-spellbook" :size="1" /></template>
                </i18n-t>
            </span>
        </template>
        <template #body>
            <div class="deck-combos__body">
                <p class="deck-combos__hint">
                    <i18n-t keypath="pages.deck.combos.credit" scope="global">
                        <template #site>
                            <labelled-link :href="SPELLBOOK_URL">Commander Spellbook</labelled-link>
                        </template>
                    </i18n-t>
                </p>
                <p v-if="loaded && more" class="deck-combos__hint">{{ $t("pages.deck.combos.more_known") }}</p>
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
                <div
                    v-if="tabs.length"
                    class="deck-combos__tabs"
                    role="tablist"
                    :aria-label="$t('pages.deck.combos.tabs')"
                >
                    <button
                        v-for="tab in tabs"
                        :id="tabId(tab.key)"
                        :key="tab.key"
                        type="button"
                        role="tab"
                        class="deck-combos__tab"
                        :class="{ active: tab.key === activeTab }"
                        :aria-selected="tab.key === activeTab"
                        :aria-controls="panelId"
                        :tabindex="tab.key === activeTab ? 0 : -1"
                        @click="pickedTab = tab.key"
                        @keydown="onTabKeydown"
                    >
                        {{ tab.label }}
                    </button>
                </div>
                <div
                    v-if="activeTab"
                    :id="panelId"
                    role="tabpanel"
                    :aria-labelledby="tabId(activeTab)"
                    class="deck-combos__list"
                >
                    <template v-if="activeTab === 'held'">
                        <deck-combo-entry
                            v-for="combo in held"
                            :key="combo.id"
                            :combo="combo"
                            :can-add="canAdd"
                            :adding="adding"
                        />
                    </template>
                    <template v-else>
                        <deck-combo-entry
                            v-for="combo in shownMissing"
                            :key="combo.id"
                            :combo="combo"
                            :can-add="canAdd"
                            :adding="adding"
                            @add="add"
                        />
                        <button
                            v-if="nextCount > 0"
                            type="button"
                            class="btn-default deck-combos__more"
                            @click="showMore"
                        >
                            <icon name="add" :size="1" />
                            {{ $t("pages.deck.combos.load_more", { count: nextCount }) }}
                        </button>
                    </template>
                </div>
            </div>
        </template>
    </accordion>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/timings" as ti;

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

    // Styled like the banned & restricted page's format tabs.
    &__tabs {
        display: flex;
        flex-wrap: wrap;

        gap: map.get(s.$components, "deck-combos", "tabs", "gap");
    }

    &__tab {
        padding: map.get(s.$components, "deck-combos", "tab", "padding");
        border: 0;

        background-color: map.get(c.$components, "deck-combos", "tab", "background");
        color: map.get(c.$components, "deck-combos", "tab", "surface");
        border-radius: map.get(s.$components, "deck-combos", "tab", "radius");

        font: inherit;

        cursor: pointer;

        transition:
            background-color map.get(ti.$timings, "fast") linear,
            color map.get(ti.$timings, "fast") linear;

        &:hover {
            background-color: map.get(c.$components, "deck-combos", "tab", "background-hover");
            color: map.get(c.$components, "deck-combos", "tab", "surface-hover");
        }

        &.active {
            background-color: map.get(c.$components, "deck-combos", "tab", "background-active");
            color: map.get(c.$components, "deck-combos", "tab", "surface-active");
        }

        &:focus-visible {
            outline: 2px solid currentcolor;
            outline-offset: 2px;
        }
    }

    &__source {
        display: inline-flex;
        align-items: center;

        gap: 0.5ch;

        font-size: 0.85em;
        font-weight: normal;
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
