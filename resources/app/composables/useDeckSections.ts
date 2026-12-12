import type { ComputedRef, MaybeRefOrGetter, Ref } from "vue";
import { computed, toValue } from "vue";
import { compareCards } from "@/utils/deckGrouping";
import type { DeckCardGroup } from "@/utils/deckGrouping";
import { useDeckGrouping } from "Composables/useDeckGrouping.ts";
import type { GroupableCard } from "Composables/useDeckGrouping.ts";
import type { DeckSort } from "Composables/useDeckSort.ts";
import type { DeckCardRow, DeckCategoryRow, DeckCommander, DeckCompanion } from "Types/deckPage";

/**
 * A unified card group — either a default type group or a custom category.
 *
 * This common shape lets the template render both kinds identically.
 * `categoryId` discriminates: null means a default type group whose
 * membership is derived from the card's type line; non-null means a
 * user-defined category stored in `deck_categories`.
 */
/**
 * The card fields sectioning reads. A full `DeckCardRow` satisfies it; the
 * printable deck page ships a leaner row and reuses the same grouping.
 */
export type SectionableCard = GroupableCard & Pick<DeckCardRow, "zone" | "category_id">;

/** The zones a card group holds: the main deck, the sideboard, the maybeboard. */
export type SectionZone = "main" | "side" | "maybe";

/** True for a card in a zone of its own bucket (sideboard, maybeboard) rather than the main deck's groups. */
function inOwnBucket(card: Pick<DeckCardRow, "zone">): boolean {
    return card.zone === "side" || card.zone === "maybe";
}

export interface CardSection<T extends SectionableCard = DeckCardRow> {
    /**
     * Group identifier — a {@link DeckCardGroup} for defaults, `cat-{uuid}`
     * for categories, the literal `"side"` for the sideboard bucket and
     * `"maybe"` for the maybeboard's.
     */
    key: string;
    /** Display label — i18n-resolved for defaults, raw name for categories. */
    label: string;
    /** Cards belonging to this group, sorted by the active sort mode. */
    cards: T[];
    /** Sum of `quantity` across all cards — may differ from `cards.length` for multi-copy entries. */
    count: number;
    /** Non-null for custom categories — used as the drop target category ID. */
    categoryId: string | null;
    /**
     * Deck zone the cards in this group belong to. `main` for every type
     * group and custom category (those only hold main-deck cards); `side`
     * for the single sideboard group that aggregates every sideboarded
     * card regardless of card type, `maybe` likewise for the maybeboard —
     * candidates beside the deck, no part of it.
     */
    zone: SectionZone;
    /**
     * True for the sideboard group of a format without a sideboard: its
     * cards are shown so they can be moved or removed, but none can be
     * dropped into it.
     */
    notAllowed?: boolean;
}

/**
 * Discriminated union for visual sections in the column layout.
 *
 * Commanders sit outside the drag system (no dragging in/out). The
 * "new group" drop target is intentionally NOT a Section variant — it
 * would claim a column slot while not dragging and leave that slot
 * visibly empty. Instead the template renders it outside the column
 * distribution, alongside {@link dragTargets}, only during a drag.
 */
export type Section<T extends SectionableCard = DeckCardRow> =
    | { kind: "commanders"; commanders: DeckCommander[] }
    | { kind: "companion"; companion: DeckCompanion }
    | { kind: "group"; group: CardSection<T> };

/** Return type of {@link useDeckSections}. */
export type UseDeckSectionsReturn<T extends SectionableCard = DeckCardRow> = {
    /** All card groups (default type groups + custom categories), sorted alphabetically. */
    allGroups: ComputedRef<CardSection<T>[]>;
    /** Flat list of visual sections ready for column distribution. */
    sections: ComputedRef<Section<T>[]>;
    /**
     * Extra drop-target sections that appear only during a drag. These are
     * kept separate from `sections` so that starting a drag does not change
     * the column distribution (which would destroy the active VueDraggable
     * and swallow the `@end` event). Includes empty custom categories and
     * placeholder default groups for the dragged card's type.
     */
    dragTargets: ComputedRef<CardSection<T>[]>;
};

