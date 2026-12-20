<script setup lang="ts">
/**
 * The market prices, one row per market in its own currency: the nonfoil
 * price bare, the other finishes in brackets — "15,31 € (41,12 € Foil)". A
 * printing with no nonfoil price lists its finishes alone; a market without
 * any price for the printing is left out, and the section with it when
 * neither has one.
 */
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import { useFormatting } from "Composables/useFormatting";
import type { FinishPrices } from "Types/cardPreview";
const props = defineProps<{
    /** The printing's prices per market currency and finish. */
    prices: Record<"eur" | "usd", FinishPrices>;
}>();
const { t } = useI18n();
const { formatPrice } = useFormatting();
/** Each market and the currency it prices in. */
const MARKETS = [
    { key: "cardmarket", currency: "eur" },
    { key: "tcgplayer", currency: "usd" }
] as const;
/** The markets with a price, each with its listing. */
const marketPrices = computed(() =>
    MARKETS.flatMap(market => {
        const finishes = props.prices[market.currency];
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
    })
);
</script>

<template>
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
</template>
