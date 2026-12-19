import type * as SimpleWebAuthn from "@simplewebauthn/browser";
import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import { setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { Passkey } from "Types/passkeys.ts";
import DashboardPasskeys from "../DashboardPasskeys.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({ getI18n: () => ({ global: { t: (key: string) => `t:${key}` } }) }));

/*
 * The section's own behaviour, as opposed to its requests (usePasskeyManagement.spec.ts):
 *
 * - the challenge is fetched on MOUNT, so "add" reaches the browser's dialog with nothing
 *   awaited (Safari's gesture rule — usePasskeyManagement);
 * - the password prompt is a DETOUR — it opens only when the server answered 423, and
 *   confirming runs the very action that was refused, without a second press of "add";
 * - a browser that cannot make a passkey gets a sentence instead of a button that cannot work,
 *   but still its list, because a passkey made elsewhere can be renamed or removed from here;
 * - removing asks first, and the question names the passkey and says the password still works.
 *
 * The real modal, its focus and the browser's own passkey dialog belong to Playwright.
 */

const webauthn = vi.hoisted(() => ({
    browserSupportsWebAuthn: vi.fn(() => true),
    startRegistration: vi.fn(),
    sendSignal: vi.fn(() => Promise.resolve())
}));

vi.mock("@simplewebauthn/browser", async importOriginal => ({
    ...(await importOriginal<typeof SimpleWebAuthn>()),
    browserSupportsWebAuthn: webauthn.browserSupportsWebAuthn,
    startRegistration: webauthn.startRegistration,
    sendSignal: webauthn.sendSignal
}));

/** A passkey row as the dashboard receives it. */
const laptop: Passkey = {
    id: "p1",
    name: "Apple Passwords",
    credentialId: "cred-1",
    createdAt: "2026-12-19T10:00:00+00:00",
    lastUsedAt: null
};

/** Responses served in order, per `METHOD url`. */
let answers: Record<string, (() => Response)[]>;

const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    const queue = answers[`${init.method ?? "GET"} ${url}`];
    const answer = queue?.shift();
    if (!answer) throw new Error(`unexpected request ${init.method} ${url}`);
    return answer();
});

/** The requests made so far, as `METHOD url`. */
const requests = (): string[] =>
    fetchMock.mock.calls.map(([url, init]) => `${(init as RequestInit).method ?? "GET"} ${url}`);

/** Mount the section with the given passkeys, for a user with or without two-factor. */
const section = (passkeys: Passkey[] = [], twoFactorEnabled = false) => {
    setPageProps({
        csrfToken: "token",
        features: { passkeys: true },
        twoFactorEnabled,
        passkeys,
        passkeyAccount: { rpId: "cantrip.test", userId: "dXNlcg", name: "Ada", displayName: "Ada" },
        passwordConfirmSeconds: 10800
    });

    return mount(DashboardPasskeys, { attachTo: document.body });
};

/** The add button, found by its label. */
const addButton = (wrapper: ReturnType<typeof section>) =>
    wrapper.findAll("button").find(button => button.text().includes("pages.dashboard.passkeys.add"));

/** Type a password into the prompt and submit it. */
const submitPassword = async (password: string): Promise<void> => {
    const field = document.querySelector("#passkey-password") as HTMLInputElement;
    field.value = password;
    field.dispatchEvent(new Event("input"));
    (document.querySelector("#passkey-password-form") as HTMLFormElement).dispatchEvent(
        new Event("submit", { cancelable: true })
    );
    await flushPromises();
};