/**
 * Merge default type groups and custom categories into a single alphabetically
 * sorted list, then wrap them into visual sections (commanders, groups,
 * create-group drop target).
 *
 * `allGroups` and `sections` are deliberately free of any drag-state
 * dependency. Changing sections mid-drag would trigger a column
 * redistribution in `useResponsiveColumns`, which destroys the active
 * VueDraggable instance and swallows the `@end` event. Extra drop targets
 * that only appear during a drag are returned separately via `dragTargets`.
 *
 * Sideboard visibility:
 *  - Has at least one side-zone card: rendered as a regular group at the
 *    end of the column distribution — in a format without a sideboard
 *    (`allowsSideboard === false`, e.g. Commander / Gladiator) too,
 *    flagged `notAllowed`, so cards left there by a format change or an
 *    import can be found and moved.
 *  - Empty + drag in progress + the format allows a sideboard: rendered
 *    in `dragTargets` (outside the column distribution, just before the
 *    create-group drop zone) so the user can drag a card into a fresh
 *    sideboard without the column layout reflowing mid-drag.
 *  - Otherwise empty: hidden.
 *
 * @param cards - All deck cards.
 * @param commanders - Command zone cards.
 * @param companion - The deck's "Companion" keyword card, or null when not set.
 * @param categories - User-defined categories.
 * @param sortMode - Active sort mode within groups.
 * @param allowsSideboard - True when the format allows any sideboard at all.
 * @param translate - i18n translate function for default group labels.
 * @param draggedTypeGroup - Ref to the type group of the card being dragged.
 */
