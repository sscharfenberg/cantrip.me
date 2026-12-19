/**
 * How a format's games start, for the deck page's draw odds and sample hand.
 *
 * The starting player skips the draw of their first turn only in a two-player
 * game (rule 103.8a), and the first mulligan is free in a multiplayer game and
 * in any Brawl game (rule 103.5c). The formats with a command zone are played
 * multiplayer, except Duel Commander and Brawl, which are played one against one.
 */

/** The formats whose games are multiplayer. */
const MULTIPLAYER_FORMATS: ReadonlySet<string> = new Set(["commander", "oathbreaker", "paupercommander", "predh"]);

/** The Brawl formats: a free first mulligan in every game. */
const BRAWL_FORMATS: ReadonlySet<string> = new Set(["brawl", "standardbrawl"]);

/** Whether the format's games are multiplayer, so that every player, the first included, draws on turn 1. */
export const playsMultiplayer = (format: string): boolean => MULTIPLAYER_FORMATS.has(format);

/** Whether the format's first mulligan puts no card on the bottom. */
export const hasFreeMulligan = (format: string): boolean => playsMultiplayer(format) || BRAWL_FORMATS.has(format);
