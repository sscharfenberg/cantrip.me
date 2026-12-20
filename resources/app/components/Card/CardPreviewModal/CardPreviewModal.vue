<script setup lang="ts">
/**
 * The card details: the card image with its links to Scryfall and EDHREC
 * below, beside the details, prices, the viewer's own copies and the Oracle
 * text; legalities and rulings underneath. Fetches its payload from the given
 * preview endpoint when it opens.
 */
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import CardFaceImage from "Components/Card/CardFaceImage.vue";
import CardLegalities from "Components/Card/CardLegalities.vue";
import CardRulings from "Components/Card/CardRulings.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import type { CardPreview } from "Types/cardPreview";
import type { DefaultCardImage } from "Types/defaultCardImage";
import CardPreviewCollection from "./CardPreviewCollection.vue";
import CardPreviewDetails from "./CardPreviewDetails.vue";
import CardPreviewLinks from "./CardPreviewLinks.vue";
import CardPreviewOracleText from "./CardPreviewOracleText.vue";
import CardPreviewPrices from "./CardPreviewPrices.vue";
/** @emits close — Fired when the modal should be dismissed. */
const emit = defineEmits<{ close: [] }>();
const props = defineProps<{
    /**
     * Endpoint to fetch the preview payload from. Either the card-stack
     * preview URL (`/collection/cardstack/{id}/preview`, includes
     * stack-only fields) or the deck-card preview URL
     * (`/cards/{defaultCardId}/preview`, card-level fields only).
     */
    previewUrl: string;
}>();
const { t } = useI18n();
/** True while the preview data is being fetched from the server. */
const loading = ref(true);
/** True when the fetch request failed. */
const error = ref(false);
/** Card preview data returned by the API, or null while loading / on error. */
const card = ref<CardPreview | null>(null);
/** The face the card image shows: 0 the front, 1 the back once turned. */
const shownFace = ref(0);
/** The face whose text to mark as the one shown: only a card whose image has two sides turns. */
const visibleFace = computed<number | null>(() => (card.value?.card_image_1 ? shownFace.value : null));
/** Map the API response to the shape expected by CardFaceImage. */
const faceImage = computed<DefaultCardImage | null>(() => {
    if (!card.value) return null;
    return {
        id: "",
        name: card.value.name,
        card_image_0: card.value.card_image_0,
        card_image_1: card.value.card_image_1,
        artist: card.value.artist,
        cn: card.value.collector_number,
        owned: card.value.owned,
        finishes: card.value.finish ? [card.value.finish] : [],
        set: {
            name: card.value.set_name ?? "",
            code: card.value.set_code ?? "",
            path: card.value.set_path ?? null
        }
    };
});
/**
 * Fetch card preview data from the configured endpoint on mount.
 * Shows a loading spinner until the response arrives; sets the error
 * state if the request fails.
 */
onMounted(async () => {
    try {
        const response = await fetch(props.previewUrl, {
            headers: { Accept: "application/json" }
        });
        if (response.ok) {
            card.value = await response.json();
        } else {
            error.value = true;
        }
    } catch {
        error.value = true;
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ card?.name ?? t("components.card_preview.title") }}</template>
        <div v-if="loading" class="cardstack-preview__loading">
            <loading-spinner :size="4" :branded="true" />
            <p>{{ t("components.card_preview.loading") }}</p>
        </div>
        <div v-else-if="error" class="cardstack-preview__error">
            <icon name="error" :size="2" />
            <p>{{ t("components.card_preview.error") }}</p>
        </div>
        <div v-else-if="card" class="cardstack-preview">
            <div class="cardstack-preview__card">
                <card-face-image
                    v-if="faceImage?.card_image_0"
                    :card="faceImage"
                    tooltip-container="#modal-body"
                    @flip="flipped => (shownFace = flipped ? 1 : 0)"
                />
                <card-preview-links :scryfall-uri="card.scryfall_uri" :edhrec-uri="card.edhrec_uri" />
            </div>
            <div class="col">
                <card-preview-details :card="card" />
                <card-preview-prices v-if="card.prices" :prices="card.prices" />
                <card-preview-collection v-if="card.collection" :collection="card.collection" />
                <card-preview-oracle-text
                    v-if="card.oracle_text?.length"
                    :faces="card.oracle_text"
                    :symbols="card.symbols ?? {}"
                    :visible-face="visibleFace"
                />
            </div>
        </div>
        <div v-if="card && (card.legalities.length || card.rulings.length)" class="cardstack-preview__meta">
            <card-legalities v-if="card.legalities.length" :legalities="card.legalities" />
            <card-rulings v-if="card.rulings.length" :rulings="card.rulings" />
        </div>
    </modal>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/mixins" as m;
@use "Abstracts/sizes" as s;

:deep(.modal-dialog__content) {
    @include m.mq("landscape") {
        min-width: map.get(s.$components, "modal", "max-width");
    }
}

:deep(.cardstack-preview__collection h4) {
    margin-top: 1rem;
}
</style>

<style lang="scss">
// make the set image in the modal work in dark and light mode.
// dark mode needs the (black filled svg) image reverted so it is visible.
@use "Abstracts/mixins" as m;

@include m.theme-dark(".cardstack-preview__set img, .cardstack-preview__copies-set") {
    filter: invert(1);
}
</style>