describe("DashboardPasskeys", () => {
    beforeEach(() => {
        const { activeToasts, removeToast } = useToast();
        [...activeToasts.value].forEach(toast => removeToast(toast.id));
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        webauthn.browserSupportsWebAuthn.mockReturnValue(true);
        webauthn.startRegistration
            .mockReset()
            .mockResolvedValue({ id: "new", rawId: "new", type: "public-key", response: {} });
        webauthn.sendSignal.mockClear();
        answers = {};
        setTestMessages({
            de: {
                pages: {
                    dashboard: {
                        passkeys: {
                            last_used: "Zuletzt benutzt: {date}",
                            never_used: "noch nie",
                            remove_label: "Passkey „{name}“ entfernen",
                            delete_modal: { intro: "Möchtest du „{name}“ entfernen? Dein Passwort bleibt." },
                            password_modal: { intro: "Danach fragen wir {duration} lang nicht mehr." }
                        }
                    }
                }
            }
        });
    });

    it("lists the user's passkeys, saying when each was last used — never, too", () => {
        const wrapper = section([laptop]);

        const row = wrapper.find(".passkeys__row");
        expect(row.text()).toContain("Apple Passwords");
        expect(row.text()).toContain("Zuletzt benutzt: noch nie");
    });

    it("tells a user with two-factor that a passkey sign-in asks for no code", () => {
        expect(section([], true).text()).toContain("pages.dashboard.passkeys.two_factor");
        expect(section([], false).text()).not.toContain("pages.dashboard.passkeys.two_factor");
    });

    it("fetches the challenge on mount, so the press goes straight to the browser's dialog", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response(JSON.stringify({ options: { challenge: "c1" } }))]
        };
        const wrapper = section();
        await flushPromises();
        expect(requests()).toStrictEqual(["GET /user/passkeys/options"]);

        // Not awaited: the dialog must be asked for inside the click's own dispatch.
        void addButton(wrapper)!.trigger("click");

        expect(webauthn.startRegistration).toHaveBeenCalledWith({ optionsJSON: { challenge: "c1" } });
    });

    it("tells the password manager the account's current name once there are passkeys", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response(JSON.stringify({ options: { challenge: "c1" } }))]
        };
        section([laptop]);
        await flushPromises();

        expect(webauthn.sendSignal).toHaveBeenCalledWith(
            expect.objectContaining({ signalName: "currentUserDetails", userName: "Ada" })
        );
    });

    it("asks for the password only after the server did, then runs the same add", async () => {
        answers = {
            "GET /user/passkeys/options": [
                () => new Response("{}", { status: 423 }),
                () => new Response(JSON.stringify({ options: { challenge: "c1" } })),
                () => new Response(JSON.stringify({ options: { challenge: "c2" } }))
            ],
            "POST /confirm-password": [() => new Response(null, { status: 201 })],
            "POST /user/passkeys": [
                () => new Response(JSON.stringify({ id: "p-new", name: "Passkey" }), { status: 201 })
            ]
        };
        const wrapper = section();
        await flushPromises();
        expect(document.querySelector("#passkey-password")).toBeNull();

        await addButton(wrapper)!.trigger("click");
        await flushPromises();

        // The detour: the prompt is up — straight from the mount's 423, with no request of its
        // own — and nothing has asked the browser for a passkey yet.
        expect(document.querySelector("#passkey-password")).not.toBeNull();
        expect(requests()).toStrictEqual(["GET /user/passkeys/options"]);
        expect(webauthn.startRegistration).not.toHaveBeenCalled();
        // …and it says for how long it will not ask again — the server's setting, in words.
        expect(document.body.textContent).toContain("Danach fragen wir 3 Stunden lang nicht mehr.");

        await submitPassword("passwort");

        expect(requests()).toStrictEqual([
            "GET /user/passkeys/options",
            "POST /confirm-password",
            "GET /user/passkeys/options",
            "POST /user/passkeys",
            // The next press's challenge, ready before it.
            "GET /user/passkeys/options"
        ]);
        expect(webauthn.startRegistration).toHaveBeenCalledExactlyOnceWith({ optionsJSON: { challenge: "c1" } });
        expect(document.querySelector("#passkey-password")).toBeNull();
    });

    it("keeps the prompt open with the server's message when the password is wrong", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response("{}", { status: 423 })],
            "POST /confirm-password": [
                () => new Response(JSON.stringify({ errors: { password: ["Falsches Passwort."] } }), { status: 422 })
            ]
        };
        const wrapper = section();
        await flushPromises();
        await addButton(wrapper)!.trigger("click");
        await flushPromises();

        await submitPassword("falsch");

        expect(document.querySelector("#passkey-password")).not.toBeNull();
        expect(document.body.textContent).toContain("Falsches Passwort.");
        expect(webauthn.startRegistration).not.toHaveBeenCalled();
    });

    it("asks before removing, naming the passkey and saying the password still works", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response(JSON.stringify({ options: { challenge: "c1" } }))]
        };
        const wrapper = section([laptop]);
        await flushPromises();

        await wrapper.find('[aria-label="Passkey „Apple Passwords“ entfernen"]').trigger("click");

        expect(document.body.textContent).toContain("Möchtest du „Apple Passwords“ entfernen? Dein Passwort bleibt.");
        // Only the mount's challenge — asking sends nothing.
        expect(requests()).toStrictEqual(["GET /user/passkeys/options"]);
    });

    it("offers a sentence instead of the button where the browser cannot make a passkey", async () => {
        webauthn.browserSupportsWebAuthn.mockReturnValue(false);
        const wrapper = section([laptop]);
        await flushPromises();

        expect(addButton(wrapper)).toBeUndefined();
        // …and fetches no challenge it could never use.
        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain("pages.dashboard.passkeys.unsupported");
        // …and the list, because a passkey made elsewhere can still be renamed or removed here.
        expect(wrapper.find(".passkeys__row").exists()).toBe(true);
    });
});
