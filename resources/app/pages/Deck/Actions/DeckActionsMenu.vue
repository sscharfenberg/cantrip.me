<script setup lang="ts">
import { router, usePage } from "@inertiajs/vue3";
import { computed, ref, useId } from "vue";
import { useI18n } from "vue-i18n";
import { hasDeletableContent } from "@/utils/deleteDeck.ts";
import type { DeleteDeckTarget } from "@/utils/deleteDeck.ts";
import type { UnavailableCard } from "@/utils/unavailableCards.ts";
import Icon from "Components/UI/Icon.vue";
import PopOver from "Components/UI/PopOver.vue";
import type { DeckCardCount, DeckCardRow, DeckCategoryRow } from "Types/deckPage.ts";
import { totalDeckCardCount } from "Types/deckPage.ts";
import AddAllToCollectionModal from "../Modals/AddAllToCollectionModal.vue";
import DeckAddGroupModal from "../Modals/DeckAddGroupModal.vue";
import DeckCustomGroupsModal from "../Modals/DeckCustomGroupsModal.vue";
import DeckUnavailableCardsModal from "../Modals/DeckUnavailableCardsModal.vue";
import DeleteDeckModal from "../Modals/DeleteDeckModal.vue";

/** Container option shipped to the AddAllToCollectionModal dropdown. */
export interface DeckActionsContainer {
    id: string;
    name: string;
    type: string;
    is_deckbox: boolean;
}

/**
 * Lean deck shape this menu needs. Both the deck-show page (DeckMeta +
 * companion) and the deck-list row (DeckRow) adapt to this — see callers.
 */
export interface DeckActionsTarget {
    id: string;
    name: string;
    state: string;
    visibility: string;
    card_count: DeckCardCount;
    has_companion: boolean;
    has_description: boolean;
    has_image: boolean;
}

const props = withDefaults(
    defineProps<{
        /** Deck identity + the flags the delete-confirm summary needs. */
        deck: DeckActionsTarget;
        /**
         * True when the request user owns the deck. Owners see every
         * action; non-owners (public-deck visitors) get a menu reduced
         * to "Download CSV" and "Show printable deck". Defaults to true
         * so the deck-list popover (own-decks page) doesn't have to pass
         * it explicitly.
         */
        isOwner?: boolean;
        /**
         * True when the deck is archived — collapses the menu to a
         * read-only set: QR code, Download CSV, printable deck, Restore
         * from archive, Delete deck. Edit / visibility / state-flip / group / bulk-add
         * entries are hidden. Restore + Delete remain because they are
         * the only two transitions that make sense on an archived deck.
         */
        isArchived?: boolean;
        /**
         * Effective collection-integration mode. Gates the BulkClaim
         * entry (mode C only) and the "Unclaimed cards" entry (modes
         * B and C).
         */
        collectionMode?: "A" | "B" | "C";
        /**
         * True when at least one deck slot is uncovered. Gates the
         * "Unclaimed cards" entry alongside `collectionMode`.
         */
        hasUnclaimedCards?: boolean;
        /**
         * All cards in the deck. When omitted (together with `categories` /
         * `categoryNameMax`), the create-group + custom-groups items are
         * hidden — useful for callers that don't have card-level data on hand
         * (e.g. the deck-list row popover).
         */
        cards?: DeckCardRow[];
        /** User-defined categories for this deck. */
        categories?: DeckCategoryRow[];
        /** Maximum length for a category name. */
        categoryNameMax?: number;
        /**
         * Owner's containers. The "Add all cards to collection" entry is hidden
         * without them — the modal it opens is gated on the same prop, so
         * showing the entry would give the deck-list popover (which passes no
         * containers) a menu item that closes the popover and opens nothing.
         */
        containers?: DeckActionsContainer[];
        /**
         * Cards the collection cannot fully cover, derived by
         * `collectUnavailableCards` on the deck page. Empty is the whole gate
         * for the entry that opens them: the deck page only ships per-card
         * availability for a planned deck whose owner has collection
         * integration switched on, so an empty list already means one of
         * "not planned", "not the owner", "tracking off" or "nothing
         * missing" — none of which wants a menu item.
         */
        unavailableCards?: UnavailableCard[];
        /**
         * True on the deck page, where the state and visibility badges in
         * the deck header are the controls that change them — so the menu
         * leaves those entries out. The deck-list rows have no such
         * badges and keep the entries.
         */
        statusInBadges?: boolean;
        /**
         * The deck's commander on EDHREC (`edhrecDeckUrl`), offered to every
         * viewer; null or omitted — a deck EDHREC does not describe, or the
         * deck-list rows, which do not know the commander — hides the entry.
         */
        edhrecUrl?: string | null;
    }>(),
    { isOwner: true, isArchived: false, hasUnclaimedCards: false, statusInBadges: false, edhrecUrl: null }
);
const { t } = useI18n();
const popoverId = useId();
const showCustomGroupsModal = ref(false);
const showCreateGroupModal = ref(false);
const showDeleteModal = ref(false);
const showAddAllToCollectionModal = ref(false);
const showUnavailableCardsModal = ref(false);
/** Whether there is a shopping list worth offering. See the prop's doc. */
const hasUnavailableCards = computed(() => (props.unavailableCards?.length ?? 0) > 0);
const page = usePage();
/**
 * "Add all to collection" claims the stacks it mints, so it needs the
 * collection integration's master switch on — the deck's own mode is no
 * gate, the action switches it to explicit tracking itself.
 */
