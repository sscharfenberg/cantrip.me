// @vitest-environment node
import { describe, expect, it } from "vitest";
import { makeCommanderResult } from "@/test/factories/deckList.ts";
import { pickedPrintings } from "../commandZonePrintings.ts";

describe("pickedPrintings", () => {
    it("names the printing of each card found by a flavor name, by oracle id", () => {
        const loran = makeCommanderResult("Loran of the Third Path", { printing_id: "printing-trc-424" });
        const thrasios = makeCommanderResult("Thrasios, Triton Hero", { printing_id: null });

        expect(pickedPrintings([loran, null, thrasios, makeCommanderResult()])).toEqual({
            [loran.id]: "printing-trc-424"
        });
    });
});
