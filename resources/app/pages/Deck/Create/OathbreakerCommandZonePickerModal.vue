<script setup lang="ts">
/******************************************************************************
 * Picks an Oathbreaker command zone: a planeswalker and its signature spell
 * — an instant or sorcery inside its colour identity.
 *
 * An Oathbreaker with a partner ability ("Partner with Rowan Kenrith", plain
 * Partner) may share the command zone with a second planeswalker it pairs
 * with. The partner step lists those right away — they are few, and the
 * server picks them by the same rule it saves with (`partner_of`) — and a
 * picked partner brings a second spell step, filtered to the partner's own
 * colours: each Oathbreaker has its own signature spell.
 *****************************************************************************/
import { computed, nextTick, onMounted, reactive, ref, useTemplateRef, watch } from "vue";
import SearchSyntax from "Components/Card/SearchSyntax.vue";
import SearchTokensField from "Components/Card/SearchTokens/SearchTokensField.vue";
import type { CommanderResult } from "Components/Deck/ShowCommanderOverview.vue";
import ShowCommanderOverview from "Components/Deck/ShowCommanderOverview.vue";
import Checkbox from "Components/Form/Checkbox.vue";
import FormGroup from "Components/Form/FormGroup.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import Paragraph from "Components/UI/Paragraph.vue";
const props = defineProps<{ format: string }>();
const emit = defineEmits<{
    /** Fired when the modal should be dismissed. */
    close: [];
    /**
     * Fired when the user confirms the command zone selection: the
     * Oathbreaker and its signature spell, and the partner Oathbreaker with
     * its own signature spell — both null without a partner.
     */
    confirm: [
        planeswalker: CommanderResult,
        signatureSpell: CommanderResult,
        partner: CommanderResult | null,
        partnerSignatureSpell: CommanderResult | null
    ];
}>();

// ── Shared state ────────────────────────────────────────────────────────────

const planeswalkerInput = useTemplateRef<HTMLInputElement>("planeswalkerInput");
/** True while a planeswalker API request is in flight. */
const loading = ref(false);
/** When true, skip legality filters (Rule 0). */
const rule0 = ref(false);
let debounceTimer: ReturnType<typeof setTimeout> | null = null;

// ── The Oathbreaker ─────────────────────────────────────────────────────────

/** Current planeswalker search query bound to the input. */
const pwQuery = ref("");
/** Planeswalker results returned by the API. */
const pwResults = ref<CommanderResult[]>([]);
/** The currently selected planeswalker, or null when nothing is picked yet. */
const selectedPW = ref<CommanderResult | null>(null);

/**
 * Fetch planeswalkers matching the given query string.
 * Skips the request when the query is shorter than 2 characters.
 *
 * @param q - The search query.
 */
const fetchPlaneswalkers = async (q: string) => {
    if (q.length < 2) {
        pwResults.value = [];
        return;
    }
    loading.value = true;
    try {
        const params = new URLSearchParams({ q, format: props.format, type: "planeswalker" });
        if (rule0.value) params.set("rule0", "1");
        const response = await fetch(`/api/oathbreaker?${params}`);
        if (response.ok) {
            pwResults.value = await response.json();
        }
    } finally {
        loading.value = false;
    }
};

/** Debounce planeswalker search input — waits 750ms after the last keystroke before fetching. */
watch(pwQuery, value => {
    if (debounceTimer) clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => fetchPlaneswalkers(value), 750);
});

/** Re-fetch immediately when Rule 0 is toggled (if there is a query). */
watch(rule0, () => fetchPlaneswalkers(pwQuery.value));

onMounted(() => planeswalkerInput.value?.focus());

/** Store the picked planeswalker and clear the search state. */
const onPWSelected = (card: CommanderResult) => {
    selectedPW.value = card;
    pwQuery.value = "";
    pwResults.value = [];
};

/** Clear the planeswalker (and everything that depends on it) so the user can search again. */
const clearPW = async () => {
    selectedPW.value = null;
    selectedPartner.value = null;
    partnerResults.value = [];
    resetSpellStep(spellStep);
    await nextTick();
    planeswalkerInput.value?.focus();
};

// ── A signature spell for each Oathbreaker ──────────────────────────────────