const canAddAllToCollection = computed(
    () =>
        props.isOwner &&
        !props.isArchived &&
        props.containers !== undefined &&
        (page.props.auth as { user?: { collection_integration_enabled?: boolean } } | undefined)?.user
            ?.collection_integration_enabled === true
);
const showGroupActions = computed(
    () => props.cards !== undefined && props.categories !== undefined && props.categoryNameMax !== undefined
);
/**
 * Per-group visibility, used to decide which inter-group dividers to render.
 * Groups: 1 settings/state, 2 custom groups, 3 collection actions,
 * 4 duplicate + QR + CSV + printable deck + EDHREC (always visible — neither CSV nor print has an auth gate), 5 delete.
 * Divider visibility = "previous group visible AND any following group visible";
 * since G4 always shows, the trailing-half always evaluates true for d1/d2/d3.
 */
/** Whether the state and visibility entries belong in this menu — see `statusInBadges`. */
const showStatusEntries = computed(() => props.isOwner && !props.statusInBadges);
const showGroup1 = computed(() => props.isOwner && (!props.isArchived || showStatusEntries.value));
const showGroup2 = computed(() => props.isOwner && !props.isArchived && showGroupActions.value);
const showGroup3 = computed(
    () =>
        props.isOwner &&
        ((!props.isArchived && props.collectionMode === "C") ||
            canAddAllToCollection.value ||
            hasUnavailableCards.value ||
            (props.hasUnclaimedCards && (props.collectionMode === "B" || props.collectionMode === "C")))
);
const showGroup5 = computed(() => props.isOwner);
/**
 * Copying makes a deck of the viewer's own, so it needs a signed-in viewer:
 * the owner, or anyone on a public deck (the only other deck they can see).
 */
const canDuplicate = computed(() => (page.props.auth as { user?: unknown } | undefined)?.user != null);
const deleteTarget = computed<DeleteDeckTarget>(() => ({
    id: props.deck.id,
    name: props.deck.name,
    cardCount: totalDeckCardCount(props.deck.card_count),
    hasCompanion: props.deck.has_companion,
    hasDescription: props.deck.has_description,
    hasImage: props.deck.has_image
}));
/** Close the action popover programmatically. */
function closePopover(): void {
    const dialog = document.getElementById(popoverId);
    if (dialog !== null) dialog.hidePopover();
}
/** Open the unavailable-cards list and close the popover. */
function openUnavailableCards(): void {
    closePopover();
    showUnavailableCardsModal.value = true;
}
/** Open the custom groups modal and close the popover. */
function openCustomGroups(): void {
    closePopover();
    showCustomGroupsModal.value = true;
}
/** Open the create group modal and close the popover. */
function openCreateGroup(): void {
    closePopover();
    showCreateGroupModal.value = true;
}
/** Open the bulk "Add all cards to collection" modal and close the popover. */
function openAddAllToCollection(): void {
    closePopover();
    showAddAllToCollectionModal.value = true;
}
/** Navigate to the deck-settings edit page. */
function onEditSettings(): void {
    closePopover();
    router.visit(`/decks/${props.deck.id}/edit`);
}
/** Navigate to the BulkClaim page. Only reachable in mode C — gated below. */
function onBulkClaim(): void {
    closePopover();
    router.visit(`/decks/${props.deck.id}/bulk-claim`);
}
/** Navigate to the UnclaimedCardStacks page. Modes B/C, coverage < 100% — gated below. */
function onUnclaimed(): void {
    closePopover();
    router.visit(`/decks/${props.deck.id}/unclaimed`);
}
/**
 * Copy the deck. The server creates the copy and redirects to its page
 * with a flash message.
 */
