import { generateKeyPairSync, randomBytes } from "node:crypto";
import type { CDPSession, Page } from "@playwright/test";
import { PASSKEY_ORIGIN, PASSKEY_USER } from "../support/environment";
import { expect, test } from "../support/test";

/******************************************************************************
 * A passkey's whole life, in a real browser with a virtual authenticator (Chromium's CDP
 * `WebAuthn` domain): offered after a password sign-in, added from the dashboard, renamed, used
 * to sign in, removed — and, at the end, a passkey the server never knew, offered anyway.
 *
 * WHY HERE AND NOT IN VITEST: every interesting step is the browser's. The ceremony's
 * challenge, origin and relying-party checks only mean something against a real
 * `navigator.credentials`; and the Signal API's effect — the password manager forgetting a
 * passkey — is visible only inside the authenticator, which CDP can read. Those two signals are
 * the last assertions: a removed passkey leaves the authenticator once the dashboard's list
 * reloads (`allAcceptedCredentials`, which also proves the user id the dashboard sends is the
 * one registration used), and an unknown one leaves it after the server refuses it
 * (`unknownCredential`).
 *
 * BOTH WAYS IN, EACH ON PURPOSE. The virtual authenticator answers the name field's autofill
 * request the moment the login page arms it — no click, where a user would pick the passkey
 * from the field's list — so opening `/login` with a passkey held IS the autofill sign-in. For
 * the button, the page is then told this browser has no passkey autofill (an init script, as on
 * a browser without it), which leaves the button the only way in; otherwise autofill would
 * finish first and the click would land on a page already done.
 *
 * WHY `localhost`: WebAuthn refuses an IP address as a relying party, so this spec opens the app
 * at PASSKEY_ORIGIN, which the server is configured to accept (serverEnv). Session cookies are
 * per host, so it signs in for itself — it is in the guest project for that reason, like
 * logout.spec.ts.
 *
 * ONE TEST, because each step needs the state the one before it left, and because Fortify
 * throttles password sign-ins at five a minute per name: this makes one, on an account of its
 * own (PASSKEY_USER).
 *****************************************************************************/

const USER = PASSKEY_USER;

/** Attach a platform authenticator that verifies the user and approves every request by itself. */
const addVirtualAuthenticator = async (page: Page): Promise<{ cdp: CDPSession; authenticatorId: string }> => {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send("WebAuthn.enable");
    const { authenticatorId } = await cdp.send("WebAuthn.addVirtualAuthenticator", {
        options: {
            protocol: "ctap2",
            transport: "internal",
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true
        }
    });
    return { cdp, authenticatorId };
};

/** How many passkeys the authenticator holds right now. */
const heldCredentials = async (cdp: CDPSession, authenticatorId: string): Promise<number> =>
    (await cdp.send("WebAuthn.getCredentials", { authenticatorId })).credentials.length;

/**
 * Sign out through the user menu, the way a user does, and wait for the landing page.
 *
 * Waited for by URL — logout lands on `/` — never by a guest link's visibility. "Abmelden" is a
 * BUTTON: Inertia renders `<Link method="post">` as one (see logout.spec.ts).
 */
const signOut = async (page: Page): Promise<void> => {
    await page.getByRole("button", { name: "Benutzer Navigation" }).click();
    await page.getByRole("button", { name: "Abmelden", exact: true }).click();
    await page.waitForURL(`${PASSKEY_ORIGIN}/`);
};

/**
 * From the next navigation on, tell the page this browser offers no passkeys in autofill —
 * what @simplewebauthn's `browserSupportsWebAuthnAutofill` asks — so only the button signs in.
 */
const withoutPasskeyAutofill = async (page: Page): Promise<void> => {
    await page.addInitScript(() => {
        PublicKeyCredential.isConditionalMediationAvailable = () => Promise.resolve(false);
    });
};

/** Answer the dashboard's password prompt. */
const confirmPassword = async (page: Page): Promise<void> => {
    const prompt = page.locator("dialog", { has: page.locator("#password-confirm") });
    await expect(prompt).toBeVisible();
    await page.locator("#password-confirm").fill(USER.password);
    await prompt.getByRole("button", { name: "Bestätigen" }).click();
    await expect(prompt).toBeHidden();
};

