<script setup lang="ts">
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import { edhrecDeckUrl } from "@/utils/edhrec.ts";
import type { UnavailableCard } from "@/utils/unavailableCards.ts";
import ColorIdentity from "Components/Card/ColorIdentity.vue";
import DeckAlertsBox from "Components/Deck/Alerts/DeckAlertsBox.vue";
import BracketBadge from "Components/Deck/BracketBadge.vue";
import CollectionModeBadge from "Components/Deck/CollectionModeBadge.vue";
import DeckCardCount from "Components/Deck/DeckCardCount.vue";
import DeckState from "Components/Deck/DeckState.vue";
import RulebreakerBadge from "Components/Deck/RulebreakerBadge.vue";
import Badge from "Components/UI/Badge.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import VisibilityBadge from "Components/UI/VisibilityBadge.vue";
import { useDeckAlerts } from "Composables/useDeckAlerts.ts";
import { useFormatting } from "Composables/useFormatting.ts";
import type { DeckAlert } from "Types/deckAlerts.ts";
import type {
    DeckCardRow,
    DeckCategoryRow,
    DeckCommander,
    DeckCompanion,
    DeckMeta,
    DeckRulebreaker,
    DeckViolation
} from "Types/deckPage.ts";
import DeckActionsMenu from "./Actions/DeckActionsMenu.vue";
import type { DeckActionsContainer, DeckActionsTarget } from "./Actions/DeckActionsMenu.vue";
import DeckLegalityPanel from "./DeckLegalityPanel.vue";

/** Owner-only context that gates the collection-mode badge. */
interface CollectionModeContext {
    /** User-level master switch. Off ⇒ badge is hidden entirely. */
    master_switch_enabled: boolean;
}

const props = defineProps<{
    /** Deck metadata (name, format, state, colors, etc.). */
    deck: DeckMeta;
    /** True when the request user owns the deck — gates the actions menu. */
    isOwner: boolean;
    /**
     * Rulebreaker state, or null when the deck is not led by one. Shown to
     * everyone, not just the owner: the relaxation changes what is legal in the
     * deck, so a visitor reading the list needs it too. Only the picker inside
     * is owner-gated.
     */
    rulebreaker: DeckRulebreaker | null;
    /**
     * True when the deck is archived — collapses the actions menu to a
     * read-only set (QR / CSV / restore / delete).
     */
    isArchived: boolean;
    /** hasCommanders **/
    hasCommanders: boolean;
    /** The command zone — the legality panel names a commander a violation points at. */
    commanders?: DeckCommander[];
    /** Currently-set companion card, or null — forwarded to the actions menu. */
    companion: DeckCompanion | null;
    /** All cards in the deck. */
    cards: DeckCardRow[];
    /** User-defined categories for this deck. */
    categories: DeckCategoryRow[];
    /** Maximum length for a category name. */
    categoryNameMax: number;
    /** Legality violations for this deck — the panel only renders when non-empty. */
    violations: DeckViolation[];
    /** URL of the deck's hero art crop, used as the section background. */
    heroArtCrop: string | null;
    /** Effective collection-integration mode — drives "Set to finished" routing. */
    collectionMode: "A" | "B" | "C";
    /** Badge presentation mode — kept distinct in the prop API for future divergence. */
    collectionBadgeMode: "A" | "B" | "C";
    /**
     * Owner-only context for the collection-mode badge popover. Null for
     * non-owners (the badge is gated on `isOwner`).
     */
    collectionModeContext: CollectionModeContext | null;
    /** Owner-only flag — true when at least one deck slot is uncovered. */
    hasUnclaimedCards: boolean;
    /** Cards the collection cannot fully cover — gates and fills the shopping list. */
    unavailableCards: UnavailableCard[];
    /**
     * Owner-only container list for the "Add all cards to collection"
     * modal — empty for non-owners.
     */
    containers: DeckActionsContainer[];
    /** What the nightly card update changed under this deck — owner-only, empty for everyone else. */
    alerts?: DeckAlert[];
}>();
const deckAlerts = useDeckAlerts(() => [
    { deck: { id: props.deck.id, name: props.deck.name }, alerts: props.alerts ?? [] }
]);
/**
 * The bracket the cards suggest now, beside a Game Changer change, when it is above the bracket
 * the deck is set to — null otherwise. Never one below: a bracket set higher than the cards need
 * is the owner's choice. The suggestion is owner-only, as the alerts are.
 */