export function useDeckSections<T extends SectionableCard = DeckCardRow>(
    cards: MaybeRefOrGetter<T[]>,
    commanders: MaybeRefOrGetter<DeckCommander[]>,
    companion: MaybeRefOrGetter<DeckCompanion | null>,
    categories: MaybeRefOrGetter<DeckCategoryRow[]>,
    sortMode: MaybeRefOrGetter<DeckSort>,
    allowsSideboard: MaybeRefOrGetter<boolean>,
    translate: (key: string) => string,
    draggedTypeGroup: Ref<DeckCardGroup | null>
): UseDeckSectionsReturn<T> {
    // Only main-zone, uncategorised cards flow into the default type groups.
    // Sideboard and maybeboard cards go to their dedicated buckets below,
    // regardless of their type line; custom categories only hold main-zone
    // cards.
    const { groups: typeGroups } = useDeckGrouping<T>(
        () => toValue(cards).filter(c => !inOwnBucket(c) && c.category_id === null),
        sortMode
    );

    const allGroups = computed<CardSection<T>[]>(() => {
        const result: CardSection<T>[] = [];

        for (const g of typeGroups.value) {
            result.push({
                key: g.group,
                label: translate(`pages.deck.groups.${g.group}`),
                cards: g.cards,
                count: g.count,
                categoryId: null,
                zone: "main"
            });
        }

        const catBuckets = new Map<string, CardSection<T>>();
        const allCards = toValue(cards);
        const allCategories = toValue(categories);

        for (const cat of allCategories) {
            catBuckets.set(cat.id, {
                key: `cat-${cat.id}`,
                label: cat.name,
                cards: [],
                count: 0,
                categoryId: cat.id,
                zone: "main"
            });
        }
        for (const card of allCards) {
            if (inOwnBucket(card) || card.category_id === null) continue;
            const bucket = catBuckets.get(card.category_id);
            if (bucket) {
                bucket.cards.push(card);
                bucket.count += card.quantity;
            }
        }

        const comparator = compareCards<T>(toValue(sortMode));
        for (const bucket of catBuckets.values()) {
            if (bucket.cards.length > 0) {
                bucket.cards.sort(comparator);
                result.push(bucket);
            }
        }

        result.sort((a, b) => a.label.localeCompare(b.label));

        // Lands always go last among the main-zone groups regardless of
        // locale-alphabetical order, so the mainboard reads spells → … →
        // lands → sideboard. Only the auto-derived `land` type group is
        // moved; custom categories whose names happen to start with "L"
        // keep their alphabetical position.
        const landIdx = result.findIndex(s => s.key === "land");
        if (landIdx >= 0) {
            const [land] = result.splice(landIdx, 1);
            result.push(land);
        }

        // Sideboard joins the column distribution whenever it has cards,
        // flagged when the format allows none. The empty-but-allowed case
        // is handled by `dragTargets` so it appears next to the create-
        // group drop zone during a drag without reflowing columns.
        const sideCards = allCards.filter(c => c.zone === "side").sort(comparator);
        if (sideCards.length > 0) {
            result.push({
                key: "side",
                label: translate("pages.deck.groups.side"),
                cards: sideCards,
                count: sideCards.reduce((sum, c) => sum + c.quantity, 0),
                categoryId: null,
                zone: "side",
                notAllowed: !toValue(allowsSideboard)
            });
        }

        // The maybeboard comes last, whenever it has cards. Every format
        // has one; empty, it appears among the drag targets.
        const maybeCards = allCards.filter(c => c.zone === "maybe").sort(comparator);
        if (maybeCards.length > 0) {
            result.push({
                key: "maybe",
                label: translate("pages.deck.groups.maybe"),
                cards: maybeCards,
                count: maybeCards.reduce((sum, c) => sum + c.quantity, 0),
                categoryId: null,
                zone: "maybe"
            });
        }

        return result;
    });

    const sections = computed<Section<T>[]>(() => {
        const result: Section<T>[] = [];
        const cmds = toValue(commanders);
        if (cmds.length > 0) {
            result.push({ kind: "commanders", commanders: cmds });
        }
        const cmp = toValue(companion);
        if (cmp !== null) {
            result.push({ kind: "companion", companion: cmp });
        }
        for (const group of allGroups.value) {
            result.push({ kind: "group", group });
        }
        return result;
    });

    /**
     * Extra drop-target sections that appear only during a drag. Computed
     * separately from `sections` so that the column layout stays stable.
     *
     * Includes: empty custom categories (so every category is reachable)
     * and a placeholder default type group when all cards of the dragged
     * card's type are in custom categories.
     */
    const dragTargets = computed<CardSection<T>[]>(() => {
        const dtg = draggedTypeGroup.value;
        if (!dtg) return [];

        const targets: CardSection<T>[] = [];
        const presentKeys = new Set(allGroups.value.map(g => g.key));

        // Empty custom categories not already shown in allGroups.
        for (const cat of toValue(categories)) {
            const key = `cat-${cat.id}`;
            if (!presentKeys.has(key)) {
                targets.push({ key, label: cat.name, cards: [], count: 0, categoryId: cat.id, zone: "main" });
            }
        }

        // Placeholder default type group when all cards of that type are
        // in custom categories (so the group doesn't appear in allGroups).
        if (!presentKeys.has(dtg)) {
            targets.push({
                key: dtg,
                label: translate(`pages.deck.groups.${dtg}`),
                cards: [],
                count: 0,
                categoryId: null,
                zone: "main"
            });
        }

        targets.sort((a, b) => a.label.localeCompare(b.label));

        // Mirror the `allGroups` rule: a land drop-target placeholder
        // always sits after the alphabetical custom-category targets so
        // the user's mental model (lands last) holds during the drag too.
        const landIdx = targets.findIndex(t => t.key === "land");
        if (landIdx >= 0) {
            const [land] = targets.splice(landIdx, 1);
            targets.push(land);
        }

        // Empty sideboard appears here (outside the column distribution)
        // only while a drag is in progress, and only when the format
        // allows a sideboard at all; an empty maybeboard likewise, in every
        // format. Appended after the alphabetical sort so they visually sit
        // right before the create-group drop zone.
        if (toValue(allowsSideboard) && !presentKeys.has("side")) {
            targets.push({
                key: "side",
                label: translate("pages.deck.groups.side"),
                cards: [],
                count: 0,
                categoryId: null,
                zone: "side"
            });
        }
        if (!presentKeys.has("maybe")) {
            targets.push({
                key: "maybe",
                label: translate("pages.deck.groups.maybe"),
                cards: [],
                count: 0,
                categoryId: null,
                zone: "maybe"
            });
        }

        return targets;
    });

    return { allGroups, sections, dragTargets };
}
