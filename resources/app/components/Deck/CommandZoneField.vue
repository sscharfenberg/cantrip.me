<script setup lang="ts">
/******************************************************************************
 * The command zone of a deck that is being created: what is selected, and a
 * button that opens the picker to choose or change it.
 *
 * Shared by the create-deck form and the deck list import's review page, so
 * the two show the command zone the same way and cannot drift. Two variants,
 * picked by `withSignatureSpell`:
 *   - commander-family formats: commander + an optional partner-type card
 *     (partner, background, friends forever, Doctor's companion, …);
 *   - Oathbreaker: planeswalker + signature spell, and for an Oathbreaker
 *     with a partner ability an optional partner Oathbreaker with its own
 *     signature spell.
 *
 * The selection is four `v-model`s; the pickers' own "confirm" overwrites
 * them. Hidden `commander_id` / `companion_id` / `signature_spell_id` /
 * `partner_signature_spell_id` inputs carry the selection into an enclosing
 * `<Form>`, and `command_zone_printings[<id>]` the printing of a card the
 * picker found by a flavor name ({@link pickedPrintings}) — the create and
 * edit forms submit through them; the import page sends the same in its JSON
 * body.
 *****************************************************************************/
import { computed, ref } from "vue";
import CommanderCommandZonePickerModal from "@/pages/Deck/Create/CommanderCommandZonePickerModal.vue";
import OathbreakerCommandZonePickerModal from "@/pages/Deck/Create/OathbreakerCommandZonePickerModal.vue";
import { pickedPrintings } from "@/utils/commandZonePrintings.ts";
import type { CommanderResult } from "Components/Deck/ShowCommanderOverview.vue";
import ShowCommanderOverview from "Components/Deck/ShowCommanderOverview.vue";
import FormGroup from "Components/Form/FormGroup.vue";
import Icon from "Components/UI/Icon.vue";
const props = defineProps<{
    /** The deck's format — the pickers search the cards legal in it. */
    format: string;
    /** Oathbreaker variant (planeswalker + signature spell) instead of commander + partner. */
    withSignatureSpell: boolean;
    /** Server-side errors for the command-zone fields, shown under the button. */
    errors?: {
        commander_id?: string;
        companion_id?: string;
        signature_spell_id?: string;
        partner_signature_spell_id?: string;
    };
}>();
const emit = defineEmits<{
    /** The user confirmed a selection in a picker; carries the new commander / Oathbreaker. */
    confirmed: [commander: CommanderResult];
}>();
/** Commander, or the Oathbreaker planeswalker. */
const commander = defineModel<CommanderResult | null>("commander", { default: null });
/** Partner-type card sharing the zone with the commander — in Oathbreaker, the partner Oathbreaker. */
const companion = defineModel<CommanderResult | null>("companion", { default: null });
/** Oathbreaker signature spell. Unused for commander-family formats. */
const signatureSpell = defineModel<CommanderResult | null>("signatureSpell", { default: null });
/** The partner Oathbreaker's own signature spell. Unused for commander-family formats. */
const partnerSignatureSpell = defineModel<CommanderResult | null>("partnerSignatureSpell", { default: null });
/** Whether the picker modal is open. */
const pickerOpen = ref(false);
/** The printings of the cards the hidden inputs send: a partner only where a commander pairs, a partner's spell only beside it. */
const printings = computed(() =>
    pickedPrintings(
        props.withSignatureSpell
            ? [commander.value, signatureSpell.value, companion.value, companion.value ? partnerSignatureSpell.value : null]
            : [commander.value, commander.value?.companion_type ? companion.value : null]
    )
);
/** Store the commander and optional partner from the commander picker. */
const onCommanderConfirmed = (cmd: CommanderResult, comp: CommanderResult | null) => {
    commander.value = cmd;
    companion.value = comp;
    emit("confirmed", cmd);
};
/** Store the planeswalker, its signature spell and the optional partner with its own from the Oathbreaker picker. */
const onOathbreakerConfirmed = (
    pw: CommanderResult,
    spell: CommanderResult,
    partner: CommanderResult | null,
    partnerSpell: CommanderResult | null
) => {
    commander.value = pw;
    signatureSpell.value = spell;
    companion.value = partner;
    partnerSignatureSpell.value = partnerSpell;
    emit("confirmed", pw);
};
/** The first server error of the Oathbreaker fields. */
const oathbreakerError = (errors?: Record<string, string | undefined>) =>
    errors?.commander_id ?? errors?.signature_spell_id ?? errors?.companion_id ?? errors?.partner_signature_spell_id ?? "";
