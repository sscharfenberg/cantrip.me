<script setup lang="ts">
/******************************************************************************
 * Pick a new command zone for a deck and save it — the format's own picker
 * (Oathbreaker: planeswalker + signature spell, and an optional partner
 * Oathbreaker with its own; every other commander format: commander +
 * optional partner), wired to the endpoint that replaces the whole command
 * zone.
 *
 * Opened from a commander's actions menu ("Change commander") and from the
 * deck navigation's "Command zone" button, which is how a deck left
 * without a commander gets one again.
 *
 * The page reloads every prop that depends on the new colour identity:
 * `cards` for the `is_illegal` flags, `violations` for the legality panel,
 * `deck` for the combined colours, `commanders` for the command zone,
 * plus `tokens` and `hasUnclaimedCards`.
 *
 * A card that leaves the command zone frees its claimed copies; while they
 * lie in the deck's deckbox the server asks where they go first, and this
 * stays open — the picker gone — to ask it ({@link useFreedCopiesQuestion}).
 * Cancelling the question leaves the command zone as it was.
 *****************************************************************************/
import { router, usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import CommanderCommandZonePickerModal from "@/pages/Deck/Create/CommanderCommandZonePickerModal.vue";
import OathbreakerCommandZonePickerModal from "@/pages/Deck/Create/OathbreakerCommandZonePickerModal.vue";
import { pickedPrintings } from "@/utils/commandZonePrintings.ts";
import { requestFailureMessage } from "@/utils/requestFailure.ts";
import type { CommanderResult } from "Components/Deck/ShowCommanderOverview.vue";
import { useFreedCopiesQuestion } from "Composables/useFreedCopiesQuestion";
import { useToast } from "Composables/useToast.ts";
import DeckCardFreedCopiesModal from "./DeckCardFreedCopiesModal.vue";
const props = defineProps<{
    deckId: string;
    /** Format key (e.g. "commander", "oathbreaker") — selects the picker. */
    format: string;
}>();
/** @emits close — Fired when the picker is dismissed or confirmed. */
const emit = defineEmits<{ close: [] }>();
const page = usePage();
const isOathbreaker = computed(() => props.format === "oathbreaker");
/** True from the pick until the save is done — the picker's own close must not close this yet. */
const saving = ref(false);
const freedCopies = useFreedCopiesQuestion();
const { t } = useI18n();
const { addToast } = useToast();
/** Save a commander and its optional partner from the commander picker. */
function saveCommander(commander: CommanderResult, partner: CommanderResult | null): Promise<void> {
    return save({ commander_id: commander.id, ...(partner ? { companion_id: partner.id } : {}) }, [commander, partner]);
}
/** Save an Oathbreaker, its signature spell and the optional partner with its own from the Oathbreaker picker. */
function saveOathbreaker(
    oathbreaker: CommanderResult,
    spell: CommanderResult,
    partner: CommanderResult | null,
    partnerSpell: CommanderResult | null
): Promise<void> {
    return save(
        {
            commander_id: oathbreaker.id,
            signature_spell_id: spell.id,
            ...(partner ? { companion_id: partner.id } : {}),
            ...(partner && partnerSpell ? { partner_signature_spell_id: partnerSpell.id } : {})
        },
        [oathbreaker, spell, partner, partner ? partnerSpell : null]
    );
}
/**
 * Replace the deck's command zone with the picked cards, each on the printing
 * its flavor name found it by, if it was ({@link pickedPrintings}). A refused
 * or lost request says why in a toast; the command zone stays as it was.
 */
async function save(ids: Record<string, string>, cards: Array<CommanderResult | null>): Promise<void> {
    saving.value = true;
    const printings = pickedPrintings(cards);
    const body = Object.keys(printings).length > 0 ? { ...ids, command_zone_printings: printings } : ids;
    let response: Response | null;
    try {
        response = await freedCopies.send(moveTo =>
            fetch(`/api/decks/${props.deckId}/commander`, {
                method: "PATCH",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": page.props.csrfToken as string,
                    Accept: "application/json"
                },
                body: JSON.stringify(moveTo === undefined ? body : { ...body, move_to: moveTo })
            })
        );
    } catch {
        addToast(await requestFailureMessage(null, t), "error");
        emit("close");
        return;
    }
    if (response?.ok) {
        // A new commander can bring or end a Rulebreaker's relaxation.
        router.reload({
            only: ["deck", "commanders", "cards", "violations", "tokens", "hasUnclaimedCards", "rulebreaker"]
        });
    } else if (response !== null) {
        addToast(await requestFailureMessage(response, t), "error");
    }
    emit("close");
}
/** The picker closes itself on confirm; only a dismissal closes this right away. */
function onPickerClose(): void {
    if (!saving.value) emit("close");
}
</script>

<template>
    <deck-card-freed-copies-modal
        v-if="freedCopies.question.value"
        :name="freedCopies.question.value.name"
        :count="freedCopies.question.value.count"
        :deckbox-id="freedCopies.question.value.container_id"
        @place="freedCopies.answer"
        @close="freedCopies.answer(null)"
    />
    <oathbreaker-command-zone-picker-modal
        v-else-if="!saving && isOathbreaker"
        :format="format"
        @confirm="saveOathbreaker"
        @close="onPickerClose"
    />
    <commander-command-zone-picker-modal
        v-else-if="!saving"
        :format="format"
        @confirm="saveCommander"
        @close="onPickerClose"
    />
</template>
