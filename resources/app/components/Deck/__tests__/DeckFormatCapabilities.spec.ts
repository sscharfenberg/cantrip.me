import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import type { FormatCapabilities } from "Types/formatCapabilities";
import DeckFormatCapabilities from "../DeckFormatCapabilities.vue";

const capabilities = (overrides: Partial<FormatCapabilities>): FormatCapabilities => ({
    format: "commander",
    minDeckSize: 100,
    maxDeckSize: 100,
    maxSideboardSize: 0,
    maxCopies: 1,
    isSingleton: true,
    requiresCommander: true,
    maxCommanders: 2,
    enforcesColorIdentity: true,
    hasSignatureSpell: false,
    companionPlacement: "outside",
    usesGameChangerList: true,
    ...overrides
});

describe("DeckFormatCapabilities — the command zone line", () => {
    it.each([
        ["two Oathbreakers, each with its own spell", { hasSignatureSpell: true, maxCommanders: 2 }, "oathbreaker_partners"],
        ["a commander and its partner", { hasSignatureSpell: false, maxCommanders: 2 }, "commander_partners"],
        ["a single commander", { hasSignatureSpell: false, maxCommanders: 1 }, "commander"]
    ])("names %s", (_, overrides, key) => {
        const wrapper = mount(DeckFormatCapabilities, { props: { capabilities: capabilities(overrides) } });

        const lines = wrapper.findAll("li").map(line => line.text());
        expect(lines).toContain(`components.deck_format_capabilities.${key}`);
    });
});
