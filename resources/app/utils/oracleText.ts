/**
 * Oracle text as the card details draw it: a line per paragraph, the
 * symbols the server knows as their SVGs, reminder text marked.
 */
import type { CardSymbol } from "Types/cardPreview";

/** A run of plain text, or a symbol; `reminder` while inside parentheses, as cards print reminder text. */
export type OracleSegment =
    | { kind: "text"; text: string; reminder: boolean }
    | { kind: "symbol"; notation: string; symbol: CardSymbol; reminder: boolean };

/** A notation in braces ("{T}", "{2/W}"), a parenthesis, or a run of anything else. */
const TOKEN = /\{[^{}]*\}|[()]|[^{()]+|\{/g;

/**
 * Splits one card face's Oracle text into lines of segments.
 *
 * A notation `symbols` names becomes a symbol; any other stays text, so a
 * symbol the server lacks is still readable. Parentheses and everything
 * between them are reminder text, nested ones included; a closing
 * parenthesis without an opening one is plain text.
 */
export function parseOracleText(text: string, symbols: Record<string, CardSymbol>): OracleSegment[][] {
    return text.split("\n").map(line => {
        const segments: OracleSegment[] = [];
        let depth = 0;
        const addText = (value: string, reminder: boolean) => {
            const last = segments[segments.length - 1];
            if (last?.kind === "text" && last.reminder === reminder) {
                last.text += value;
            } else {
                segments.push({ kind: "text", text: value, reminder });
            }
        };
        for (const [token] of line.matchAll(TOKEN)) {
            if (token === "(") {
                depth++;
                addText(token, true);
            } else if (token === ")") {
                addText(token, depth > 0);
                depth = Math.max(0, depth - 1);
            } else if (Object.prototype.hasOwnProperty.call(symbols, token)) {
                segments.push({ kind: "symbol", notation: token, symbol: symbols[token], reminder: depth > 0 });
            } else {
                addText(token, depth > 0);
            }
        }
        return segments;
    });
}