/** The label key of the partner slot, named after the commander's pairing mechanic. */
const companionLabelKey = (type: string) =>
    `components.commander_picker.${type === "partner_with" || type === "partner_type" ? "partner" : type}_selected`;
</script>

<template>
    <div class="command-zone-field">
        <template v-if="withSignatureSpell">
            <form-group
                v-if="commander"
                :label="$t('components.oathbreaker_picker.selected_planeswalker')"
                :required="true"
                :validated="true"
            >
                <div class="commander-picker__commander commander-picker__commander--selected">
                    <show-commander-overview :card="commander" />
                </div>
                <input type="hidden" name="commander_id" :value="commander.id" />
            </form-group>
            <form-group
                v-if="signatureSpell"
                :label="$t('components.oathbreaker_picker.selected_spell')"
                :required="true"
                :validated="true"
            >
                <div class="commander-picker__commander commander-picker__commander--selected">
                    <show-commander-overview :card="signatureSpell" />
                </div>
                <input type="hidden" name="signature_spell_id" :value="signatureSpell.id" />
            </form-group>
            <form-group
                v-if="companion"
                :label="$t('components.oathbreaker_picker.selected_partner')"
                :validated="true"
            >
                <div class="commander-picker__commander commander-picker__commander--selected">
                    <show-commander-overview :card="companion" />
                </div>
                <input type="hidden" name="companion_id" :value="companion.id" />
            </form-group>
            <form-group
                v-if="companion && partnerSignatureSpell"
                :label="$t('components.oathbreaker_picker.selected_partner_spell', { name: companion.name })"
                :required="true"
                :validated="true"
            >
                <div class="commander-picker__commander commander-picker__commander--selected">
                    <show-commander-overview :card="partnerSignatureSpell" />
                </div>
                <input type="hidden" name="partner_signature_spell_id" :value="partnerSignatureSpell.id" />
            </form-group>
            <form-group :error="oathbreakerError(errors)" :invalid="!!oathbreakerError(errors)">
                <button type="button" class="btn-default" @click="pickerOpen = true">
                    <icon name="register" />
                    {{
                        $t(commander ? "pages.create_deck.oathbreaker.change" : "pages.create_deck.oathbreaker.choose")
                    }}
                </button>
            </form-group>
        </template>
        <template v-else>
            <form-group v-if="commander" :label="$t('form.fields.commander')" :required="true" :validated="true">
                <div class="commander-picker__commander commander-picker__commander--selected">
                    <show-commander-overview :card="commander" />
                </div>
                <input type="hidden" name="commander_id" :value="commander.id" />
            </form-group>
            <form-group
                v-if="companion && commander?.companion_type"
                :label="$t(companionLabelKey(commander.companion_type))"
                :validated="true"
            >
                <div class="commander-picker__commander commander-picker__commander--selected">
                    <show-commander-overview :card="companion" />
                </div>
                <input type="hidden" name="companion_id" :value="companion.id" />
            </form-group>
            <form-group
                :error="errors?.commander_id ?? errors?.companion_id ?? ''"
                :invalid="!!errors?.commander_id || !!errors?.companion_id"
            >
                <button type="button" class="btn-default" @click="pickerOpen = true">
                    <icon name="register" />
                    {{ $t(commander ? "pages.create_deck.commander.change" : "pages.create_deck.commander.choose") }}
                </button>
            </form-group>
        </template>
        <input
            v-for="(printingId, oracleId) in printings"
            :key="oracleId"
            type="hidden"
            :name="`command_zone_printings[${oracleId}]`"
            :value="printingId"
        />
        <oathbreaker-command-zone-picker-modal
            v-if="pickerOpen && withSignatureSpell"
            :format="format"
            @close="pickerOpen = false"
            @confirm="onOathbreakerConfirmed"
        />
        <commander-command-zone-picker-modal
            v-else-if="pickerOpen"
            :format="format"
            @close="pickerOpen = false"
            @confirm="onCommanderConfirmed"
        />
    </div>
</template>

<style lang="scss" scoped>
@use "Abstracts/mixins" as m;

/* Layout-neutral: the form groups sit in the enclosing form as if inline. */
.command-zone-field {
    display: contents;
}

.commander-picker__commander--selected {
    padding-right: calc(0.5rem + 20px + 0.5ch);

    @include m.mq("landscape") {
        padding-right: calc(1rem + 20px + 0.5ch);
    }
}
</style>