/** One signature spell search, bound to the Oathbreaker whose colours filter it. */
interface SpellStep {
    /** Input id — also how the step's input is focused. */
    id: string;
    query: string;
    results: CommanderResult[];
    loading: boolean;
    selected: CommanderResult | null;
    timer: ReturnType<typeof setTimeout> | null;
}

/**
 * A signature spell step for the Oathbreaker `owner` returns: its search
 * is limited to instants and sorceries inside that Oathbreaker's colours.
 */
const makeSpellStep = (id: string, owner: () => CommanderResult | null): SpellStep => {
    const step = reactive<SpellStep>({ id, query: "", results: [], loading: false, selected: null, timer: null });
    const fetchSpells = async (q: string) => {
        const oathbreaker = owner();
        if (q.length < 2 || !oathbreaker) {
            step.results = [];
            return;
        }
        step.loading = true;
        try {
            const params = new URLSearchParams({
                q,
                format: props.format,
                type: "spell",
                ci: oathbreaker.color_identity ?? ""
            });
            if (rule0.value) params.set("rule0", "1");
            params.set("exclude", oathbreaker.id);
            const response = await fetch(`/api/oathbreaker?${params}`);
            // An answer about an Oathbreaker that has been replaced meanwhile is dropped.
            if (response.ok && owner()?.id === oathbreaker.id) {
                step.results = await response.json();
            }
        } finally {
            step.loading = false;
        }
    };
    /** Debounce the spell search input — waits 750ms after the last keystroke before fetching. */
    watch(
        () => step.query,
        value => {
            if (step.timer) clearTimeout(step.timer);
            step.timer = setTimeout(() => fetchSpells(value), 750);
        }
    );
    /** Focus the spell input once its Oathbreaker is picked. */
    watch(owner, async card => {
        if (card) await focusSpellStep(step);
    });
    return step;
};

/** Focus a spell step's search input. */
const focusSpellStep = async (step: SpellStep) => {
    await nextTick();
    document.getElementById(step.id)?.focus();
};
/** Forget a spell step's pick and search. */
const resetSpellStep = (step: SpellStep) => {
    step.selected = null;
    step.query = "";
    step.results = [];
};
/** Store a picked signature spell and clear the step's search state. */
const onSpellSelected = (step: SpellStep, card: CommanderResult) => {
    step.selected = card;
    step.query = "";
    step.results = [];
};
/** Clear a signature spell so the user can search again. */
const clearSpell = async (step: SpellStep) => {
    step.selected = null;
    await focusSpellStep(step);
};

/** The Oathbreaker's signature spell. */
const spellStep = makeSpellStep("oathbreaker_spell", () => selectedPW.value);

// ── The partner Oathbreaker ─────────────────────────────────────────────────

/** Planeswalkers that may share the command zone with the selected Oathbreaker. */
const partnerResults = ref<CommanderResult[]>([]);
/** True while the partner list is loading. */
const partnerLoading = ref(false);
/** The picked partner Oathbreaker, or null — the partner is optional. */
const selectedPartner = ref<CommanderResult | null>(null);
/** Whether the selected Oathbreaker has a partner ability at all. */
const canHavePartner = computed(() => !!selectedPW.value?.companion_type);

/** List every planeswalker that pairs with the selected Oathbreaker — no search needed. */
const fetchPartners = async () => {
    const oathbreaker = selectedPW.value;
    if (!oathbreaker?.companion_type) return;
    partnerLoading.value = true;
    try {
        const params = new URLSearchParams({
            format: props.format,
            type: "planeswalker",
            partner_of: oathbreaker.id,
            exclude: oathbreaker.id
        });
        const response = await fetch(`/api/oathbreaker?${params}`);
        // An answer about an Oathbreaker that has been replaced meanwhile is dropped.
        if (response.ok && selectedPW.value?.id === oathbreaker.id) {
            partnerResults.value = await response.json();
        }
    } finally {
        partnerLoading.value = false;
    }
};
watch(selectedPW, () => {
    partnerResults.value = [];
    fetchPartners();
});

/** Store the picked partner Oathbreaker. */
const onPartnerSelected = (card: CommanderResult) => {
    selectedPartner.value = card;
};
/** Drop the partner (and its spell), back to the list of partners to pick from. */
const clearPartner = () => {
    selectedPartner.value = null;
    fetchPartners();
};