function onDuplicateClick(): void {
    closePopover();
    router.post(`/decks/${props.deck.id}/duplicate`);
}
/** Navigate to the QR code page for this deck. */
function onQrClick(): void {
    closePopover();
    router.visit(`/decks/${props.deck.id}/qr`);
}
/**
 * Trigger the CSV export by navigating to the streaming endpoint. The
 * server returns Content-Disposition: attachment, so the browser starts
 * a download instead of a page navigation. We use a real link click so
 * the download lands on the same tab without an Inertia round-trip.
 */
function onExportClick(): void {
    closePopover();
    window.location.href = `/decks/${props.deck.id}/export`;
}
/**
 * Navigate to the printable plain-text deck list. Same visibility as the
 * deck page and the CSV export, so it is offered to every viewer.
 */
function onPrintClick(): void {
    closePopover();
    router.visit(`/decks/${props.deck.id}/print`);
}
/**
 * Flip the deck between private and public via the dedicated quick-toggle
 * endpoint. The controller redirects back to the deck show page with a
 * flash message, so no client-side success handling is needed.
 */
function onToggleVisibility(): void {
    closePopover();
    const next = props.deck.visibility === "private" ? "public" : "private";
    router.patch(`/decks/${props.deck.id}/visibility`, { visibility: next }, { preserveScroll: true });
}
/**
 * Free-flip the deck's lifecycle state. Any state can transition to
 * any other via the dedicated PATCH endpoint. Pivot rows and
 * `decks.container_id` are deliberately preserved — state and
 * collection_mode are orthogonal, claims survive state changes.
 */
function onSetState(target: "planned" | "built" | "archived"): void {
    closePopover();
    router.patch(`/decks/${props.deck.id}/state`, { state: target }, { preserveScroll: true });
}
/**
 * Delete button handler. Skips the confirm prompt for an effectively-empty
 * deck and fires the DELETE directly. Same UX as the deck-list link.
 *
 * Forces an explicit visit to /decks on success because the server's
 * 303-to-/decks redirect is not always followed by Inertia v3's client
 * when issued from the deck-show page.
 */
function onDeleteClick(): void {
    closePopover();
    if (hasDeletableContent(deleteTarget.value)) {
        showDeleteModal.value = true;
        return;
    }
    router.delete(`/decks/${props.deck.id}`, {
        onSuccess: () => router.visit("/decks")
    });
}
</script>

