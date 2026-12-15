<?php

namespace Tests\Unit\Services\DeckSites;

use App\Enums\CardFormat;
use App\Enums\DeckSite;
use App\Services\DeckSites\DeckAddress;
use App\Services\DeckSites\DeckAddressRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A deck's address is recognised, never requested: the site from its host,
 * the deck's id from its path, and the site's own export built from that id.
 */
class DeckAddressTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: DeckSite, 2: string, 3?: CardFormat}>
     */
    public static function decks(): array
    {
        return [
            'Archidekt' => ['https://archidekt.com/decks/10355212/shrines', DeckSite::Archidekt, 'https://archidekt.com/api/decks/10355212/'],
            'Archidekt, www and no slug' => ['https://www.archidekt.com/decks/10355212', DeckSite::Archidekt, 'https://archidekt.com/api/decks/10355212/'],
            'Archidekt without a scheme' => ['archidekt.com/decks/10355212#overview', DeckSite::Archidekt, 'https://archidekt.com/api/decks/10355212/'],
            'Archidekt, a port and dots in the path' => ['https://archidekt.com:8443/decks/7/../../api/users', DeckSite::Archidekt, 'https://archidekt.com/api/decks/7/'],
            'Deckbox' => ['https://deckbox.org/sets/2945535?s=a', DeckSite::Deckbox, 'https://deckbox.org/sets/2945535/export'],
            'ManaBox' => ['https://manabox.app/decks/AaDTsTg_dBOJlG2DjzHZMA', DeckSite::ManaBox, 'https://cloud.manabox.app/decks/AaDTsTg_dBOJlG2DjzHZMA'],
            'MTGGoldfish' => ['https://www.mtggoldfish.com/deck/8072824#paper', DeckSite::MtgGoldfish, 'https://www.mtggoldfish.com/deck/download/8072824'],
            'MTGGoldfish, visual view' => ['http://mtggoldfish.com/deck/visual/8072824', DeckSite::MtgGoldfish, 'https://www.mtggoldfish.com/deck/download/8072824'],
            'MTGTop8, Duel Commander' => ['https://www.mtgtop8.com/event?e=77777&d=920194&f=EDH', DeckSite::MtgTop8, 'https://www.mtgtop8.com/mtgo?d=920194', CardFormat::Duel],
            'MTGTop8, Modern' => ['https://mtgtop8.com/event?e=1&d=5&f=MO', DeckSite::MtgTop8, 'https://www.mtgtop8.com/mtgo?d=5', CardFormat::Modern],
            'MTGTop8, a format cantrip.me lacks' => ['https://mtgtop8.com/event?e=1&d=5&f=EXP', DeckSite::MtgTop8, 'https://www.mtgtop8.com/mtgo?d=5'],
            'Scryfall' => ['https://scryfall.com/@someone/decks/15F569B0-65EF-4CEF-A59F-1955476A6BBC', DeckSite::Scryfall, 'https://api.scryfall.com/decks/15f569b0-65ef-4cef-a59f-1955476a6bbc/export/json'],
        ];
    }

    #[Test]
    #[DataProvider('decks')]
    public function an_address_of_a_deck_names_the_sites_own_export(string $address, DeckSite $site, string $endpoint, ?CardFormat $format = null): void
    {
        $deck = DeckAddress::recognise($address);

        $this->assertSame($site, $deck->site);
        $this->assertSame($endpoint, $deck->endpoint());
        $this->assertSame($format, $deck->format);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?DeckSite}>
     */
    public static function refused(): array
    {
        return [
            'another site' => ['https://example.org/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'a look-alike host' => ['https://archidekt.com.example.org/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'a host ending in the site' => ['https://notarchidekt.com/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'the site in the path' => ['https://example.org/archidekt.com/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'credentials before another host' => ['https://archidekt.com@example.org/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'credentials before the site' => ['https://user:secret@archidekt.com/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'a user name before the site' => ['https://user@archidekt.com/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'another scheme' => ['ftp://archidekt.com/decks/1', DeckAddressRefused::UNKNOWN_SITE, null],
            'a script' => ['javascript:alert(1)', DeckAddressRefused::UNKNOWN_SITE, null],
            'no address' => ['', DeckAddressRefused::UNKNOWN_SITE, null],
            'Moxfield' => ['https://moxfield.com/decks/a1B2c3', DeckAddressRefused::SITE_REFUSES, DeckSite::Moxfield],
            'TappedOut' => ['https://tappedout.net/mtg-decks/some-deck/', DeckAddressRefused::SITE_REFUSES, DeckSite::TappedOut],
            'Deckstats' => ['https://deckstats.net/decks/1/2-deck', DeckAddressRefused::SITE_REFUSES, DeckSite::Deckstats],
            'AetherHub' => ['https://aetherhub.com/Deck/Public/1', DeckAddressRefused::SITE_REFUSES, DeckSite::AetherHub],
            "Archidekt's search" => ['https://archidekt.com/search/decks?name=x', DeckAddressRefused::NOT_A_DECK, DeckSite::Archidekt],
            "Archidekt's API" => ['https://archidekt.com/api/decks/1/', DeckAddressRefused::NOT_A_DECK, DeckSite::Archidekt],
            'an Archidekt id that is no number' => ['https://archidekt.com/decks/abc', DeckAddressRefused::NOT_A_DECK, DeckSite::Archidekt],
            "MTGGoldfish's archetype" => ['https://www.mtggoldfish.com/archetype/modern-burn', DeckAddressRefused::NOT_A_DECK, DeckSite::MtgGoldfish],
            'an MTGTop8 event without a deck' => ['https://www.mtgtop8.com/event?e=77777', DeckAddressRefused::NOT_A_DECK, DeckSite::MtgTop8],
            'an MTGTop8 deck id as a list' => ['https://www.mtgtop8.com/event?d[]=1', DeckAddressRefused::NOT_A_DECK, DeckSite::MtgTop8],
            'an MTGTop8 deck id with more in it' => ['https://www.mtgtop8.com/event?d=1%26x%3D2', DeckAddressRefused::NOT_A_DECK, DeckSite::MtgTop8],
            'an MTGTop8 deck id ending in a line break' => ['https://www.mtgtop8.com/event?d=123%0A', DeckAddressRefused::NOT_A_DECK, DeckSite::MtgTop8],
            "Scryfall's card page" => ['https://scryfall.com/card/dsc/1/aminatou-veil-piercer', DeckAddressRefused::NOT_A_DECK, DeckSite::Scryfall],
            'a Scryfall deck id that is no UUID' => ['https://scryfall.com/@x/decks/15f569b0-65ef-4cef-a59f-1955476a6bbz', DeckAddressRefused::NOT_A_DECK, DeckSite::Scryfall],
            'a Scryfall deck id of a UUID\'s length' => ['https://scryfall.com/@x/decks/15f569b065ef4cefa59f1955476a6bbc0000', DeckAddressRefused::NOT_A_DECK, DeckSite::Scryfall],
            "ManaBox's home page" => ['https://manabox.app/', DeckAddressRefused::NOT_A_DECK, DeckSite::ManaBox],
            'a ManaBox id with a slash' => ['https://manabox.app/decks/AaDTsTg_dBOJlG2DjzHZMA/../x', DeckAddressRefused::NOT_A_DECK, DeckSite::ManaBox],
        ];
    }

    #[Test]
    #[DataProvider('refused')]
    public function any_other_address_is_refused_with_the_reason(string $address, string $reason, ?DeckSite $site): void
    {
        try {
            DeckAddress::recognise($address);
            $this->fail("{$address} was recognised.");
        } catch (DeckAddressRefused $refused) {
            $this->assertSame([$reason, $site], [$refused->reason, $refused->site]);
        }
    }

    #[Test]
    public function the_sites_cantrip_reads_are_named_in_alphabetical_order(): void
    {
        $this->assertSame(['Archidekt', 'Deckbox', 'ManaBox', 'MTGGoldfish', 'MTGTop8', 'Scryfall'], DeckSite::readableLabels());
    }
}
