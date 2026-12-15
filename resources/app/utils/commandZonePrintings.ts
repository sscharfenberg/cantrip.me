import type { CommanderResult } from "Components/Deck/ShowCommanderOverview.vue";

/**
 * The printing each picked command-zone card takes in place of its newest,
 * by oracle id: the one whose flavor name the picker found it by
 * (`printing_id`). The command-zone saves take it as `command_zone_printings`.
 * Pass only the cards the request sends: the server refuses a printing of a
 * card the command zone does not hold.
 */
export function pickedPrintings(cards: Array<CommanderResult | null>): Record<string, string> {
    const printings: Record<string, string> = {};
    for (const card of cards) {
        if (card?.printing_id) printings[card.id] = card.printing_id;
    }
    return printings;
}
