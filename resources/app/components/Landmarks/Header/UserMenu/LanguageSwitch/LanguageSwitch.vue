<script setup lang="ts">
/******************************************************************************
 * LanguageSwitch
 * The language choice in the user menu, one line like the currency switch:
 * each supported locale (`supportedLocales`, shared by the server) as its
 * flag and code ("DE", "EN"), the current one marked. Its own name in its
 * own language (the endonym) is the tooltip and what a screen reader reads.
 *
 * Picking a locale loads its messages, switches vue-i18n in place and then
 * persists the choice (POST /lang/{locale}: the user's preference, or the
 * guest's session). No Inertia visit; the page re-renders reactively.
 *****************************************************************************/
import { usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import { getI18n, loadLocaleMessages, setI18nLanguage } from "@/i18n.ts";
import Icon from "Components/UI/Icon.vue";

const page = usePage();
const { locale: currentLocale } = useI18n();

/** The locales the app speaks, from the server. */
const supportedLocales = computed(() => page.props.supportedLocales);

/** Each language's own name — the same in every UI language. */
const ENDONYMS: Record<string, string> = { de: "Deutsch", en: "English" };
const endonym = (locale: string): string => ENDONYMS[locale] ?? locale;

/** The bundled flag of a locale (Vite rewrites the path at build). */
const flagSrc = (locale: string): string => new URL(`../../../../../assets/flags/${locale}.svg`, import.meta.url).href;

/** @emits close — dismiss the user menu after a switch. */
const emit = defineEmits<{ close: [] }>();

/** Switch to `locale` and persist it; the current locale does nothing. */
const onSelect = async (locale: string): Promise<void> => {
    if (currentLocale.value === locale) return;
    emit("close");

    const i18n = getI18n();
    await loadLocaleMessages(i18n, locale);
    setI18nLanguage(i18n, locale);

    await fetch(`/lang/${locale}`, {
        method: "POST",
        headers: {
            "Content-Type": "application/json",
            "X-CSRF-TOKEN": page.props.csrfToken as string,
            Accept: "application/json"
        }
    });
};
</script>

<template>
    <div class="menu-switch">
        <icon name="language" :size="1" />
        <nav class="menu-switch__nav" :aria-label="$t('header.lang.label')">
            <button
                v-for="locale in supportedLocales"
                :key="locale"
                type="button"
                class="menu-switch__item"
                :class="{ 'menu-switch__item--selected': currentLocale === locale }"
                :aria-current="currentLocale === locale ? 'true' : undefined"
                :aria-label="endonym(locale)"
                :lang="locale"
                v-tooltip="{ content: endonym(locale), container: '#userMenu' }"
                @click="onSelect(locale)"
            >
                <img class="flag small" :src="flagSrc(locale)" alt="" />
                {{ locale.toUpperCase() }}
            </button>
        </nav>
    </div>
</template>
