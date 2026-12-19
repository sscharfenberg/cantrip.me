import type { Type as FlashType } from "Components/UI/FlashMessage.vue";

export {};

declare module "@inertiajs/core" {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: {
                user: {
                    id: number;
                    name: string;
                    email: string;
                    deck_view_default: "text" | "cards";
                    deck_sort_default: "mana" | "name";
                    collection_integration_enabled: boolean;
                    deck_alert_mails: boolean;
                } | null;
            };
            locale: string;
            supportedLocales: string[];
            supportedDeckViews: ("text" | "cards")[];
            supportedDeckSorts: ("mana" | "name")[];
            // Fortify's feature flags (config/fortify.php, shared by HandleInertiaRequests):
            // they gate the guest-only links, the login page's passkey button and the
            // dashboard's passkey section.
            features: {
                registration: boolean;
                resetPasswords: boolean;
                emailVerification: boolean;
                passkeys: boolean;
            };
            // Session flash, bridged into the toast (ToastContainer.vue). `duration` is the
            // toast's own length in ms (null: the default); `action` an optional link drawn
            // inside it — the passkey offer after a password sign-in (OffersPasskey).
            flash: {
                message: string;
                type: FlashType;
                duration: number | null;
                action: { label: string; href: string } | null;
                nonce: string | null;
            };
        };
    }
}
