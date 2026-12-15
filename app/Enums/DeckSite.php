<?php

namespace App\Enums;

/**
 * The deck-building sites a deck address on the deck import may point to.
 *
 * Those cantrip.me reads ({@see readable()}) answer a public deck to a plain
 * request. The others do not: Moxfield grants no site with a deck builder
 * access to its decks, and TappedOut, Deckstats and AetherHub answer no
 * program that is not a browser (a Cloudflare challenge). The import names
 * the export to use there instead.
 */
enum DeckSite: string
{
    case Archidekt = 'archidekt';
    case Deckbox = 'deckbox';
    case ManaBox = 'manabox';
    case MtgGoldfish = 'mtggoldfish';
    case MtgTop8 = 'mtgtop8';
    case Scryfall = 'scryfall';
    case Moxfield = 'moxfield';
    case TappedOut = 'tappedout';
    case Deckstats = 'deckstats';
    case AetherHub = 'aetherhub';

    /** The site's name as it writes it. */
    public function label(): string
    {
        return match ($this) {
            self::Archidekt => 'Archidekt',
            self::Deckbox => 'Deckbox',
            self::ManaBox => 'ManaBox',
            self::MtgGoldfish => 'MTGGoldfish',
            self::MtgTop8 => 'MTGTop8',
            self::Scryfall => 'Scryfall',
            self::Moxfield => 'Moxfield',
            self::TappedOut => 'TappedOut',
            self::Deckstats => 'Deckstats',
            self::AetherHub => 'AetherHub',
        };
    }

    /** The host of the site's deck pages, without `www.`. */
    public function host(): string
    {
        return match ($this) {
            self::Archidekt => 'archidekt.com',
            self::Deckbox => 'deckbox.org',
            self::ManaBox => 'manabox.app',
            self::MtgGoldfish => 'mtggoldfish.com',
            self::MtgTop8 => 'mtgtop8.com',
            self::Scryfall => 'scryfall.com',
            self::Moxfield => 'moxfield.com',
            self::TappedOut => 'tappedout.net',
            self::Deckstats => 'deckstats.net',
            self::AetherHub => 'aetherhub.com',
        };
    }

    /** Whether cantrip.me reads a public deck from the site. */
    public function readable(): bool
    {
        return ! in_array($this, [self::Moxfield, self::TappedOut, self::Deckstats, self::AetherHub], true);
    }

    /** The site whose pages a host serves, its `www.` name included. */
    public static function ofHost(string $host): ?self
    {
        $host = (string) preg_replace('/^www\./', '', strtolower($host));
        foreach (self::cases() as $site) {
            if ($site->host() === $host) {
                return $site;
            }
        }

        return null;
    }

    /**
     * The names of the sites cantrip.me reads, in alphabetical order.
     *
     * @return list<string>
     */
    public static function readableLabels(): array
    {
        $labels = array_map(fn (self $site): string => $site->label(), array_filter(self::cases(), fn (self $site): bool => $site->readable()));
        sort($labels, SORT_FLAG_CASE | SORT_STRING);

        return $labels;
    }
}