/** The partner Oathbreaker's own signature spell. */
const partnerSpellStep = makeSpellStep("oathbreaker_partner_spell", () => selectedPartner.value);
watch(selectedPartner, () => resetSpellStep(partnerSpellStep));

/**
 * A spell step's results without the spell the other step picked: the two
 * Oathbreakers' signature spells are two different cards.
 */
const availableSpells = (step: SpellStep): CommanderResult[] => {
    const taken = (step === spellStep ? partnerSpellStep : spellStep).selected?.id;
    return step.results.filter(card => card.id !== taken);
};

/** What follows the Oathbreaker on screen, in order: a spell step, or the partner step. */
type Section =
    | { kind: "spell"; key: string; step: SpellStep; owner: CommanderResult; partner: boolean }
    | { kind: "partner"; key: string };
/**
 * Each Oathbreaker followed by its own signature spell: the Oathbreaker's
 * spell, the partner step (for a planeswalker with a partner ability), then
 * the partner's spell once a partner is picked.
 */
const sections = computed<Section[]>(() => {
    if (!selectedPW.value) return [];
    const list: Section[] = [
        { kind: "spell", key: spellStep.id, step: spellStep, owner: selectedPW.value, partner: false }
    ];
    if (canHavePartner.value) list.push({ kind: "partner", key: "partner" });
    if (selectedPartner.value) {
        list.push({
            kind: "spell",
            key: partnerSpellStep.id,
            step: partnerSpellStep,
            owner: selectedPartner.value,
            partner: true
        });
    }
    return list;
});

// ── Confirm ─────────────────────────────────────────────────────────────────

/** True while any API request is in flight. */
const processing = computed(
    () => loading.value || spellStep.loading || partnerLoading.value || partnerSpellStep.loading
);
/** True when the Oathbreaker and its spell are picked — and, beside a partner, the partner's own, other spell too. */
const canSubmit = computed(
    () =>
        !!selectedPW.value &&
        !!spellStep.selected &&
        (!selectedPartner.value ||
            (!!partnerSpellStep.selected && partnerSpellStep.selected.id !== spellStep.selected.id))
);

/** Emit the confirmed command zone and close the modal. */
const onConfirm = () => {
    if (!selectedPW.value || !spellStep.selected || !canSubmit.value) return;
    const partner = selectedPartner.value;
    emit("confirm", selectedPW.value, spellStep.selected, partner, partner ? partnerSpellStep.selected : null);
    emit("close");
};
</script>