test("a passkey from offer to removal, with the browser kept in step", async ({ page }) => {
    test.setTimeout(120_000);
    const { cdp, authenticatorId } = await addVirtualAuthenticator(page);
    const toasts = page.locator(".toast-container");
    const rows = page.locator(".passkeys__row");

    await test.step("a password sign-in offers a passkey, and the offer leads to the section", async () => {
        await page.goto(`${PASSKEY_ORIGIN}/login`);
        await page.locator("#name").fill(USER.name);
        await page.locator("#password").fill(USER.password);
        await page.getByRole("button", { name: /^Anmelden$/u }).click();
        await page.waitForURL(/\/dashboard/u);
        await expect(toasts).toContainText(`Willkommen zurück, ${USER.name}!`);

        const offer = toasts.getByRole("link", { name: "Passkey einrichten" });
        await expect(offer).toBeVisible();
        await offer.click();

        await page.waitForURL(/\/dashboard#passkeysSection$/u);
        await expect(page.getByRole("heading", { name: "Passkeys" })).toBeVisible();
        await expect(rows).toHaveCount(0);
    });

    await test.step("adding asks for the password once, then names the passkey", async () => {
        await page.getByRole("button", { name: "Passkey hinzufügen" }).click();
        await confirmPassword(page);

        await expect(toasts).toContainText("Passkey gespeichert: „Passkey“");
        await expect(rows).toHaveCount(1);
        await expect(rows.first()).toContainText("Zuletzt benutzt: noch nie");
        expect(await heldCredentials(cdp, authenticatorId)).toBe(1);
    });

    await test.step("it can be renamed without the password", async () => {
        await page.getByRole("button", { name: "Passkey „Passkey“ umbenennen" }).click();
        await page.locator("#passkey-name").fill("Testschlüssel");
        /* The dialog's own: the dashboard has more forms with a "Speichern". */
        await page.getByRole("dialog").getByRole("button", { name: "Speichern" }).click();

        await expect(rows.first()).toContainText("Testschlüssel");
        await expect(toasts).toContainText("Der Passkey wurde umbenannt.");
    });

    await test.step("the name field's autofill signs the user in, and offers nothing more", async () => {
        await signOut(page);
        await page.goto(`${PASSKEY_ORIGIN}/login`);

        // Nothing pressed: the authenticator answers the autofill request the page armed.
        await page.waitForURL(/\/dashboard/u);
        await expect(toasts.getByRole("link", { name: "Passkey einrichten" })).toHaveCount(0);

        await page.goto(`${PASSKEY_ORIGIN}/dashboard#passkeysSection`);
        await expect(rows.first()).not.toContainText("noch nie");
    });

    await test.step("so does the button, where the browser has no passkey autofill", async () => {
        await signOut(page);
        await withoutPasskeyAutofill(page);
        await page.goto(`${PASSKEY_ORIGIN}/login`);
        await page.getByRole("button", { name: "Mit Passkey anmelden" }).click();

        await page.waitForURL(/\/dashboard/u);
        await page.goto(`${PASSKEY_ORIGIN}/dashboard#passkeysSection`);
    });

    await test.step("removing it asks for the password again and the browser forgets it", async () => {
        // A passkey sign-in is a new session, so the earlier confirmation is gone with the old one.
        await page.getByRole("button", { name: "Passkey „Testschlüssel“ entfernen" }).click();
        const question = page.locator("dialog", { hasText: "Dein Passwort funktioniert weiterhin." });
        await question.getByRole("button", { name: "Entfernen", exact: true }).click();
        await confirmPassword(page);

        await expect(toasts).toContainText("Passkey „Testschlüssel“ entfernt.");
        await expect(rows).toHaveCount(0);
        // allAcceptedCredentials, sent from the reloaded (empty) list.
        await expect.poll(() => heldCredentials(cdp, authenticatorId)).toBe(0);
    });

    await test.step("a passkey the server does not know is refused in words, and forgotten", async () => {
        await signOut(page);

        // Planted straight into the authenticator: a passkey for this site that no account holds,
        // which is what a password manager offers after a removal it was never told about.
        const { privateKey } = generateKeyPairSync("ec", { namedCurve: "prime256v1" });
        await cdp.send("WebAuthn.addCredential", {
            authenticatorId,
            credential: {
                credentialId: randomBytes(32).toString("base64"),
                isResidentCredential: true,
                rpId: "localhost",
                privateKey: privateKey.export({ type: "pkcs8", format: "der" }).toString("base64"),
                userHandle: randomBytes(32).toString("base64"),
                signCount: 0
            }
        });

        await page.goto(`${PASSKEY_ORIGIN}/login`);
        await page.getByRole("button", { name: "Mit Passkey anmelden" }).click();

        await expect(page.getByText("Dieser Passkey ist hier nicht mehr hinterlegt.")).toBeVisible();
        await expect(page).toHaveURL(/\/login$/u);
        // unknownCredential, sent by the login page on the server's answer.
        await expect.poll(() => heldCredentials(cdp, authenticatorId)).toBe(0);
    });

    await cdp.send("WebAuthn.removeVirtualAuthenticator", { authenticatorId });
});
