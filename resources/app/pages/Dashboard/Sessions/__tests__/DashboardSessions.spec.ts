import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { UserSession } from "Types/userSessions.ts";
import DashboardSessions from "../DashboardSessions.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({ getI18n: () => ({ global: { t: (key: string) => `t:${key}` } }) }));

/*
 * The section's own behaviour, as opposed to its requests (useSignedInDevices.spec.ts): this
 * device is marked and has no button, every other one does, and the password prompt is a DETOUR
 * — it opens only on a 423, and confirming runs the very sign-out that was refused.
 */

const thisLaptop: UserSession = {
    key: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    ipAddress: "198.51.100.1",
    userAgent: "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0",
    lastActiveAt: "2026-12-19T10:00:00+00:00",
    current: true
};
const phone: UserSession = {
    key: "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb",
    ipAddress: "203.0.113.7",
    userAgent: "Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1",
    lastActiveAt: "2026-12-19T09:00:00+00:00",
    current: false
};

/** Responses served in order, per `METHOD url`. */
let answers: Record<string, (() => Response)[]>;
const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    const answer = answers[`${init.method ?? "GET"} ${url}`]?.shift();
    if (!answer) throw new Error(`unexpected request ${init.method} ${url}`);
    return answer();
});
const status = (code: number) => () => new Response(code === 204 ? null : "{}", { status: code });
const requests = (): string[] =>
    fetchMock.mock.calls.map(([url, init]) => `${(init as RequestInit).method ?? "GET"} ${url}`);

const section = (sessions: UserSession[] = [thisLaptop, phone]) => {
    setPageProps({ csrfToken: "token", sessions, passwordConfirmSeconds: 10800 });
    return mount(DashboardSessions, { attachTo: document.body });
};

const submitPassword = async (password: string): Promise<void> => {
    const field = document.querySelector("#password-confirm") as HTMLInputElement;
    field.value = password;
    field.dispatchEvent(new Event("input"));
    (document.querySelector("#password-confirm-form") as HTMLFormElement).dispatchEvent(
        new Event("submit", { cancelable: true })
    );
    await flushPromises();
};

describe("DashboardSessions", () => {
    beforeEach(() => {
        const { activeToasts, removeToast } = useToast();
        [...activeToasts.value].forEach(toast => removeToast(toast.id));
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        answers = {};
    });

    it("names each device by its browser and system, marks this one and gives it no button", () => {
        setTestMessages({ de: { pages: { dashboard: { sessions: { device: "{browser} auf {os}" } } } } });
        const wrapper = section();
        const rows = wrapper.findAll(".sessions__row");

        expect(rows[0].find(".sessions__name").text()).toBe("Firefox 133 auf Windows");
        expect(rows[0].text()).toContain("pages.dashboard.sessions.this_device");
        expect(rows[0].find("button").exists()).toBe(false);
        expect(rows[1].find(".sessions__name").text()).toBe("Safari 18 auf iOS");
        expect(rows[1].text()).toContain("pages.dashboard.sessions.last_active");
        expect(rows[1].find("button").exists()).toBe(true);
    });

    it("signs out a device by its key", async () => {
        answers[`DELETE /user/sessions/${phone.key}`] = [status(204)];
        const wrapper = section();

        await wrapper.findAll(".sessions__row")[1].get("button").trigger("click");
        await flushPromises();

        expect(requests()).toEqual([`DELETE /user/sessions/${phone.key}`]);
        expect(routerMock.reload).toHaveBeenCalledWith({ only: ["sessions", "csrfToken"] });
    });

    it("asks for the password when the server does, then signs out everywhere else without a second press", async () => {
        answers["DELETE /user/sessions"] = [status(423), status(204)];
        answers["POST /confirm-password"] = [status(201)];
        const wrapper = section([thisLaptop]);

        const button = wrapper.findAll("button").find(b => b.text().includes("sign_out_others"))!;
        await button.trigger("click");
        await flushPromises();
        expect(document.querySelector("#password-confirm")).not.toBeNull();

        await submitPassword("secret");

        expect(requests()).toEqual(["DELETE /user/sessions", "POST /confirm-password", "DELETE /user/sessions"]);
        expect(document.querySelector("#password-confirm")).toBeNull();
        expect(useToast().activeToasts.value.map(toast => toast.message)).toEqual([
            "t:pages.dashboard.sessions.signed_out_others"
        ]);
    });

    it("drops the parked sign-out when the prompt is closed", async () => {
        answers["DELETE /user/sessions"] = [status(423)];
        const wrapper = section();

        await wrapper.findAll("button").find(b => b.text().includes("sign_out_others"))!.trigger("click");
        await flushPromises();
        wrapper.findComponent({ name: "PasswordConfirmModal" }).vm.$emit("close");
        await flushPromises();

        expect(document.querySelector("#password-confirm")).toBeNull();
        expect(requests()).toEqual(["DELETE /user/sessions"]);
    });
});
