<script setup lang="ts">
/******************************************************************************
 * Whether the nightly card data update mails the user what it changed under
 * their finished decks (bans in the deck's format, Game Changers). The
 * changes show on the decks page and the deck page either way. Off by
 * default.
 *****************************************************************************/
import { Form, usePage } from "@inertiajs/vue3";
import { ref } from "vue";
import FormGroup from "Components/Form/FormGroup.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import Switch from "Components/Form/Switch.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import Paragraph from "Components/UI/Paragraph.vue";

const enabled = ref<boolean>(usePage().props.auth.user?.deck_alert_mails === true);
</script>

<template>
    <headline :size="3" anchor-id="deckAlertMailsSection">
        <icon name="mail" />
        {{ $t("pages.dashboard.deck_alert_mails.headline") }}
    </headline>
    <Form
        action="/deck-alert-mails"
        method="post"
        class="form"
        :options="{ preserveScroll: true }"
        #default="{ processing }"
    >
        <form-legend :items="[{ slot: 'intro', icon: 'info' }]">
            <template #intro>{{ $t("pages.dashboard.deck_alert_mails.intro") }}</template>
        </form-legend>
        <form-group for-id="deck_alert_mails_switch" :label="$t('pages.dashboard.deck_alert_mails.toggle_label')">
            <template #addon>
                <Switch
                    ref-id="deck_alert_mails_switch"
                    :label="$t('pages.dashboard.deck_alert_mails.toggle_label')"
                    :checked-initially="enabled"
                    @change="enabled = $event"
                />
            </template>
            <template #text>
                <paragraph>{{ $t("pages.dashboard.deck_alert_mails.help") }}</paragraph>
            </template>
        </form-group>
        <input type="hidden" name="deck_alert_mails" :value="enabled ? '1' : '0'" />
        <form-group>
            <button type="submit" class="btn-default" :disabled="processing">
                <icon name="save" />
                {{ $t("pages.dashboard.deck_alert_mails.submit") }}
                <loading-spinner v-if="processing" :size="2" />
            </button>
        </form-group>
    </Form>
</template>

<style scoped lang="scss">
.form {
    margin: 1em 0;
}
</style>
