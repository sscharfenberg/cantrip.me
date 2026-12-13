// @vitest-environment node

import { optimize } from "svgo";
import { describe, expect, it } from "vitest";
import { buildSprite, iconToSymbol, toSymbol } from "../icons.ts";

/*
 * Unit tests for the icon sprite build: the svgo plugin that turns an icon into a <symbol>, the
 * two-run pipeline around it, and the document the symbols are joined into.
 *
 * The sprite is pasted into every page and Icon.vue reaches each symbol by id, so the failures
 * worth pinning are quiet ones: a symbol that vanishes (svgo deletes a <symbol> nothing uses, which
 * is why the conversion runs on its own), an inline style that stops an icon following the text
 * colour, and an outer <svg> that a nested one would be mistaken for.
 */

/** A file as an icon set ships it: dimensions, a namespace, a viewBox, and one path. */
const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 -960 960 960">' +
    '<path d="M0 0h10v10H0z"/></svg>';

/** Run the plugin alone, without svgo's optimisation around it. */
const convert = (source: string): string => optimize(source, { plugins: [toSymbol("x")] }).data;

describe("iconToSymbol", () => {
    it("returns a symbol named after the icon, carrying only its viewBox", () => {
        expect(iconToSymbol("play", ICON)).toBe(
            '<symbol id="play" viewBox="0 -960 960 960"><path d="M0 0h10v10H0z"/></symbol>'
        );
    });

    it("optimises the drawing before converting it", () => {
        const source = ICON.replace("<path", "<!-- exported by hand --><metadata>x</metadata><path");

        expect(iconToSymbol("play", source)).toBe(iconToSymbol("play", ICON));
    });
});

describe("toSymbol", () => {
    it("drops every attribute of the root but the viewBox", () => {
        const symbol = convert(
            '<svg xmlns="http://www.w3.org/2000/svg" id="old" class="c" role="img" aria-labelledby="t" ' +
                'width="24" viewBox="0 0 10 10"><path d="M0 0h1"/></svg>'
        );

        expect(symbol).toBe('<symbol id="x" viewBox="0 0 10 10"><path d="M0 0h1"/></symbol>');
    });

    it("writes no viewBox when the icon has none", () => {
        expect(convert('<svg><path d="M0 0h1"/></svg>')).toBe('<symbol id="x"><path d="M0 0h1"/></symbol>');
    });

    it("strips inline styles at every depth, so an icon follows the text colour", () => {
        const symbol = convert(
            '<svg viewBox="0 0 10 10"><g style="opacity:.5"><path style="fill:red" d="M0 0h1"/></g></svg>'
        );

        expect(symbol).toBe('<symbol id="x" viewBox="0 0 10 10"><g><path d="M0 0h1"/></g></symbol>');
    });

    it("converts only the document's root, leaving a nested svg as it is", () => {
        const symbol = convert('<svg viewBox="0 0 10 10"><svg x="1"><path d="M0 0h1"/></svg></svg>');

        expect(symbol).toBe('<symbol id="x" viewBox="0 0 10 10"><svg x="1"><path d="M0 0h1"/></svg></symbol>');
    });
});

describe("buildSprite", () => {
    const symbols = ['<symbol id="a"/>', '<symbol id="b"/>'];

    it("writes the inline sprite as a bare svg holding the symbols in order", () => {
        expect(buildSprite(symbols, true)).toBe(
            '<svg class="icon-sprite" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">' +
                '<symbol id="a"/><symbol id="b"/></svg>'
        );
    });

    it("gives a standalone sprite the XML prolog and the xlink namespace", () => {
        const sprite = buildSprite(symbols, false);

        expect(sprite).toMatch(/^<\?xml version="1\.0" encoding="UTF-8"\?><!DOCTYPE svg /u);
        expect(sprite).toContain(' xmlns:xlink="http://www.w3.org/1999/xlink">');
        expect(sprite).toMatch(/<symbol id="a"\/><symbol id="b"\/><\/svg>$/u);
    });
});
