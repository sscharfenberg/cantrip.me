<?php

namespace App\Services\DeckSites;

use App\Enums\CardFormat;
use App\Enums\DeckSite;
use App\Models\Deck;
use App\Services\CsvMappers\ImportValues;
use App\Services\DeckList\DeckListParser;
use App\Services\DeckList\DeckTableList;
use App\Services\ImportFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;

/**
 * Loads a public deck from a deck-building site and writes it as a deck list,
 * which the deck import then reads like an uploaded one.
 *
 * One `GET` of the site's export ({@see DeckAddress::endpoint()}), with an
 * honest User-Agent (`cantrip.deck_sites.user_agent`), the `Accept` the site
 * wants ({@see accept()}), a short timeout, no redirect followed and at most
 * {@see MAX_BYTES} read. Each site answers in its own shape:
 *
 *  - **Archidekt** — JSON: each card under its categories; a card in the
 *    premier category is the commander, one flagged `companion` the
 *    companion. A card whose first category is not in the deck is written
 *    as Archidekt's own text export writes it, `[Category{noDeck}]`, so the
 *    list reads it alike: the sideboard or maybeboard where the category is
 *    named so, else skipped and counted (tokens, a wishlist). The rest keep
 *    their first category as `[Category]`, unless the list would read it as
 *    a zone or as tokens ({@see DeckListParser::keepsSection()}).
 *  - **ManaBox** — JSON: `boardCategory` 0 main deck, 1 sideboard,
 *    2 commander, 3 maybeboard; `variant` 1 foil, 2 etched.
 *  - **Scryfall** — JSON: entries by section — `commanders`, `sideboard`
 *    and `outside` (the cards outside the game), `maybeboard`, every other
 *    section the main deck — and the deck's format.
 *  - **MTGGoldfish** — MTGO text, the sideboard after a blank line.
 *  - **MTGTop8** — MTGO text in Windows-1252, the sideboard under a
 *    `Sideboard` line, which holds the commander in its commander formats.
 *  - **Deckbox** — an HTML print view: a card per line, `Sideboard:` above
 *    the sideboard.
 *
 * The JSON sites name each card's printing by Scryfall id, set and number,
 * written as `(SET) number` where cantrip.me has it ({@see DeckTableList::write()}).
 */
final class DeckSiteReader
{
    /** The longest a site may take to answer, in seconds. */
    public const TIMEOUT_SECONDS = 15;

    /** The largest answer read, in bytes; a deck of a thousand cards in Archidekt's JSON stays well below. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * The deck at an address, as a deck list, with the name and the format
     * the site gives it where it gives one.
     *
     * @return array{text: string, name: ?string, format: ?CardFormat}
     *
     * @throws DeckAddressRefused when the site does not answer, the deck is not public or the answer cannot be read
     */
    public static function read(DeckAddress $address): array
    {
        $content = self::fetch($address);

        return match ($address->site) {
            DeckSite::Archidekt => self::archidekt(self::json($content, $address->site)),
            DeckSite::ManaBox => self::manaBox(self::json($content, $address->site)),
            DeckSite::Scryfall => self::scryfall(self::json($content, $address->site)),
            DeckSite::Deckbox => ['text' => self::deckbox($content), 'name' => null, 'format' => null],
            DeckSite::MtgGoldfish => ['text' => $content, 'name' => null, 'format' => null],
            DeckSite::MtgTop8 => ['text' => self::mtgTop8($content, $address->format), 'name' => null, 'format' => $address->format],
            default => throw new DeckAddressRefused(DeckAddressRefused::SITE_REFUSES, $address->site),
        };
    }

