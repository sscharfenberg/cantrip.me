// @vitest-environment node
import { describe, expect, it } from "vitest";
import type { CardSymbol } from "Types/cardPreview";
import { parseOracleText } from "../oracleText.ts";

const TAP: CardSymbol = { path: "/symbol/T.svg", english: "tap this permanent" };
const GREEN: CardSymbol = { path: "/symbol/G.svg", english: "one green mana" };
const HYBRID: CardSymbol = { path: "/symbol/2-W.svg", english: "two generic mana or one white mana" };
const SYMBOLS = { "{T}": TAP, "{G}": GREEN, "{2/W}": HYBRID };

describe("parseOracleText", () => {
    it("turns the notations the server knows into symbols, between runs of text", () => {
        expect(parseOracleText("{T}: Add {G}.", SYMBOLS)).toEqual([
            [
                { kind: "symbol", notation: "{T}", symbol: TAP, reminder: false },
                { kind: "text", text: ": Add ", reminder: false },
                { kind: "symbol", notation: "{G}", symbol: GREEN, reminder: false },
                { kind: "text", text: ".", reminder: false }
            ]
        ]);
    });

    it("keeps a notation the server does not know as text, so it stays readable", () => {
        expect(parseOracleText("Pay {Z} or {2/W}.", SYMBOLS)).toEqual([
            [
                { kind: "text", text: "Pay {Z} or ", reminder: false },
                { kind: "symbol", notation: "{2/W}", symbol: HYBRID, reminder: false },
                { kind: "text", text: ".", reminder: false }
            ]
        ]);
    });

    it("gives each paragraph a line of its own", () => {
        const lines = parseOracleText("Flying\nWhen this enters, draw a card.", SYMBOLS);

        expect(lines.map(line => line.map(segment => (segment.kind === "text" ? segment.text : "")).join(""))).toEqual(
            ["Flying", "When this enters, draw a card."]
        );
    });

    it("marks the parentheses and what lies between them as reminder text, symbols included", () => {
        expect(parseOracleText("Equip {G} (Attach it. {T})", SYMBOLS)).toEqual([
            [
                { kind: "text", text: "Equip ", reminder: false },
                { kind: "symbol", notation: "{G}", symbol: GREEN, reminder: false },
                { kind: "text", text: " ", reminder: false },
                { kind: "text", text: "(Attach it. ", reminder: true },
                { kind: "symbol", notation: "{T}", symbol: TAP, reminder: true },
                { kind: "text", text: ")", reminder: true }
            ]
        ]);
    });

    it("ends reminder text only at the parenthesis that closes the outermost one", () => {
        const [line] = parseOracleText("A (b (c) d) e", SYMBOLS);

        expect(line).toEqual([
            { kind: "text", text: "A ", reminder: false },
            { kind: "text", text: "(b (c) d)", reminder: true },
            { kind: "text", text: " e", reminder: false }
        ]);
    });

    it("reads a stray closing parenthesis or a lone brace as plain text", () => {
        expect(parseOracleText("a) {b", SYMBOLS)).toEqual([[{ kind: "text", text: "a) {b", reminder: false }]]);
    });
});