<template>
    <pop-over
        icon="more"
        :aria-label="t('pages.decks.actions.label')"
        class-string="popover-button--rounded"
        :reference="popoverId"
        width="14rem"
    >
        <ul class="popover-list">
            <li v-if="isOwner && !isArchived">
                <button class="popover-list-item" @click.prevent="onEditSettings">
                    <icon name="edit" :size="1" />
                    {{ $t("pages.create_deck.edit_link") }}
                </button>
            </li>
            <li v-if="showStatusEntries && !isArchived">
                <button class="popover-list-item" @click.prevent="onToggleVisibility">
                    <icon :name="deck.visibility === 'private' ? 'visibility-on' : 'visibility-off'" :size="1" />
                    {{
                        $t(
                            deck.visibility === "private"
                                ? "pages.decks.actions.set_public"
                                : "pages.decks.actions.set_private"
                        )
                    }}
                </button>
            </li>
            <li v-if="showStatusEntries && deck.state !== 'planned'">
                <button class="popover-list-item" @click.prevent="onSetState('planned')">
                    <icon name="planned" :size="1" />
                    {{ $t("pages.decks.actions.set_planned") }}
                </button>
            </li>
            <li v-if="showStatusEntries && deck.state !== 'built'">
                <button class="popover-list-item" @click.prevent="onSetState('built')">
                    <icon name="finished" :size="1" />
                    {{ $t("pages.decks.actions.set_built") }}
                </button>
            </li>
            <li v-if="showStatusEntries && deck.state !== 'archived'">
                <button class="popover-list-item" @click.prevent="onSetState('archived')">
                    <icon name="archived" :size="1" />
                    {{ $t("pages.decks.actions.set_archived") }}
                </button>
            </li>
            <li v-if="showGroup1" class="popover-list__divider" aria-hidden="true" />
            <li v-if="isOwner && !isArchived && showGroupActions">
                <button class="popover-list-item" @click.prevent="openCreateGroup">
                    <icon name="add" :size="1" />
                    {{ $t("pages.deck.create_group.link") }}
                </button>
            </li>
            <li v-if="isOwner && !isArchived && showGroupActions">
                <button class="popover-list-item" @click.prevent="openCustomGroups">
                    <icon name="edit" :size="1" />
                    {{ $t("pages.deck.custom_groups.link") }}
                </button>
            </li>
            <li v-if="showGroup2" class="popover-list__divider" aria-hidden="true" />
            <li v-if="isOwner && !isArchived && collectionMode === 'C'">
                <button class="popover-list-item" @click.prevent="onBulkClaim">
                    <icon name="claimed" :size="1" />
                    {{ $t("pages.deck.bulk_claim.menu_link") }}
                </button>
            </li>
            <li v-if="isOwner && (collectionMode === 'B' || collectionMode === 'C') && hasUnclaimedCards">
                <button class="popover-list-item" @click.prevent="onUnclaimed">
                    <icon name="unclaimed" :size="1" />
                    {{ $t("pages.deck.unclaimed.menu_link") }}
                </button>
            </li>
            <li v-if="isOwner && hasUnavailableCards">
                <button class="popover-list-item" @click.prevent="openUnavailableCards">
                    <icon name="money" :size="1" />
                    {{ $t("pages.deck.unavailable.link") }}
                </button>
            </li>
            <li v-if="canAddAllToCollection">
                <button class="popover-list-item" @click.prevent="openAddAllToCollection">
                    <icon name="add-all" :size="1" />
                    {{ $t("pages.deck.add_all_to_collection.link") }}
                </button>
            </li>
            <li v-if="showGroup3" class="popover-list__divider" aria-hidden="true" />
            <li v-if="canDuplicate">
                <button class="popover-list-item" @click.prevent="onDuplicateClick">
                    <icon name="copy" :size="1" />
                    {{ $t("pages.decks.actions.duplicate") }}
                </button>
            </li>
            <li v-if="isOwner">
                <button class="popover-list-item" @click.prevent="onQrClick">
                    <icon name="qr-code" :size="1" />
                    {{ $t("pages.deck_qr.link") }}
                </button>
            </li>
            <li>
                <button class="popover-list-item" @click.prevent="onExportClick">
                    <icon name="download" :size="1" />
                    {{ $t("pages.decks.actions.export") }}
                </button>
            </li>
            <li>
                <button class="popover-list-item" @click.prevent="onPrintClick">
                    <icon name="print" :size="1" />
                    {{ $t("pages.deck_print.link") }}
                </button>
            </li>
            <li v-if="edhrecUrl" class="popover-list__divider" aria-hidden="true" />
            <li v-if="edhrecUrl">
                <a :href="edhrecUrl" target="_blank" rel="noopener" class="popover-list-item" @click="closePopover">
                    <icon name="edhrec" :size="1" />
                    {{ $t("pages.deck.edhrec.link") }}
                </a>
            </li>
            <li v-if="showGroup5" class="popover-list__divider" aria-hidden="true" />
            <li v-if="showGroup5">
                <button class="popover-list-item popover-list-item--error" @click.prevent="onDeleteClick">
                    <icon name="delete" :size="1" />
                    {{ $t("pages.decks.actions.delete") }}
                </button>
            </li>
        </ul>
    </pop-over>
    <deck-custom-groups-modal
        v-if="showCustomGroupsModal && showGroupActions"
        :deck-id="props.deck.id"
        :cards="props.cards!"
        :categories="props.categories!"
        :category-name-max="props.categoryNameMax!"
        @close="showCustomGroupsModal = false"
    />
    <deck-add-group-modal
        v-if="showCreateGroupModal && showGroupActions"
        :deck-id="props.deck.id"
        :category-name-max="props.categoryNameMax!"
        @close="showCreateGroupModal = false"
    />
    <deck-unavailable-cards-modal
        v-if="showUnavailableCardsModal"
        :cards="unavailableCards ?? []"
        @close="showUnavailableCardsModal = false"
    />
    <delete-deck-modal v-if="showDeleteModal" :target="deleteTarget" @close="showDeleteModal = false" />
    <add-all-to-collection-modal
        v-if="showAddAllToCollectionModal && containers !== undefined"
        :deck-id="props.deck.id"
        :containers="containers"
        @close="showAddAllToCollectionModal = false"
    />
</template>
