// @vitest-environment node
import { beforeEach, describe, expect, it } from "vitest";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import { postJson } from "../postJson.ts";

const t = (key: string) => `t:${key}`;
let http: FetchMock;

beforeEach(() => {
    http = installFetchMock();
});

describe("postJson", () => {
    it("sends the body as JSON with the CSRF token and hands back the answer", async () => {
        http.json("/import", { redirect: "/report" });

        const result = await postJson<{ redirect: string }>("/import", { source: "cantrip" }, "token", t);

        expect(result).toEqual({ ok: true, data: { redirect: "/report" } });
        const call = http.lastCall("/import");
        expect(call?.method).toBe("POST");
        expect(call?.body).toEqual({ source: "cantrip" });
        expect(call?.headers["X-CSRF-TOKEN"]).toBe("token");
        expect(call?.headers["Accept"]).toBe("application/json");
    });

    it("flattens a 422 to the first message per field, the first of them as the message", async () => {
        http.json(
            "/import",
            {
                message: "The source is invalid. (and 1 more error)",
                errors: { source: ["Bad source.", "x"], filename: ["Gone."] }
            },
            422
        );

        const result = await postJson("/import", {}, "token", t);

        expect(result).toEqual({
            ok: false,
            errors: { source: "Bad source.", filename: "Gone." },
            message: "Bad source."
        });
    });

    it.each([
        [419, "t:toast.request.session_expired"],
        [429, "t:toast.request.too_many_attempts"],
        [500, "t:toast.request.failed"]
    ])("names a %i by its status", async (status, message) => {
        http.status("/import", status);

        expect(await postJson("/import", {}, "token", t)).toEqual({ ok: false, errors: {}, message });
    });

    it("reads a dropped connection and an answer that is no JSON as failures", async () => {
        http.reject("/import");
        expect(await postJson("/import", {}, "token", t)).toMatchObject({
            ok: false,
            message: "t:toast.request.failed"
        });

        http.malformed("/import", 200);
        expect(await postJson("/import", {}, "token", t)).toMatchObject({
            ok: false,
            message: "t:toast.request.failed"
        });
    });
});
