<script setup lang="ts">
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import { combineCI } from "@/utils/colorIdentity.ts";
import { collectUnavailableCards } from "@/utils/unavailableCards.ts";
import DeckCombosSection from "Components/Deck/Combos/DeckCombosSection.vue";
import DeckStatsSection from "Components/Deck/DeckStats/DeckStatsSection.vue";
import DeckHistorySection from "Components/Deck/History/DeckHistorySection.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import { provideDeckHighlight } from "Composables/useDeckHighlight.ts";
import { useDeckSort } from "Composables/useDeckSort.ts";
import { useDeckView } from "Composables/useDeckView.ts";
import type { DeckAlert } from "Types/deckAlerts.ts";
import type {
    DeckCardRow,
    DeckCategoryRow,
    DeckCommander,
    DeckCompanion,
    DeckMeta,
    DeckRulebreaker,
    DeckToken,
    DeckViolation
} from "Types/deckPage.ts";
import CardViewImage from "./Cards/CardViewImage.vue";
import CardViewText from "./Cards/CardViewText.vue";
import DeckHeader from "./DeckHeader.vue";
import DeckTokensPanel from "./DeckTokensPanel.vue";
import DeckNavigation from "./Navigation/DeckNavigation.vue";
const props = defineProps<{
    /**
     * True when the request user owns the deck. Drives the read-only
     * "viewer mode" for non-owners on public decks: action menus, drag
     * handles, the add-card nav and the quick-add sidebar are all hidden.
     */
    isOwner: boolean;
    /** Deck metadata (name, format, state, colors, etc.). */
    deck: DeckMeta;
    /** Commanders / command zone cards with full oracle + printing data. */
    commanders: DeckCommander[];
    /** Currently-set companion card, or null. */
    companion: DeckCompanion | null;
    /** The ten companion roster, shaped for the picker modal. */
    companionRoster: DeckCompanion[];
    /** All cards in the deck with full oracle + printing data. */
    cards: DeckCardRow[];
    /** User-defined categories for this deck. */
    categories: DeckCategoryRow[];
    /** Maximum length for a category name. */
    categoryNameMax: number;
    /** Legality violations computed on the server — drives the legality panel. */
    violations: DeckViolation[];
    /** What the nightly card update changed under the deck — owner-only, empty for everyone else. */
    alerts: DeckAlert[];
    /**
     * Effective collection-integration mode for this user/deck. Mode A is
     * also returned to non-owners so the deck view stays silent for them.
     * Mode C is the only mode that surfaces per-card status badges.
     */
    collectionMode: "A" | "B" | "C";
    /** Badge presentation mode — kept distinct from `collectionMode` for future divergence. */
    collectionBadgeMode: "A" | "B" | "C";
    /** Rulebreaker state for the header badge, null when the deck has none. */
    rulebreaker: DeckRulebreaker | null;
    /**
     * Owner-only context for the collection-mode badge popover. Null for
     * non-owners — the badge is gated on `isOwner`.
     */
    collectionModeContext: {
        master_switch_enabled: boolean;
    } | null;
    /** Owner-only flag — true when at least one deck slot is uncovered. Drives the "Unclaimed cards" menu entry. */
    hasUnclaimedCards: boolean;
    /**
     * Owner's containers — drives the "Add all cards to collection" modal
     * inside `DeckActionsMenu`. Empty array for non-owners.
     */
    containers: { id: string; name: string; type: string; is_deckbox: boolean }[];
    /**
     * Tokens (and other `all_parts` printing edges) created by cards inDeckSta
     * this deck — already deduped on the related printing id and
     * sorted alphabetically server-side.
     */
    tokens: DeckToken[];
}>();
const { setBreadcrumbs } = useBreadcrumbs();
// Non-owners reach a deck via a public link and have no business
// landing on the owner's /decks or /decks/archived pages — those are
// gated to the request user. Drop the parent crumbs to a plain label
// (still rendered, no navigation) for visitors.
setBreadcrumbs([
    props.isOwner
        ? { labelKey: "pages.decks.link", href: "/decks", icon: "deck" }
        : { labelKey: "pages.decks.link", icon: "deck" },
    ...(props.deck.state === "archived" && props.isOwner
        ? [{ labelKey: "pages.decks.archived_link", href: "/decks/archived", icon: "archived" }]
        : []),
    { label: props.deck.name }
]);
/** Effective deck view mode — localStorage override for this deck, or the user's default. */
const { viewMode } = useDeckView(props.deck.id);
/** Effective deck sort mode — localStorage override for this deck, or the user's default. */
const { sortMode } = useDeckSort(props.deck.id);
/** Combined commander color identity — shared by navigation and both card views. */
const commanderColorIdentity = computed(() => combineCI(props.commanders.map(c => c.color_identity)));
/**
 * True when the deck is archived. Archived decks are read-only by design:
 * card-edit affordances, the add-card nav and the bulk collection actions
 * collapse to a non-owner view. The deck actions menu still surfaces a
 * limited set of entries (restore, delete, QR, CSV) — see DeckActionsMenu.
 */
const isArchived = computed(() => props.deck.state === "archived");
/**
 * The deck's shopping list. Derived here rather than in the menu because this
 * is the only component holding all three sources — mainboard rows, the
 * command zone and the companion.
 */
