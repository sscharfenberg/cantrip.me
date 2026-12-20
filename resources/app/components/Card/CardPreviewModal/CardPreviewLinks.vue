<script setup lang="ts">
/** The card on other sites, as buttons one under the other below the card image, each with the site's logo: Scryfall, and EDHREC where it has the card. */
import Icon from "Components/UI/Icon.vue";
import ScryfallLogo from "Components/UI/ScryfallLogo.vue";
defineProps<{
    /** The card on Scryfall, or null. */
    scryfallUri: string | null;
    /** The card on EDHREC, as Scryfall links it, or null. */
    edhrecUri: string | null;
}>();
</script>

<template>
    <div v-if="scryfallUri || edhrecUri" class="cardstack-preview__links">
        <a v-if="scryfallUri" :href="scryfallUri" target="_blank" rel="noopener" class="btn-default">
            <scryfall-logo :size="0" />
            {{ $t("components.card_preview.scryfall") }}
        </a>
        <a v-if="edhrecUri" :href="edhrecUri" target="_blank" rel="noopener" class="btn-default">
            <icon name="edhrec" :size="0" />
            {{ $t("components.card_preview.edhrec") }}
        </a>
    </div>
</template>
