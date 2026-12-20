<script setup lang="ts">
/**
 * The card details as a list of terms: a card stack's amount, condition,
 * finish and language, the printing's flavor name and set, the mana the card
 * produces, its EDHREC rank, the Game Changer, mass land denial and proxy
 * badges, the prices, a stack's dates and the decks that claim it. Every row
 * shows only when the payload carries its value: the stack fields come with
 * the card stack preview alone.
 */
import { useI18n } from "vue-i18n";
import GameChangerBadge from "Components/Card/Badges/GameChangerBadge.vue";
import MassLandDenialBadge from "Components/Card/Badges/MassLandDenialBadge.vue";
import ProxyBadge from "Components/Card/Badges/ProxyBadge.vue";
import ManaCost from "Components/Card/ManaCost.vue";
import CardStackClaimBadge from "Components/Collection/CardStackClaimBadge.vue";
import { useFormatting } from "Composables/useFormatting";
import type { CardPreview } from "Types/cardPreview";
defineProps<{
    /** The preview payload. */
    card: CardPreview;
}>();
const { t } = useI18n();
const { formatPrice, formatDateTime, formatDecimals } = useFormatting();
/** Resolve the flag image URL for a given language code. */
const flagSrc = (lang: string): string => new URL(`../../../assets/flags/${lang}.svg`, import.meta.url).href;
</script>

<template>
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
</template>
