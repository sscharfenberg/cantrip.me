// @vitest-environment node

import { WebAuthnError } from "@simplewebauthn/browser";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ceremonyFailure, passkeyRequest, validationErrors } from "../passkeys.ts";

/*
 * The two passkey surfaces share these: the sorting of a failed ceremony (which decides whether
 * the user is told anything at all) and the request shape every passkey endpoint depends on.
 * `Accept: application/json` is the load-bearing header — without it `password.confirm`
 * redirects instead of answering 423, and the dashboard's password prompt never opens.
 */

/** A DOMException-shaped error with the given name, as a browser rejects a ceremony with. */
const domError = (name: string): Error => Object.assign(new Error(name), { name });

describe("ceremonyFailure", () => {
    it("reads a closed dialog, a timeout and a replaced ceremony as the user's own choice", () => {
        expect(ceremonyFailure(domError("NotAllowedError"))).toBe("cancelled");
        expect(ceremonyFailure(domError("AbortError"))).toBe("cancelled");
        expect(
            ceremonyFailure(new WebAuthnError({ message: "aborted", code: "ERROR_CEREMONY_ABORTED", cause: domError("AbortError") }))
        ).toBe("cancelled");
    });

    it("recognises a password manager that already holds a passkey for this account", () => {
        expect(
            ceremonyFailure(
                new WebAuthnError({
                    message: "already registered",
                    code: "ERROR_AUTHENTICATOR_PREVIOUSLY_REGISTERED",
                    cause: domError("InvalidStateError")
                })
            )
        ).toBe("exists");
        expect(ceremonyFailure(domError("InvalidStateError"))).toBe("exists");
    });

    it("calls everything else a failure", () => {
        expect(ceremonyFailure(domError("SecurityError"))).toBe("failed");
        expect(ceremonyFailure(new TypeError("boom"))).toBe("failed");
        expect(ceremonyFailure("not even an error")).toBe("failed");
    });
});

describe("passkeyRequest", () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it("asks for JSON, sends the CSRF token, and stays on this origin's cookies", async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response("{}"));
        vi.stubGlobal("fetch", fetchMock);

        await passkeyRequest("/user/passkeys", "csrf-123", { method: "POST", body: { credential: { id: "x" } } });

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe("/user/passkeys");
        expect(init).toMatchObject({
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-CSRF-TOKEN": "csrf-123",
                "Content-Type": "application/json"
            }
        });
        expect(JSON.parse(init.body)).toStrictEqual({ credential: { id: "x" } });
    });

    it("sends a GET with no body and no content type", async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response("{}"));
        vi.stubGlobal("fetch", fetchMock);

        await passkeyRequest("/passkeys/login/options", "csrf-123");

        const [, init] = fetchMock.mock.calls[0];
        expect(init.method).toBe("GET");
        expect(init.body).toBeUndefined();
        expect(init.headers["Content-Type"]).toBeUndefined();
    });
});

describe("validationErrors", () => {
    it("flattens Laravel's per-field arrays to their first message", async () => {
        const response = new Response(
            JSON.stringify({ errors: { unknown_credential: ["Nicht mehr hinterlegt.", "zweite"], name: "Pflicht" } })
        );

        expect(await validationErrors(response)).toStrictEqual({
            unknown_credential: "Nicht mehr hinterlegt.",
            name: "Pflicht"
        });
    });

    it("answers an empty object for a body that is not Laravel's shape", async () => {
        expect(await validationErrors(new Response("<html>"))).toStrictEqual({});
        expect(await validationErrors(new Response(JSON.stringify({ message: "nope" })))).toStrictEqual({});
    });
});