const bracketToReview = computed<number | null>(() => {
    const alerts = deckAlerts.groups.value[0]?.alerts ?? [];
    const suggested = props.deck.suggested_bracket?.minimum ?? null;
    const gameChangersMoved = alerts.some(
        alert => alert.kind === "game_changer" || alert.kind === "no_longer_game_changer"
    );
    return gameChangersMoved && suggested !== null && props.deck.bracket !== null && suggested > props.deck.bracket
        ? suggested
        : null;
});
/**
 * Whether the state badge spells out what the per-card badges of this
 * state mean. Owner-only, and only while the collection master switch
 * is on — with it off no per-card badge renders at all, so the legend
 * would describe icons that aren't there.
 */
const explainState = computed<boolean>(
    () => props.isOwner && props.collectionModeContext?.master_switch_enabled === true
);
/**
 * Whether to offer the collection-mode picker. Owner-only and gated on
 * the master switch as ever, and additionally hidden while the deck is
 * planned: a planned deck ignores its tracking mode entirely and shows
 * availability instead, so offering a choice that changes nothing on
 * the page would only mislead. The stored mode is untouched and the
 * picker comes back when the deck is set to finished.
 */
const showCollectionModeBadge = computed<boolean>(() => explainState.value && props.deck.state !== "planned");
/**
 * Whether the owner may pick the bracket from its badge: a format with
 * brackets, on a deck that is not archived. The badge then shows even
 * while no bracket is set, so that one can be picked.
 */
const canEditBracket = computed<boolean>(() => props.isOwner && !props.isArchived && props.deck.uses_game_changer_list);
/** Everyone else sees the bracket of a commander deck that names one. */
const showBracket = computed<boolean>(
    () => canEditBracket.value || (props.hasCommanders && props.deck.bracket !== null)
);
const heroBackgroundStyle = computed<Record<string, string> | undefined>(() =>
    props.heroArtCrop ? { "--hero-art-crop": `url('${props.heroArtCrop}')` } : undefined
);
/** Adapt DeckMeta + companion into the lean shape DeckActionsMenu expects. */
const deckActionsTarget = computed<DeckActionsTarget>(() => ({
    id: props.deck.id,
    name: props.deck.name,
    state: props.deck.state,
    visibility: props.deck.visibility,
    card_count: props.deck.card_count,
    has_companion: props.companion !== null,
    has_description: props.deck.description !== null && props.deck.description !== "",
    has_image: props.deck.hero_card !== null
}));
/** The command zone's page on EDHREC — the commander's, or the pair's; null for a deck EDHREC does not describe. */
const edhrecUrl = computed(() =>
    edhrecDeckUrl(
        props.deck.format,
        (props.commanders ?? []).map(commander => commander.name)
    )
);
const { t } = useI18n();
const { formatPrice } = useFormatting();
</script>

