<script setup lang="ts">
import { Head, usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import StickyNav from "Components/UI/StickyNav.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import DashboardApiTokens from "./ApiTokens/DashboardApiTokens.vue";
import DashboardCollectionIntegration from "./DashboardCollectionIntegration.vue";
import DashboardDeckAlertMails from "./DashboardDeckAlertMails.vue";
import DashboardDeckSort from "./DashboardDeckSort.vue";
import DashboardDeckView from "./DashboardDeckView.vue";
import DashboardPassword from "./DashboardPassword.vue";
import DashboardProfile from "./DashboardProfile.vue";
import DeleteAccount from "./Delete/DeleteAccount.vue";
import DashboardPasskeys from "./Passkeys/DashboardPasskeys.vue";
import DashboardSessions from "./Sessions/DashboardSessions.vue";
import TwoFactor from "./TwoFactor/TwoFactor.vue";
const { t } = useI18n();
const page = usePage();
/** Whether the passkey feature is on — its section and jump-link come and go together. */
const showPasskeys = computed<boolean>(() => page.props.features.passkeys === true);
/** Whether there are sessions to list — none without database sessions; section and jump-link together. */
const showSessions = computed<boolean>(() => ((page.props.sessions as unknown[] | undefined) ?? []).length > 0);
const navItems = computed(() => [
    { id: "passwordSection", label: t("pages.dashboard.password.link") },
    ...(showPasskeys.value ? [{ id: "passkeysSection", label: t("pages.dashboard.passkeys.link") }] : []),
    ...(showSessions.value ? [{ id: "sessionsSection", label: t("pages.dashboard.sessions.link") }] : []),
    { id: "profileSection", label: t("pages.dashboard.profile.link") },
    { id: "deckViewSection", label: t("pages.dashboard.deck_view.link") },
    { id: "deckSortSection", label: t("pages.dashboard.deck_sort.link") },
    { id: "collectionIntegrationSection", label: t("pages.dashboard.collection_integration.link") },
    { id: "deckAlertMailsSection", label: t("pages.dashboard.deck_alert_mails.link") },
    { id: "apiTokensSection", label: t("pages.dashboard.api_tokens.link") },
    { id: "2faSection", label: t("pages.dashboard.two_factor.link") },
    { id: "deleteSection", label: t("pages.dashboard.deletion.link") }
]);
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.dashboard.link" }]);
</script>

<template>
    <Head
        ><title>{{ $t("pages.dashboard.title") }}</title></Head
    >
    <headline>
        <icon name="user-settings" :size="3" />
        {{ $t("pages.dashboard.title") }}
    </headline>
    <sticky-nav :items="navItems" />
    <dashboard-password />
    <!-- Beside the password because both are ways in. -->
    <dashboard-passkeys v-if="showPasskeys" />
    <dashboard-sessions v-if="showSessions" />
    <dashboard-profile />
    <dashboard-deck-view />
    <dashboard-deck-sort />
    <dashboard-collection-integration />
    <dashboard-deck-alert-mails />
    <dashboard-api-tokens />
    <two-factor />
    <delete-account />
</template>