const unavailableCards = computed(() => collectUnavailableCards(props.cards, props.commanders, props.companion));
/**
 * Effective owner-edit flag — false for non-owners *and* for archived
 * decks. Components that gate every editing affordance on `isOwner`
 * (DeckNavigation, both card views) receive this; DeckHeader still gets
 * the raw `isOwner` plus `isArchived` so its actions menu can render the
 * archive-specific entries.
 */
const canEdit = computed(() => props.isOwner && !isArchived.value);
/** The cards that play — command zone, main deck, companion — as the combo section's reload key. */
const comboListKey = computed(() =>
    [
        ...props.commanders.map(card => `c:${card.oracle_card_id}`),
        ...props.cards.filter(card => card.zone === "main").map(card => card.oracle_card_id),
        ...(props.companion ? [props.companion.oracle_card_id] : [])
    ]
        .sort()
        .join(",")
);
/**
 * Provide the deck highlight api once at the page root. Stats panels
 * (manacurve, categories, colored pips, mana sources) and card views
 * (text / image) inject it via `useDeckHighlight()`. Each axis (mana
 * value, category, color production — the donut's color or a picked
 * spell's sources — and color consumption) is independent; a card
 * highlights only when it satisfies every active axis.
 *
 * The cards getter feeds the production-axis matcher's fetchland
 * resolver — without it, fetchlands wouldn't highlight when the user
 * clicks an inner-ring (production) segment because Scryfall reports
 * `produced_mana = null` for them.
 */
const { hasHighlight, clear: clearHighlight } = provideDeckHighlight(() => props.cards);
/**
 * Lookup `default_card_id → card name` covering everything in the deck
 * (commanders + companion + the 99). Powers the `DeckTokensPanel`
 * tooltip without requiring the panel to know about the deck shape.
 */
const cardNameByDefaultCardId = computed<Record<string, string>>(() => {
    const map: Record<string, string> = {};
    for (const card of props.cards) {
        if (card.default_card.id) map[card.default_card.id] = card.name;
    }
    for (const cmd of props.commanders) {
        if (cmd.default_card.id) map[cmd.default_card.id] = cmd.name;
    }
    if (props.companion?.default_card.id) {
        map[props.companion.default_card.id] = props.companion.name;
    }
    return map;
});
</script>

<template>
    <Head
        ><title>{{ $t("pages.deck.title", { name: deck.name }) }}</title></Head
    >
    <deck-header
        :deck="deck"
        :is-owner="isOwner"
        :is-archived="isArchived"
        :has-commanders="commanders.length > 0"
        :commanders="commanders"
        :companion="companion"
        :cards="cards"
        :categories="categories"
        :category-name-max="categoryNameMax"
        :violations="violations"
        :hero-art-crop="deck.hero_card?.art_crop ?? null"
        :rulebreaker="rulebreaker"
        :collection-mode="collectionMode"
        :collection-badge-mode="collectionBadgeMode"
        :collection-mode-context="collectionModeContext"
        :has-unclaimed-cards="hasUnclaimedCards"
        :unavailable-cards="unavailableCards"
        :containers="containers"
        :alerts="alerts"
    />
    <deck-navigation
        :deck="deck"
        :is-owner="canEdit"
        :cards="cards"
        :companion="companion"
        :companion-roster="companionRoster"
        :commander-color-identity="commanderColorIdentity"
    />
    <div v-if="hasHighlight" class="selections">
        <button type="button" class="btn-default" @click="clearHighlight">
            <icon name="close" />
            {{ $t("pages.deck.clear_selection") }}
        </button>
    </div>
    <card-view-text
        v-if="viewMode === 'text'"
        :deck="deck"
        :is-owner="canEdit"
        :commanders="commanders"
        :companion="companion"
        :cards="cards"
        :categories="categories"
        :sort-mode="sortMode"
        :category-name-max="categoryNameMax"
        :max-copies="deck.max_copies"
        :is-singleton="deck.is_singleton"
        :collection-mode="collectionMode"
    />
    <card-view-image
        v-if="viewMode === 'cards'"
        :deck="deck"
        :is-owner="canEdit"
        :commanders="commanders"
        :companion="companion"
        :cards="cards"
        :categories="categories"
        :sort-mode="sortMode"
        :category-name-max="categoryNameMax"
        :max-copies="deck.max_copies"
        :is-singleton="deck.is_singleton"
        :collection-mode="collectionMode"
    />
    <div
        v-if="isOwner || tokens.length || cards.length || commanders.length || companion || categories.length"
        class="deck-stats"
    >
        <deck-tokens-panel
            v-if="tokens.length"
            :tokens="tokens"
            :card-name-by-default-card-id="cardNameByDefaultCardId"
        />
        <deck-stats-section
            v-if="cards.length || commanders.length || companion || categories.length"
            :cards="cards"
            :commanders="commanders"
            :companion="companion"
            :categories="categories"
            :deck="deck"
        />
        <!-- Combos are anyone's who sees the deck; asked of Commander Spellbook when the section opens. -->
        <deck-combos-section
            v-if="cards.length || commanders.length || companion"
            :deck="deck"
            :can-add="canEdit"
            :list-key="comboListKey"
        />
        <!-- The history is the owner's alone, archived deck or not. -->
        <deck-history-section v-if="isOwner" :deck="deck" />
    </div>
</template>

<style lang="scss" scoped>
.deck-stats {
    display: flex;
    flex-direction: column;

    margin: 1lh 0;
    gap: 1lh;
}

.selections {
    margin: 0 0 1lh;
}
</style>
