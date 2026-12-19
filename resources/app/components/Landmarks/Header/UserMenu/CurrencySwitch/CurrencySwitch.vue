<script setup lang="ts">
import { usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import CurrencySwitchItem from "./CurrencySwitchItem.vue";
const page = usePage();
const currency = computed(() => page.props.currency as string);
const supportedCurrencies = computed(() => page.props.supportedCurrencies as string[]);
const emit = defineEmits(["close"]);
const { t } = useI18n();
</script>

<template>
    <div class="menu-switch">
        <icon name="money" :size="1" />
        <nav
            class="menu-switch__nav"
            :aria-label="$t('header.currency.label')"
            v-tooltip="{ content: t('header.currency.label'), container: '#userMenu' }"
        >
            <currency-switch-item
                v-for="cur in supportedCurrencies"
                :key="cur"
                :currency="cur"
                :label="$t('header.currency.' + cur)"
                :selected="currency === cur"
                @close="emit('close')"
            />
        </nav>
    </div>
</template>
