import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import { setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { ApiAccess, ApiToken } from "Types/apiTokens.ts";
import DashboardApiTokens from "../DashboardApiTokens.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({ getI18n: () => ({ global: { t: (key: string) => `t:${key}` } }) }));

/*
 * The section's own behaviour, as opposed to its requests (useApiTokens.spec.ts):
 *
 * - the list never shows a token, only its name and last characters;
 * - making a token asks for the password only after the server did (423), and confirming makes
 *   the very token that was refused, by the name typed then;
 * - the token is shown once, in a dialog, and gone when it closes;
 * - the form is not offered where the server would refuse it — suspended, or the most tokens;
 * - deleting asks first, naming the token.
 */

const site: ApiToken = {
    id: "9d7c3b1e-0000-4000-8000-000000000001",
    name: "My deck site",
    hint: "aB3x",
    createdAt: "2026-12-20T10:00:00+00:00",
    lastUsedAt: null
};
const PLAIN = "cantrip_" + "x".repeat(36) + "Zz9q";
const ACCESS: ApiAccess = {
    suspendedAt: null,
    perMinute: 60,
    perDay: 120,
    maxTokens: 5,
    suspendAfterDays: 3,
    withinDays: 7
};

/** Responses served in order, per `METHOD url`. */
let answers: Record<string, (() => Response)[]>;
const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    const answer = answers[`${init.method ?? "GET"} ${url}`]?.shift();
    if (!answer) throw new Error(`unexpected request ${init.method} ${url}`);
    return answer();
});
/** The requests made so far, as `METHOD url`. */
const requests = (): string[] =>
    fetchMock.mock.calls.map(([url, init]) => `${(init as RequestInit).method ?? "GET"} ${url}`);
/** The bodies sent so far, parsed. */
const bodies = (): unknown[] => fetchMock.mock.calls.map(([, init]) => JSON.parse(String((init as RequestInit).body)));

/** Mount the section with the given tokens and standing. */
const section = (tokens: ApiToken[] = [], access: Partial<ApiAccess> = {}) => {
    setPageProps({
        csrfToken: "token",
        apiTokens: tokens,
        apiAccess: { ...ACCESS, ...access },
        passwordConfirmSeconds: 10800
    });

    return mount(DashboardApiTokens, { attachTo: document.body });
};

/** Type a name and submit the form. */
const make = async (wrapper: ReturnType<typeof section>, name: string): Promise<void> => {
    await wrapper.find("#api-token-name").setValue(name);
    await wrapper.find("form").trigger("submit");
    await flushPromises();
};

/** Type a password into the prompt and submit it. */
const submitPassword = async (password: string): Promise<void> => {
    const field = document.querySelector("#password-confirm") as HTMLInputElement;
    field.value = password;
    field.dispatchEvent(new Event("input"));
    (document.querySelector("#password-confirm-form") as HTMLFormElement).dispatchEvent(
        new Event("submit", { cancelable: true })
    );
    await flushPromises();
};

/** The created dialog's token field, if it is open. */
const shownToken = (): HTMLInputElement | null => document.querySelector("#api-token-value");