<template>
    <section class="deck-meta" :class="{ 'deck-meta--has-hero': heroArtCrop }">
        <div v-if="heroArtCrop" class="deck-meta__hero" :style="heroBackgroundStyle" />
        <header class="deck-meta__name">
            {{ deck.name.toUpperCase() }}
            <deck-actions-menu
                :deck="deckActionsTarget"
                :is-owner="isOwner"
                :is-archived="isArchived"
                :cards="cards"
                :categories="categories"
                :category-name-max="categoryNameMax"
                :collection-mode="collectionMode"
                :has-unclaimed-cards="hasUnclaimedCards"
                :unavailable-cards="unavailableCards"
                :containers="isOwner ? containers : undefined"
                :edhrec-url="edhrecUrl"
                status-in-badges
            />
        </header>
        <div class="deck-meta__badges">
            <badge v-if="deck.colors"><color-identity :color-identity="deck.colors" /></badge>
            <badge type="info" v-tooltip="`${t('pages.deck.format')}: ${t('enums.card_formats.' + deck.format)}`"
                ><icon name="spell" :size="1" />{{ $t(`enums.card_formats.${deck.format}`) }}</badge
            >
            <bracket-badge
                v-if="showBracket"
                :deck-id="deck.id"
                :bracket="deck.bracket"
                :can-edit="canEditBracket"
                :suggestion="deck.suggested_bracket"
            />
            <deck-state :state="deck.state" :explain="explainState" :deck-id="isOwner ? deck.id : undefined" />
            <deck-card-count :count="deck.card_count" />
            <badge type="info" v-tooltip="$t('pages.deck.total_worth')">
                <icon name="money" :size="1" />{{ formatPrice(deck.total_worth) }}
            </badge>
            <rulebreaker-badge
                v-if="rulebreaker !== null"
                :deck-id="deck.id"
                :rulebreaker="rulebreaker"
                :can-edit="isOwner"
            />
            <collection-mode-badge v-if="showCollectionModeBadge" :deck-id="deck.id" :mode="collectionBadgeMode" />
            <visibility-badge
                :visibility="deck.visibility"
                :endpoint="isOwner && !isArchived ? `/decks/${deck.id}/visibility` : undefined"
            />
        </div>
        <paragraph v-if="deck.description">{{ deck.description }}</paragraph>
        <deck-legality-panel
            v-if="violations.length > 0"
            :violations="violations"
            :cards="cards"
            :commanders="commanders"
            :companion="companion"
        />
        <deck-alerts-box
            :groups="deckAlerts.groups.value"
            :busy="deckAlerts.busy.value"
            @dismiss="deckAlerts.dismiss"
            @dismiss-all="deckAlerts.dismissAll(deck.id)"
        >
            <template v-if="bracketToReview !== null" #after>
                <p class="deck-alerts-bracket">
                    {{ $t("pages.deck_alerts.bracket", { bracket: deck.bracket, suggested: bracketToReview }) }}
                </p>
            </template>
        </deck-alerts-box>
    </section>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

:deep(.badge):not(.warning),
:deep(.visibility-badge) {
    padding: 0.2rem 0.5rem;
}

:deep(.badge):not(.warning) {
    background-color: map.get(c.$pages, "deck", "meta", "badge-background");
    color: map.get(c.$pages, "deck", "meta", "badge-surface");
}

:deep(p) {
    margin: 0;

    white-space: pre-wrap;
}

/*
 * Shaped like the other badges — their size, border and radius — since its colour sets it apart
 * enough. Its own size is fixed, which the badge row could not stretch.
 */
:deep(.visibility-badge) {
    width: auto;
    height: auto;
    border-width: map.get(s.$components, "badge", "border");

    border-radius: map.get(s.$components, "badge", "radius");
}

.deck-meta--has-hero {
    position: relative;
    isolation: isolate;

    background-color: map.get(c.$pages, "deck", "meta", "hero-tint");
}

.deck-meta__hero {
    position: absolute;
    inset: 0 0 0 50%;
    z-index: -1;

    background-image: var(--hero-art-crop);
    background-position: center;
    background-size: cover;
    mask-composite: intersect;

    // Soft vignette: horizontal fade on the left blends the artwork
    // into the surrounding tint, plus vertical fade top/bottom so tall
    // sections don't show the artwork as a hard rectangle of pixels.
    // `mask-composite: intersect` ANDs the two masks — the artwork is
    // visible only where both alphas pass.
    mask-image:
        linear-gradient(to right, transparent 0%, black 30%, black 100%),
        linear-gradient(to bottom, transparent 0%, black 15%, black 85%, transparent 100%);
}
</style>