    /**
     * The site's answer as clean text ({@see ImportFile::normalize()}).
     *
     * 401, 403, 404 and 410 mean the deck is not public (or not there), unless
     * Cloudflare answered instead of the site; any other answer than a 200
     * is the site not answering as expected.
     */
    private static function fetch(DeckAddress $address): string
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) config('cantrip.deck_sites.user_agent'),
                'Accept' => self::accept($address->site),
            ])
                ->connectTimeout(5)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->withOptions(['stream' => true])
                ->get($address->endpoint());
        } catch (ConnectionException) {
            throw new DeckAddressRefused(DeckAddressRefused::NO_ANSWER, $address->site);
        }

        if (in_array($response->status(), [401, 403, 404, 410], true) && ! $response->hasHeader('cf-mitigated')) {
            throw new DeckAddressRefused(DeckAddressRefused::NOT_PUBLIC, $address->site);
        }
        if ($response->status() !== 200) {
            throw new DeckAddressRefused(DeckAddressRefused::NO_ANSWER, $address->site);
        }

        $body = $response->toPsrResponse()->getBody();
        $content = '';
        try {
            while (! $body->eof()) {
                $content .= $body->read(65536);
                if (strlen($content) > self::MAX_BYTES) {
                    throw new DeckAddressRefused(DeckAddressRefused::TOO_LARGE, $address->site);
                }
            }
        } catch (RuntimeException $failed) {
            if ($failed instanceof DeckAddressRefused) {
                throw $failed;
            }
            throw new DeckAddressRefused(DeckAddressRefused::NO_ANSWER, $address->site);
        } finally {
            $body->close();
        }

        return ImportFile::normalize($content)
            ?? throw new DeckAddressRefused(DeckAddressRefused::UNREADABLE, $address->site);
    }

    /**
     * What to ask a site for. The request sends no `Accept` of its own (the
     * answer is streamed), and Scryfall's API refuses a request without one
     * (400), while Deckbox refuses one asking for JSON (406).
     */
    private static function accept(DeckSite $site): string
    {
        return in_array($site, [DeckSite::Archidekt, DeckSite::ManaBox, DeckSite::Scryfall], true) ? 'application/json' : '*/*';
    }

    /**
     * @return array<mixed>
     */
    private static function json(string $content, DeckSite $site): array
    {
        try {
            $data = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DeckAddressRefused(DeckAddressRefused::UNREADABLE, $site);
        }

        return is_array($data) ? $data : throw new DeckAddressRefused(DeckAddressRefused::UNREADABLE, $site);
    }

    /**
     * @param  array<mixed>  $deck
     * @return array{text: string, name: ?string, format: ?CardFormat}
     */
    private static function archidekt(array $deck): array
    {
        if (($deck['private'] ?? false) === true) {
            throw new DeckAddressRefused(DeckAddressRefused::NOT_PUBLIC, DeckSite::Archidekt);
        }

        $categories = [];
        foreach (self::list($deck['categories'] ?? null) as $category) {
            if (is_string($category['name'] ?? null)) {
                $categories[$category['name']] = [
                    'in_deck' => ($category['includedInDeck'] ?? true) !== false,
                    'premier' => ($category['isPremier'] ?? false) === true,
                ];
            }
        }

        $rows = [];
        foreach (self::list($deck['cards'] ?? null) as $entry) {
            $card = is_array($entry['card'] ?? null) ? $entry['card'] : [];
            $name = $card['oracleCard']['name'] ?? null;
            if (($entry['deletedAt'] ?? null) !== null || ! is_string($name)) {
                continue;
            }
            $names = array_values(array_filter(is_array($entry['categories'] ?? null) ? $entry['categories'] : [], 'is_string'));
            $first = $names[0] ?? null;
            $section = match (true) {
                ($entry['companion'] ?? false) === true => 'Companion',
                array_filter($names, fn (string $category): bool => $categories[$category]['premier'] ?? false) !== [] => 'Commander',
                default => 'Deck',
            };
            $category = '';
            $written = $first === null ? '' : DeckTableList::categoryName($first);
            if ($section === 'Deck' && $written !== '') {
                $category = match (true) {
                    ! ($categories[$first]['in_deck'] ?? true) => $written.'{noDeck}',
                    DeckListParser::keepsSection($written) => $written,
                    default => '',
                };
            }
            $row = self::row(
                $entry['quantity'] ?? null,
                $name,
                $section,
                $category,
                is_string($entry['modifier'] ?? null) ? ImportValues::finish($entry['modifier']) : null,
                $card['uid'] ?? null,
                $card['edition']['editioncode'] ?? null,
                $card['collectorNumber'] ?? null,
            );
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return self::deck($rows, $deck['name'] ?? null, null, DeckSite::Archidekt);
    }

    /**
     * @param  array<mixed>  $deck
     * @return array{text: string, name: ?string, format: ?CardFormat}
     */
    private static function manaBox(array $deck): array
    {
        $rows = [];
        foreach (self::list($deck['cards'] ?? null) as $card) {
            $section = match ($card['boardCategory'] ?? 0) {
                1 => 'Sideboard',
                2 => 'Commander',
                3 => 'Maybeboard',
                default => 'Deck',
            };
            $row = self::row(
                $card['quantity'] ?? null,
                $card['name'] ?? null,
                $section,
                '',
                match ($card['variant'] ?? 0) {
                    1 => 'foil',
                    2 => 'etched',
                    default => null,
                },
                $card['scryfallId'] ?? null,
                $card['setId'] ?? null,
                $card['collectorNumber'] ?? null,
            );
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return self::deck($rows, $deck['name'] ?? null, null, DeckSite::ManaBox);
    }

    /**
     * @param  array<mixed>  $deck
     * @return array{text: string, name: ?string, format: ?CardFormat}
     */
    private static function scryfall(array $deck): array
    {
        if (($deck['trashed'] ?? false) === true) {
            throw new DeckAddressRefused(DeckAddressRefused::NOT_PUBLIC, DeckSite::Scryfall);
        }

        $rows = [];
        foreach (is_array($deck['entries'] ?? null) ? $deck['entries'] : [] as $sectionName => $entries) {
            $section = match ((string) $sectionName) {
                'commanders' => 'Commander',
                'sideboard', 'outside' => 'Sideboard',
                'maybeboard' => 'Maybeboard',
                default => 'Deck',
            };
            foreach (self::list($entries) as $entry) {
                $card = is_array($entry['card_digest'] ?? null) ? $entry['card_digest'] : null;
                if ($card === null) {
                    continue;
                }
                $row = self::row(
                    $entry['count'] ?? null,
                    $card['name'] ?? null,
                    $section,
                    '',
                    is_string($entry['finish'] ?? null) ? ImportValues::finish($entry['finish']) : null,
                    $card['id'] ?? null,
                    $card['set'] ?? null,
                    $card['collector_number'] ?? null,
                );
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        $format = is_string($deck['format'] ?? null) ? CardFormat::tryFrom($deck['format']) : null;

        return self::deck($rows, $deck['name'] ?? null, $format, DeckSite::Scryfall);
    }

    /** Deckbox's print view as text: a line per `<br/>`, the page's body only, tags dropped. */
    private static function deckbox(string $html): string
    {
        $body = preg_match('#<body[^>]*>(.*)</body>#is', $html, $match) === 1 ? $match[1] : $html;
        $text = html_entity_decode(strip_tags((string) preg_replace('#<br\s*/?>|</p>#i', "\n", $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(implode("\n", array_map('trim', explode("\n", $text))))."\n";
    }

    /** MTGTop8's text, its sideboard read as the command zone where the deck's format has one. */
    private static function mtgTop8(string $text, ?CardFormat $format): string
    {
        if ($format === null || ! $format->rules()->requiresCommander()) {
            return $text;
        }

        return (string) preg_replace('/^Sideboard[ \t]*(?=\r?$)/mi', 'Commander', $text);
    }

    /**
     * A card of a JSON answer as a row of {@see DeckTableList::write()}, null
     * when it has no name or no count.
     *
     * @return array{quantity: int, name: string, section: string, category: string, finish: ?string, scryfall_id: ?string, set_code: string, set_name: string, collector_number: string}|null
     */
    private static function row(mixed $quantity, mixed $name, string $section, string $category, ?string $finish, mixed $scryfallId, mixed $setCode, mixed $number): ?array
    {
        $name = is_string($name) ? trim((string) preg_replace('/\s+/', ' ', $name)) : '';
        if ($name === '' || ! is_int($quantity) || $quantity < 1) {
            return null;
        }
        $scryfallId = is_string($scryfallId) ? strtolower($scryfallId) : '';

        return [
            'quantity' => $quantity,
            'name' => $name,
            'section' => $section,
            'category' => $category,
            'finish' => $finish,
            'scryfall_id' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $scryfallId) === 1 ? $scryfallId : null,
            'set_code' => is_string($setCode) ? strtolower($setCode) : '',
            'set_name' => '',
            'collector_number' => is_string($number) ? $number : (is_int($number) ? (string) $number : ''),
        ];
    }

    /**
     * @param  list<array{quantity: int, name: string, section: string, category: string, finish: ?string, scryfall_id: ?string, set_code: string, set_name: string, collector_number: string}>  $rows
     * @return array{text: string, name: ?string, format: ?CardFormat}
     */
    private static function deck(array $rows, mixed $name, ?CardFormat $format, DeckSite $site): array
    {
        if ($rows === []) {
            throw new DeckAddressRefused(DeckAddressRefused::UNREADABLE, $site);
        }
        $name = is_string($name) ? trim($name) : '';

        return [
            'text' => DeckTableList::write($rows),
            'name' => $name === '' ? null : mb_substr($name, 0, Deck::NAME_MAX),
            'format' => $format,
        ];
    }

    /**
     * The arrays among a JSON list's items; nothing when it is no list.
     *
     * @return list<array<mixed>>
     */
    private static function list(mixed $items): array
    {
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }
}