describe("DashboardApiTokens", () => {
    beforeEach(() => {
        const { activeToasts, removeToast } = useToast();
        [...activeToasts.value].forEach(toast => removeToast(toast.id));
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        answers = {};
        setTestMessages({
            de: {
                pages: {
                    dashboard: {
                        api_tokens: {
                            hint: "cantrip_…{hint}",
                            last_used: "Zuletzt benutzt: {date}",
                            never_used: "noch nie",
                            limits: "{perMinute} pro Minute, {perDay} pro Tag, {days} Tage in {within}",
                            full: "Höchstens {max} Tokens.",
                            remove_label: "API-Token „{name}“ löschen",
                            delete_modal: { intro: "Möchtest du „{name}“ löschen?" }
                        }
                    }
                }
            }
        });
    });

    it("lists each token by name and last characters, never more of it", () => {
        const wrapper = section([site]);

        const row = wrapper.find(".api-tokens__row");
        expect(row.text()).toContain("My deck site");
        expect(row.text()).toContain("cantrip_…aB3x");
        expect(row.text()).toContain("Zuletzt benutzt: noch nie");
        expect(row.find("button").attributes("aria-label")).toBe("API-Token „My deck site“ löschen");
    });

    it("names the limits the server sent", () => {
        expect(section([], { perMinute: 61, perDay: 121, suspendAfterDays: 4, withinDays: 8 }).text()).toContain(
            "61 pro Minute, 121 pro Tag, 4 Tage in 8"
        );
    });

    it("makes a token and shows it once, in a dialog, until it is closed", async () => {
        answers = {
            "POST /user/api-tokens": [
                () => new Response(JSON.stringify({ token: { ...site, hint: "Zz9q" }, plain: PLAIN }), { status: 201 })
            ]
        };
        const wrapper = section();

        await make(wrapper, "  My deck site  ");

        expect(bodies()).toEqual([{ name: "My deck site" }]);
        expect(shownToken()?.value).toBe(PLAIN);
        // The field is emptied for the next token.
        expect((wrapper.find("#api-token-name").element as HTMLInputElement).value).toBe("");

        const done = [...document.querySelectorAll("button")].find(button =>
            button.textContent?.includes("pages.dashboard.api_tokens.created_modal.done")
        );
        done!.click();
        await flushPromises();
        expect(shownToken()).toBeNull();
        expect(document.body.textContent).not.toContain(PLAIN);
    });

    it("asks for the password only after the server did, then makes the token by the name typed", async () => {
        answers = {
            "POST /user/api-tokens": [
                () => new Response("{}", { status: 423 }),
                () => new Response(JSON.stringify({ token: site, plain: PLAIN }), { status: 201 })
            ],
            "POST /confirm-password": [() => new Response(null, { status: 201 })]
        };
        const wrapper = section();

        await make(wrapper, "My deck site");
        expect(document.querySelector("#password-confirm")).not.toBeNull();
        expect(shownToken()).toBeNull();

        // Typing on behind the prompt changes nothing about the token it makes.
        await wrapper.find("#api-token-name").setValue("Something else");
        await submitPassword("passwort");

        expect(requests()).toStrictEqual(["POST /user/api-tokens", "POST /confirm-password", "POST /user/api-tokens"]);
        expect(bodies()[2]).toEqual({ name: "My deck site" });
        expect(document.querySelector("#password-confirm")).toBeNull();
        expect(shownToken()?.value).toBe(PLAIN);
    });

    it("shows a refused name's message under the field", async () => {
        answers = {
            "POST /user/api-tokens": [
                () => new Response(JSON.stringify({ errors: { name: ["Zu lang."] } }), { status: 422 })
            ]
        };
        const wrapper = section();

        await make(wrapper, "My deck site");

        expect(wrapper.text()).toContain("Zu lang.");
        expect(shownToken()).toBeNull();
    });

    it("offers no form while the account's API access is suspended, and says why", () => {
        const wrapper = section([site], { suspendedAt: "2026-12-19T08:00:00+00:00" });

        expect(wrapper.find("#api-token-name").exists()).toBe(false);
        expect(wrapper.text()).toContain("pages.dashboard.api_tokens.suspended");
        // Its tokens can still be deleted.
        expect(wrapper.find(".api-tokens__row button").exists()).toBe(true);
    });

    it("offers no form while the account holds the most tokens it may, and says why", () => {
        const wrapper = section([site, { ...site, id: "2" }], { maxTokens: 2 });

        expect(wrapper.find("#api-token-name").exists()).toBe(false);
        expect(wrapper.text()).toContain("Höchstens 2 Tokens.");
        expect(section([site], { maxTokens: 2 }).find("#api-token-name").exists()).toBe(true);
    });

    it("asks before deleting, naming the token, and deletes only once confirmed", async () => {
        answers = { [`DELETE /user/api-tokens/${site.id}`]: [() => new Response(null, { status: 204 })] };
        const wrapper = section([site]);

        await wrapper.find(".api-tokens__row button").trigger("click");
        expect(document.body.textContent).toContain("Möchtest du „My deck site“ löschen?");
        expect(requests()).toStrictEqual([]);

        const confirm = [...document.querySelectorAll("button")].find(button =>
            button.textContent?.includes("pages.dashboard.api_tokens.delete_modal.confirm")
        );
        confirm!.click();
        await flushPromises();

        expect(requests()).toStrictEqual([`DELETE /user/api-tokens/${site.id}`]);
    });
});
