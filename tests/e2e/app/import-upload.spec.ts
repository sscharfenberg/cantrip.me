import { expect, test } from "../support/test";

/******************************************************************************
 * The upload step of the file imports (`/decks/import`, `/collection/import`).
 *
 * Vitest pins the pages against a stubbed drop zone and an XHR double, and
 * PHPUnit pins the detection. What only the real app can answer is the
 * upload itself: a multipart request through the real middleware stack and
 * CSP, the file kept for this session, recognised and answered, and — for a
 * deck list — read back by the list import's parser from that same file.
 *
 * WRITES NOTHING but uploads on the tmp disk: the tests stop before an
 * import, as the readers pin the account's decks and collection.
 *****************************************************************************/

const DECK_LIST = ["Commander", "1 Krenko, Mob Boss", "", "Deck", "1 Sol Ring", "4 Lightning Bolt", "30 Mountain"].join(
    "\n"
);

const DECKBOX = ["Count,Name,Section", "1,Sol Ring,main", "4,Lightning Bolt,main", "30,Mountain,main"].join("\n");

const MOXFIELD = [
    "Count,Tradelist Count,Name,Edition,Condition,Language,Foil,Tags,Last Modified,Collector Number,Alter,Proxy,Purchase Price",
    '1,0,"Sol Ring",c21,Near Mint,English,,,2024-01-01 10:00:00.000000,263,False,False,'
].join("\n");

test("a deck list file is recognised, set to Commander and checked like a paste", async ({ page }) => {
    await page.goto("/decks");
    await page.getByRole("link", { name: "Deck importieren", exact: true }).click();
    await expect(page).toHaveURL(/\/decks\/import$/u);
    await expect(page.locator(".form-select")).toHaveCount(0);

    await page.locator(".file-drop input[type=file]").setInputFiles({
        name: "krenko.txt",
        mimeType: "text/plain",
        buffer: Buffer.from(DECK_LIST)
    });

    const steps = page.locator(".progress-steps__step");
    await expect(steps.nth(1)).toContainText("Erkannt: Deckliste (Text), Format Commander.");
    await expect(steps.nth(0)).toHaveClass(/progress-steps__step--done/u);
    await expect(page.locator(".file-upload__name")).toHaveText("krenko.txt");
    await expect(page.locator(".form-select__button").nth(0)).toContainText("Deckliste (Text)");
    await expect(page.locator(".form-select__button").nth(1)).toContainText("Commander");

    await page.getByRole("button", { name: "Deckliste prüfen" }).click();

    await expect(page.locator(".deck-list-review")).toContainText("Hauptdeck: 36 Karten");
    await expect(page.locator("#deck_list_name")).toHaveValue("Krenko, Mob Boss");

    /* Back keeps the file: the chip is still there, the list can be checked again. */
    await page.getByRole("button", { name: "Deckliste bearbeiten" }).click();
    await expect(page.locator(".file-upload__name")).toHaveText("krenko.txt");
    await expect(page.getByRole("button", { name: "Deckliste prüfen" })).toBeEnabled();
});

test("a Deckbox deck table is read as a deck list, with the hint to export its Scryfall ids", async ({ page }) => {
    await page.goto("/decks/import");

    await page.locator(".file-drop input[type=file]").setInputFiles({
        name: "deckbox.csv",
        mimeType: "text/csv",
        buffer: Buffer.from(DECKBOX)
    });

    await expect(page.locator(".progress-steps__step").nth(1)).toContainText(
        "Erkannt: Deckbox-Export (als Deckliste gelesen)."
    );
    await expect(page.locator(".form-select__button").nth(0)).toContainText("Deckliste (Text)");
    await expect(page.locator(".form-legend li", { hasText: "Scryfall ID" })).toBeVisible();

    /* Deckbox marks no commander, and 35 cards are no Commander deck: no format is suggested. */
    await page.locator(".form-select__button").nth(1).click();
    await page.locator('.form-select button[data-value="legacy"]').click();
    await page.getByRole("button", { name: "Deckliste prüfen" }).click();

    await expect(page.locator(".deck-list-review")).toContainText("Hauptdeck: 35 Karten");
});

test("a collection file is recognised and its fields follow", async ({ page }) => {
    await page.goto("/collection/import");

    await page.locator(".file-drop input[type=file]").setInputFiles({
        name: "moxfield.csv",
        mimeType: "text/csv",
        buffer: Buffer.from(MOXFIELD)
    });

    await expect(page.locator(".progress-steps__step").nth(1)).toContainText("Erkannt: Export aus Moxfield.");
    await expect(page.locator(".form-select__button").nth(0)).toContainText("Moxfield");
    await expect(page.getByRole("button", { name: "Import starten" })).toBeEnabled();

    await page.getByRole("button", { name: "Datei entfernen" }).click();
    await expect(page.locator(".file-drop")).toBeVisible();
    await expect(page.locator(".form-select")).toHaveCount(0);
});

test("a file without a single card is refused with the reason", async ({ page }) => {
    await page.goto("/decks/import");

    await page.locator(".file-drop input[type=file]").setInputFiles({
        name: "notes.txt",
        mimeType: "text/plain",
        buffer: Buffer.from("Deck\n=====\n\n// nothing here yet\n")
    });

    const analyse = page.locator(".progress-steps__step").nth(1);
    await expect(analyse).toHaveClass(/progress-steps__step--failed/u);
    await expect(analyse).toContainText("Die Datei ist weder eine CSV-Datei noch eine Deckliste.");
    await expect(page.locator(".form-select")).toHaveCount(0);
});
