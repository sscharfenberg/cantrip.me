<script setup lang="ts">
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import GameChangerBadge from "Components/Card/Badges/GameChangerBadge.vue";
import MassLandDenialBadge from "Components/Card/Badges/MassLandDenialBadge.vue";
import ProxyBadge from "Components/Card/Badges/ProxyBadge.vue";
import CardFaceImage from "Components/Card/CardFaceImage.vue";
import CardImagePreview from "Components/Card/CardImagePreview.vue";
import CardLegalities from "Components/Card/CardLegalities.vue";
import CardRulings from "Components/Card/CardRulings.vue";
import ManaCost from "Components/Card/ManaCost.vue";
import CardStackClaimBadge from "Components/Collection/CardStackClaimBadge.vue";
import DeckCardCopiesBadge from "Components/Deck/DeckCardCopiesBadge.vue";
import Modal from "Components/Modal/Modal.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useFormatting } from "Composables/useFormatting";
import type { CardPreview, CollectionCopyKind } from "Types/cardPreview";
import type { DefaultCardImage } from "Types/defaultCardImage";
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
const { formatPrice, formatDateTime, formatDecimals } = useFormatting();
/** Resolve the flag image URL for a given language code. */
const flagSrc = (lang: string): string => new URL(`../../assets/flags/${lang}.svg`, import.meta.url).href;
/** True while the preview data is being fetched from the server. */
const loading = ref(true);
/** True when the fetch request failed. */
const error = ref(false);
/** Card preview data returned by the API, or null while loading / on error. */
const card = ref<CardPreview | null>(null);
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
 * The market prices, one row per market in its own currency: the nonfoil
 * price bare, the other finishes in brackets — "15,31 € (41,12 € Foil)". A
 * printing with no nonfoil price lists its finishes alone; a market without
 * any price for the printing is left out, and the section with it when
 * neither has one.
 */
