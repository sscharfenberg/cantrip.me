<?php

namespace App\Services\DeckSites;

use App\Enums\CardFormat;
use App\Enums\DeckSite;
use Illuminate\Support\Str;

/**
 * A deck's address on a deck-building site, as the deck import reads it.
 *
 * The address is only ever recognised, never requested: {@see recognise()}
 * takes the site from the host and the deck's id from the path, each held
 * to the shape that site gives its ids, and {@see endpoint()} builds the
 * site's own export address from that id. Whatever else the address holds —
 * another host, a port, credentials, a path of its own — never reaches a
 * request, so the import can be made to fetch nothing but a deck export of
 * a known site.
 */
final readonly class DeckAddress
{
    /** MTGTop8's format codes (`f=` in a deck's address) for the formats cantrip.me has. */
    private const MTGTOP8_FORMATS = [
        'ST' => CardFormat::Standard,
        'PI' => CardFormat::Pioneer,
        'MO' => CardFormat::Modern,
        'LE' => CardFormat::Legacy,
        'VI' => CardFormat::Vintage,
        'PAU' => CardFormat::Pauper,
        'PREM' => CardFormat::Premodern,
        'EDH' => CardFormat::Duel,
        'CEDH' => CardFormat::Commander,
    ];

    /**
     * @param  CardFormat|null  $format  the format the address itself names (MTGTop8's `f=`)
     */
    private function __construct(public DeckSite $site, public string $id, public ?CardFormat $format = null) {}

    /**
     * The deck an address points to.
     *
     * An address without a scheme is read as `https://`. Its host names the
     * site; its path must be a deck page of that site: `archidekt.com/decks/{n}`,
     * `deckbox.org/sets/{n}`, `manabox.app/decks/{id}`, `mtggoldfish.com/deck/{n}`,
     * `mtgtop8.com/event?…&d={n}` and `scryfall.com/@{user}/decks/{uuid}`.
     *
     * @throws DeckAddressRefused when no readable site's deck page is named
     */
    public static function recognise(string $address): self
    {
        $address = trim($address);
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) !== 1) {
            $address = 'https://'.$address;
        }
        $parts = parse_url($address);
        if (! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            throw new DeckAddressRefused(DeckAddressRefused::UNKNOWN_SITE);
        }

        $site = DeckSite::ofHost($parts['host']) ?? throw new DeckAddressRefused(DeckAddressRefused::UNKNOWN_SITE);
        if (! $site->readable()) {
            throw new DeckAddressRefused(DeckAddressRefused::SITE_REFUSES, $site);
        }

        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);
        $match = fn (string $pattern): ?string => preg_match($pattern, $path, $found) === 1 ? $found[1] : null;
        $id = match ($site) {
            DeckSite::Archidekt => $match('#^/decks/(\d{1,12})(?:/|$)#'),
            DeckSite::Deckbox => $match('#^/sets/(\d{1,12})(?:/|$)#'),
            DeckSite::ManaBox => $match('#^/decks/([A-Za-z0-9_-]{8,64})/?$#'),
            DeckSite::MtgGoldfish => $match('#^/deck/(?:visual/|download/)?(\d{1,12})/?$#'),
            DeckSite::MtgTop8 => in_array($path, ['/event', '/mtgo', '/dec'], true)
                && is_string($query['d'] ?? null) && preg_match('/^\d{1,12}$/D', $query['d']) === 1 ? $query['d'] : null,
            DeckSite::Scryfall => $match('#^/(?:@[^/]+/)?decks/([0-9a-fA-F-]{36})/?$#'),
            default => null,
        };
        if ($id === null || ($site === DeckSite::Scryfall && ! Str::isUuid($id))) {
            throw new DeckAddressRefused(DeckAddressRefused::NOT_A_DECK, $site);
        }

        $format = $site === DeckSite::MtgTop8 && is_string($query['f'] ?? null)
            ? self::MTGTOP8_FORMATS[strtoupper($query['f'])] ?? null
            : null;

        return new self($site, $site === DeckSite::Scryfall ? strtolower($id) : $id, $format);
    }

    /** The site's own export of the deck: the only address the import requests. */
    public function endpoint(): string
    {
        return match ($this->site) {
            DeckSite::Archidekt => "https://archidekt.com/api/decks/{$this->id}/",
            DeckSite::Deckbox => "https://deckbox.org/sets/{$this->id}/export",
            DeckSite::ManaBox => "https://cloud.manabox.app/decks/{$this->id}",
            DeckSite::MtgGoldfish => "https://www.mtggoldfish.com/deck/download/{$this->id}",
            DeckSite::MtgTop8 => "https://www.mtgtop8.com/mtgo?d={$this->id}",
            DeckSite::Scryfall => "https://api.scryfall.com/decks/{$this->id}/export/json",
            default => throw new DeckAddressRefused(DeckAddressRefused::SITE_REFUSES, $this->site),
        };
    }
}