<template>
    <modal @close="$emit('close')">
        <template #header>{{ $t("components.oathbreaker_picker.title") }}</template>
        <div class="form">
            <!-- The Oathbreaker, a planeswalker -->
            <template v-if="selectedPW">
                <form-group :label="$t('components.oathbreaker_picker.selected_planeswalker')">
                    <div class="commander-picker__commander commander-picker__commander--selected">
                        <show-commander-overview tooltip-container="#modal" :card="selectedPW" />
                    </div>
                </form-group>
                <form-group>
                    <button type="button" class="btn-default" @click="clearPW">
                        <icon name="register" />
                        {{ $t("components.oathbreaker_picker.change_planeswalker") }}
                    </button>
                </form-group>
            </template>
            <template v-else>
                <form-group
                    :label="$t('components.oathbreaker_picker.search_planeswalker')"
                    :required="true"
                    :validating="processing"
                    addon-icon="register"
                    for-id="oathbreaker_pw"
                >
                    <search-tokens-field>
                        <input
                            ref="planeswalkerInput"
                            v-model="pwQuery"
                            type="text"
                            name="oathbreaker_pw"
                            id="oathbreaker_pw"
                            class="form-input"
                            autocomplete="off"
                        />
                    </search-tokens-field>
                </form-group>
                <form-group>
                    <label class="rule0" for="include_rule0">
                        <checkbox ref-id="include_rule0" @change="rule0 = $event" />
                        {{ $t("components.oathbreaker_picker.include_rule0") }}
                    </label>
                </form-group>
                <search-syntax v-if="!pwResults.length" />
                <nav v-if="pwResults.length" class="commander-picker__wrapper">
                    <button
                        class="commander-picker__commander"
                        v-for="card in pwResults"
                        :key="card.id"
                        @click="onPWSelected(card)"
                    >
                        <show-commander-overview tooltip-container="#modal" :card="card" />
                    </button>
                </nav>
                <paragraph v-else-if="pwQuery.length >= 2 && !loading">
                    {{ $t("components.oathbreaker_picker.no_planeswalkers") }}
                </paragraph>
            </template>

            <template v-for="section in sections" :key="section.key">
                <!-- The partner Oathbreaker, for a planeswalker with a partner ability -->
                <template v-if="section.kind === 'partner'">
                    <template v-if="selectedPartner">
                        <form-group :label="$t('components.oathbreaker_picker.selected_partner')">
                            <div class="commander-picker__commander commander-picker__commander--selected">
                                <show-commander-overview tooltip-container="#modal" :card="selectedPartner" />
                            </div>
                        </form-group>
                        <form-group>
                            <button type="button" class="btn-default" @click="clearPartner">
                                <icon name="partner" />
                                {{ $t("components.oathbreaker_picker.change_partner") }}
                            </button>
                        </form-group>
                    </template>
                    <nav v-else-if="partnerResults.length" class="commander-picker__wrapper">
                        <div class="commander-picker__heading">
                            <span>{{ $t("components.oathbreaker_picker.partner_select") }}</span>
                            <span>{{ $t("components.commander_picker.color_identity") }}</span>
                        </div>
                        <button
                            class="commander-picker__commander"
                            v-for="card in partnerResults"
                            :key="card.id"
                            @click="onPartnerSelected(card)"
                        >
                            <show-commander-overview tooltip-container="#modal" :card="card" />
                        </button>
                    </nav>
                    <paragraph v-else-if="!partnerLoading">
                        {{ $t("components.oathbreaker_picker.no_partners") }}
                    </paragraph>
                </template>
                <!-- A signature spell, inside its own Oathbreaker's colours -->
                <template v-else-if="section.step.selected">
                    <form-group
                        :label="
                            section.partner
                                ? $t('components.oathbreaker_picker.selected_partner_spell', {
                                      name: section.owner.name
                                  })
                                : $t('components.oathbreaker_picker.selected_spell')
                        "
                    >
                        <div class="commander-picker__commander commander-picker__commander--selected">
                            <show-commander-overview tooltip-container="#modal" :card="section.step.selected" />
                        </div>
                    </form-group>
                    <form-group>
                        <button type="button" class="btn-default" @click="clearSpell(section.step)">
                            <icon name="spell" />
                            {{
                                section.partner
                                    ? $t("components.oathbreaker_picker.change_partner_spell", {
                                          name: section.owner.name
                                      })
                                    : $t("components.oathbreaker_picker.change_spell")
                            }}
                        </button>
                    </form-group>
                </template>
                <template v-else>
                    <form-group
                        :label="
                            section.partner
                                ? $t('components.oathbreaker_picker.search_partner_spell', { name: section.owner.name })
                                : $t('components.oathbreaker_picker.search_spell')
                        "
                        :required="true"
                        :validating="section.step.loading"
                        addon-icon="spell"
                        :for-id="section.step.id"
                    >
                        <search-tokens-field>
                            <input
                                v-model="section.step.query"
                                type="text"
                                :name="section.step.id"
                                :id="section.step.id"
                                class="form-input"
                                autocomplete="off"
                            />
                        </search-tokens-field>
                    </form-group>
                    <nav v-if="availableSpells(section.step).length" class="commander-picker__wrapper">
                        <button
                            class="commander-picker__commander"
                            v-for="card in availableSpells(section.step)"
                            :key="card.id"
                            @click="onSpellSelected(section.step, card)"
                        >
                            <show-commander-overview tooltip-container="#modal" :card="card" />
                        </button>
                    </nav>
                    <paragraph v-else-if="section.step.query.length >= 2 && !section.step.loading">
                        {{ $t("components.oathbreaker_picker.no_spells") }}
                    </paragraph>
                </template>
            </template>
        </div>
        <template #footer>
            <button type="button" class="btn-primary" :disabled="!canSubmit" @click="onConfirm">
                <icon name="save" />
                {{ $t("components.oathbreaker_picker.confirm") }}
            </button>
        </template>
    </modal>
</template>

<style lang="scss" scoped>
.rule0 {
    display: flex;
    align-items: center;

    gap: 1rem;
}
</style>