const MARKETS = [
    { key: "cardmarket", currency: "eur" },
    { key: "tcgplayer", currency: "usd" }
] as const;
const marketPrices = computed(() => {
    const prices = card.value?.prices;
    if (!prices) return [];
    return MARKETS.flatMap(market => {
        const finishes = prices[market.currency];
        const others = (["foil", "etched"] as const)
            .filter(finish => finishes[finish] !== null)
            .map(finish =>
                t("components.card_preview.prices.finish", {
                    price: formatPrice(finishes[finish]!, market.currency),
                    finish: t(`enums.finishes.${finish}`)
                })
            )
            .join(", ");
        const nonfoil = finishes.nonfoil === null ? null : formatPrice(finishes.nonfoil, market.currency);
        if (nonfoil === null && others === "") return [];
        const listing = nonfoil === null ? others : others === "" ? nonfoil : `${nonfoil} (${others})`;
        return [{ ...market, listing }];
    });
});
/** One collection row's copies as the deck page's copy markers take them: foil, etched, proxy, language. */
const copiesOf = (entry: CollectionCopyKind & { amount: number }) => [
    { count: entry.amount, finish: entry.finish, language: entry.language, proxy: entry.proxy, claimed: false }
];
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
            <card-face-image v-if="faceImage?.card_image_0" :card="faceImage" tooltip-container="#modal-body" />
            <div class="col">
                <dl class="cardstack-preview__details">
                    <template v-if="card.amount">
                        <dt>{{ t("form.fields.qty") }}</dt>
                        <dd>{{ formatDecimals(card.amount) }}</dd>
                    </template>
                    <template v-if="card.condition">
                        <dt>{{ t("form.fields.condition") }}</dt>
                        <dd>{{ t("enums.conditions." + card.condition) }}</dd>
                    </template>
                    <template v-if="card.finish">
                        <dt>{{ t("form.fields.finish") }}</dt>
                        <dd>{{ t("enums.finishes." + card.finish) }}</dd>
                    </template>
                    <template v-if="card.language">
                        <dt>{{ t("form.fields.language") }}</dt>
                        <dd>
                            <img
                                :src="flagSrc(card.language)"
                                :alt="t('enums.card_languages.' + card.language)"
                                class="flag"
                                v-tooltip="{
                                    content: t('enums.card_languages.' + card.language),
                                    container: '#modal-body'
                                }"
                            />
                        </dd>
                    </template>
                    <template v-if="card.flavor_name">
                        <dt>{{ t("components.card_preview.flavor_name") }}</dt>
                        <dd class="cardstack-preview__flavor-name">{{ card.flavor_name }}</dd>
                    </template>
                    <template v-if="card.set_code && card.set_name && card.set_path">
                        <dt>{{ t("form.fields.set_name") }}</dt>
                        <dd class="cardstack-preview__set">
                            <img :src="card.set_path" :alt="`[${card.set_code.toUpperCase()}] ${card.set_name}`" />
                            [{{ card.set_code.toUpperCase() }}] {{ card.set_name }}
                        </dd>
                    </template>
                    <template v-if="card.produced_mana?.length">
                        <dt>{{ t("form.fields.produced_mana") }}</dt>
                        <dd>
                            <mana-cost :mana-cost="card.produced_mana.map(m => `{${m}}`).join('')" />
                        </dd>
                    </template>
                    <template v-if="card.edhrec_rank">
                        <dt>{{ t("components.card_preview.edhrec_rank") }}</dt>
                        <dd
                            v-tooltip="{
                                content: t('components.card_preview.edhrec_rank_hint'),
                                container: '#modal-body'
                            }"
                        >
                            #{{ formatDecimals(card.edhrec_rank) }}
                        </dd>
                    </template>
                    <template v-if="card.is_game_changer">
                        <dt></dt>
                        <dd class="cardstack-preview__flag">
                            <game-changer-badge :show-label="true" :fast-mana="card.is_fast_mana" />
                        </dd>
                    </template>
                    <template v-if="card.is_mld">
                        <dt></dt>
                        <dd class="cardstack-preview__flag">
                            <mass-land-denial-badge :show-label="true" />
                        </dd>
                    </template>
                    <template v-if="card.proxy">
                        <dt></dt>
                        <dd class="cardstack-preview__flag">
                            <proxy-badge :show-label="true" />
                        </dd>
                    </template>
                    <template v-if="card.finish !== undefined && card.price">
                        <dt>{{ t("form.fields.price") }}</dt>
                        <dd>{{ formatPrice(card.price) }}</dd>
                    </template>
                    <template v-if="card.amount && card.amount > 1 && card.total_price">
                        <dt>{{ t("components.card_preview.total_price", { amount: card.amount }) }}</dt>
                        <dd>{{ formatPrice(card.total_price) }}</dd>
                    </template>
                    <template v-if="card.created_at">
                        <dt>{{ t("form.fields.created_at") }}</dt>
                        <dd>{{ formatDateTime(card.created_at) }}</dd>
                    </template>
                    <template v-if="card.updated_at">
                        <dt>{{ t("form.fields.updated_at") }}</dt>
                        <dd>{{ formatDateTime(card.updated_at) }}</dd>
                    </template>
                    <template v-if="card.claims?.length">
                        <dt>{{ t("form.fields.claimed_by_deck") }}</dt>
                        <dd>
                            <card-stack-claim-badge :claims="card.claims" />
                        </dd>
                    </template>
                </dl>
                <div v-if="marketPrices.length" class="cardstack-preview__collection cardstack-preview__prices">
                    <headline :size="4">{{ t("components.card_preview.prices.title") }}</headline>
                    <dl class="cardstack-preview__details">
                        <template v-for="market in marketPrices" :key="market.key">
                            <dt
                                class="cardstack-preview__market"
                                v-tooltip="{
                                    content: t(`components.card_preview.prices.${market.key}`),
                                    container: '#modal-body'
                                }"
                            >
                                <icon :name="market.key" :size="1" />
                                <span aria-hidden="true">{{ market.currency.toUpperCase() }}</span>
                                <span class="sr-only">{{ t(`components.card_preview.prices.${market.key}`) }}</span>
                            </dt>
                            <dd>{{ market.listing }}</dd>
                        </template>
                    </dl>
                </div>
                <div v-if="card.collection?.same_printing.length" class="cardstack-preview__collection">
                    <headline :size="4">{{ t("components.card_preview.collection.same_printing") }}</headline>
                    <ul class="cardstack-preview__copies cardstack-preview__copies--same">
                        <li v-for="(entry, i) in card.collection.same_printing" :key="`same-${i}`">
                            <span class="cardstack-preview__copies-container">
                                <em v-if="!entry.container_name">
                                    {{ t("pages.collection.unsorted") }}
                                </em>
                                <template v-else>{{ entry.container_name }}</template>
                            </span>
                            <deck-card-copies-badge :copies="copiesOf(entry)" tooltip-container="#modal-body" />
                            <span class="cardstack-preview__copies-amount"> {{ formatDecimals(entry.amount) }}× </span>
                        </li>
                    </ul>
                </div>
                <div v-if="card.collection?.other_printings.length" class="cardstack-preview__collection">
                    <headline :size="4">{{ t("components.card_preview.collection.other_printings") }}</headline>
                    <ul class="cardstack-preview__copies cardstack-preview__copies--printings">
                        <li v-for="(entry, i) in card.collection.other_printings" :key="`other-${i}`">
                            <card-image-preview
                                v-if="entry.card_image_0"
                                :src="entry.card_image_0"
                                :alt="`[${entry.set_code?.toUpperCase()}] #${entry.collector_number}`"
                                :flavor-name="entry.flavor_name"
                                teleport-to="#modal-body"
                            >
                                <img
                                    :src="entry.card_image_0"
                                    :alt="`[${entry.set_code?.toUpperCase()}] #${entry.collector_number}`"
                                    class="cardstack-preview__copies-thumb"
                                    loading="lazy"
                                />
                            </card-image-preview>
                            <span class="cardstack-preview__copies-printing">
                                <img
                                    v-if="entry.set_path"
                                    :src="entry.set_path"
                                    :alt="`[${entry.set_code?.toUpperCase()}] ${entry.set_name}`"
                                    class="cardstack-preview__copies-set"
                                />
                                <span> [{{ entry.set_code?.toUpperCase() }}] #{{ entry.collector_number }} </span>
                            </span>
                            <span class="cardstack-preview__copies-container">
                                <em v-if="!entry.container_name">
                                    {{ t("pages.collection.unsorted") }}
                                </em>
                                <template v-else>{{ entry.container_name }}</template>
                            </span>
                            <deck-card-copies-badge :copies="copiesOf(entry)" tooltip-container="#modal-body" />
                            <span class="cardstack-preview__copies-amount"> {{ formatDecimals(entry.amount) }}× </span>
                        </li>
                    </ul>
                </div>

                <div v-if="card.scryfall_uri || card.edhrec_uri" class="cardstack-preview__links">
                    <a
                        v-if="card.scryfall_uri"
                        :href="card.scryfall_uri"
                        target="_blank"
                        rel="noopener"
                        class="btn-default"
                    >
                        <icon name="external-link" :size="0" />
                        {{ t("components.card_preview.scryfall") }}
                    </a>
                    <a
                        v-if="card.edhrec_uri"
                        :href="card.edhrec_uri"
                        target="_blank"
                        rel="noopener"
                        class="btn-default"
                    >
                        <icon name="edhrec" :size="0" />
                        {{ t("components.card_preview.edhrec") }}
                    </a>
                </div>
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

// CardImagePreview styles its trigger for a datatable cell — block-level with
// row padding and a pointer cursor. Here it wraps nothing but the thumbnail
// and has no click action, so strip all three. Has to live in a scoped block:
// the trigger's own styles are scoped and therefore unlayered, which always
// beats `styles/components/**` inside @layer components.
:deep(.cardstack-preview__copies--printings .card-preview__trigger) {
    display: flex;

    padding: 0;

    cursor: default;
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
