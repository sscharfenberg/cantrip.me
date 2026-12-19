// @vitest-environment node
import { describe, expect, it } from "vitest";
import { hasFreeMulligan, playsMultiplayer } from "../formatGame.ts";

describe("formatGame", () => {
    it.each([
        ["commander", true, true],
        ["oathbreaker", true, true],
        ["paupercommander", true, true],
        ["predh", true, true],
        ["duel", false, false],
        ["brawl", false, true],
        ["standardbrawl", false, true],
        ["modern", false, false],
        ["standard", false, false]
    ])("%s: multiplayer %s, free first mulligan %s", (format, multiplayer, freeMulligan) => {
        expect(playsMultiplayer(format)).toBe(multiplayer);
        expect(hasFreeMulligan(format)).toBe(freeMulligan);
    });
});
