<?php

namespace App\Services\DeckList;

use App\Services\CsvMappers\ImportValues;
use App\Services\DeckSites\DeckSiteReader;
use App\Services\ImportFile;
use App\Services\ImportPrintings;
use Illuminate\Support\Facades\DB;

/**
 * A deck table no deck CSV source reads, as a deck list for the list import.
 *
 * The card-scanner apps export decks as tables of their own: Deckbox's
 * `Count,Name,Section` (with `Scryfall ID` where the user ticks it), Delver
 * Lens's tab-separated `QuantityX`, `Is Commander?` and `Scryfall ID`, Dragon
 * Shield's `Card Type,Quantity,Card Name`. None of them marks the commander
 * reliably, so instead of the deck CSV import they go through the list
 * import's review, which asks for the command zone. Every section is written
 * under its header, the main deck under `Deck` too: a list that opens with
 * cards leads with its command zone ({@see DeckListResolver}), and a table's
 * first row is only the first by name or by type. Any table with a count
 * and a card name column is read so: one line per row, the printing kept as
 * `(SET) number` where a Scryfall id or set and number find it
 * ({@see ImportPrintings}; an `Edition` is tried as a set code, as Moxfield
 * writes it, and as a set name, as Delver Lens does), `*F*`/`*E*` for a foil
 * or etched card, and a `Commander`, `Sideboard` or `Maybeboard` section
 * where a section column places it. A category column (an Archidekt CSV
 * without the columns its deck import needs) is handed on as `[Category]`,
 * which the list parser reads as a zone, a type or a custom group.
 */
final class DeckTableList
{
    private const QUANTITY = ['quantity', 'count', 'quantityx', 'qty', 'amount'];

    private const NAME = ['name', 'card name', 'card'];

    private const SECTION = ['section', 'board', 'zone'];

    private const CATEGORY = ['category', 'categories'];

    private const COMMANDER_FLAG = ['is commander?', 'commander'];

    private const SCRYFALL_ID = ['scryfall id'];

    private const SET_CODE = ['set code', 'edition code'];

    private const SET_NAME = ['set name', 'edition'];

    private const NUMBER = ['collector number', "collector's number", 'card number'];

    private const FINISH = ['foil', 'finish', 'printing'];

    /** @var array<string, string> a section column's value → the list's section header */
    private const SECTIONS = [
        'commander' => 'Commander',
        'command' => 'Commander',
        'companion' => 'Companion',
        'sideboard' => 'Sideboard',
        'side' => 'Sideboard',
        'maybeboard' => 'Maybeboard',
        'maybe' => 'Maybeboard',
        'considering' => 'Maybeboard',
    ];

    /** The order the sections are written in; the main deck is `Deck`. */
    private const ORDER = ['Commander', 'Companion', 'Deck', 'Sideboard', 'Maybeboard'];

    /**
     * The table as a deck list; the app it comes from where its headers say
     * (`deckbox`, `delverlens`, `dragonshield`), and `deckbox_scryfall_id`
     * as hint for a Deckbox export without its optional Scryfall ID column.
     * Null when the table has no count and card name column, or no card.
     *
     * @return array{text: string, app: ?string, hint: ?string}|null
     */
    public static function convert(string $content): ?array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $header = ImportFile::readHeader($stream);
        if ($header === null) {
            fclose($stream);

            return null;
        }
        $columns = [];
        foreach ($header['headers'] as $index => $name) {
            $columns[strtolower(trim($name))] ??= $index;
        }
        $column = function (array $names) use ($columns): ?int {
            foreach ($names as $name) {
                if (isset($columns[$name])) {
                    return $columns[$name];
                }
            }

            return null;
        };
        $quantityColumn = $column(self::QUANTITY);
        $nameColumn = $column(self::NAME);
        if ($quantityColumn === null || $nameColumn === null) {
            fclose($stream);

            return null;
        }

        $cell = fn (array $row, ?int $index): string => $index === null ? '' : trim((string) ($row[$index] ?? ''));
        $rows = [];
        while (($row = fgetcsv($stream, separator: $header['delimiter'], escape: '\\')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $name = trim((string) preg_replace('/\s+/', ' ', $cell($row, $nameColumn)));
            if ($name === '' || preg_match('/^(\d+)\s*x?$/i', $cell($row, $quantityColumn), $match) !== 1 || (int) $match[1] < 1) {
                continue;
            }
            $scryfallId = strtolower($cell($row, $column(self::SCRYFALL_ID)));
            $setName = $cell($row, $column(self::SET_NAME));
            $setCode = $cell($row, $column(self::SET_CODE));
            if ($setCode === '' && preg_match('/^[A-Za-z0-9]{2,6}$/', $setName) === 1) {
                $setCode = $setName;
            }
            $rows[] = [
                'quantity' => (int) $match[1],
                'name' => $name,
                'section' => self::section($cell($row, $column(self::SECTION)), $cell($row, $column(self::COMMANDER_FLAG))),
                'category' => self::category($cell($row, $column(self::CATEGORY))),
                'finish' => ImportValues::finish($cell($row, $column(self::FINISH))),
                'scryfall_id' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $scryfallId) === 1 ? $scryfallId : null,
                'set_code' => strtolower($setCode),
                'set_name' => $setName,
                'collector_number' => $cell($row, $column(self::NUMBER)),
            ];
        }
        fclose($stream);
        if ($rows === []) {
            return null;
        }

        $app = self::app(array_map('strval', array_keys($columns)));

        return [
            'text' => self::write($rows),
            'app' => $app,
            'hint' => $app === 'deckbox' && ! isset($columns['scryfall id']) ? 'deckbox_scryfall_id' : null,
        ];
    }

    /**
     * Rows of cards as a deck list: each section under its header, in the
     * order of {@see ORDER}, a line per row with the printing its Scryfall id
     * or set and number find ({@see ImportPrintings}). The deck sites' exports
     * are written so too ({@see DeckSiteReader}).
     *
     * @param  list<array{quantity: int, name: string, section: string, category: string, finish: ?string, scryfall_id: ?string, set_code: string, set_name: string, collector_number: string}>  $rows  each `section` one of {@see ORDER}
     */
    public static function write(array $rows): string
    {
        $printings = self::printings(ImportPrintings::resolve($rows));
        $sections = [];
        foreach ($rows as $key => $row) {
            $sections[$row['section']][] = self::line($row, $printings[$key] ?? null);
        }

        $text = [];
        foreach (self::ORDER as $section) {
            if (! isset($sections[$section])) {
                continue;
            }
            $text[] = $section;
            array_push($text, ...$sections[$section]);
        }

        return implode("\n", $text)."\n";
    }

    /** The list section a row belongs to: its section column's, `Commander` where it is flagged as one. */
    private static function section(string $section, string $commanderFlag): string
    {
        $flag = strtolower($commanderFlag);
        if ($flag !== '' && ! in_array($flag, ['no', 'false', '0', 'n'], true)) {
            return 'Commander';
        }

        return self::SECTIONS[strtolower($section)] ?? 'Deck';
    }

    /**
     * A category cell's first category, without the characters that would
     * end it inside the list's `[…]`; empty when there is none.
     */
    private static function category(string $value): string
    {
        return self::categoryName(explode(',', $value)[0]);
    }

    /**
     * A category's name without the characters that would end it inside the
     * list's `[…]`, a comma included: the list reads `[A, B]` as two
     * categories, so "Removal, Single" is written "Removal Single".
     */
    public static function categoryName(string $name): string
    {
        return trim((string) preg_replace(['/[\[\]{}^#*,]+/', '/\s+/'], ' ', trim($name)));
    }

    /**
     * Set code and collector number of each found printing, keys kept.
     *
     * @param  array<array-key, ?string>  $ids
     * @return array<array-key, array{code: string, number: string}>
     */
    private static function printings(array $ids): array
    {
        $found = array_values(array_unique(array_filter($ids)));
        $byId = [];
        foreach (array_chunk($found, 1000) as $chunk) {
            $printings = DB::table('default_cards')
                ->join('sets', 'sets.id', '=', 'default_cards.set_id')
                ->whereIn('default_cards.id', $chunk)
                ->get(['default_cards.id', 'sets.code', 'default_cards.collector_number']);
            foreach ($printings as $printing) {
                $byId[(string) $printing->id] = ['code' => (string) $printing->code, 'number' => (string) $printing->collector_number];
            }
        }

        $printings = [];
        foreach ($ids as $key => $id) {
            if ($id !== null && isset($byId[$id])) {
                $printings[$key] = $byId[$id];
            }
        }

        return $printings;
    }

    /**
     * A row as a card line: `2 Name (SET) number *F*`, the printing left out
     * where none was found or the list grammar could not read it back.
     *
     * @param  array{quantity: int, name: string, category: string, finish: ?string, ...}  $row
     * @param  array{code: string, number: string}|null  $printing
     */
    private static function line(array $row, ?array $printing): string
    {
        $line = $row['quantity'].' '.$row['name'];
        if ($printing !== null
            && preg_match('/^[A-Za-z0-9]{2,6}$/', $printing['code']) === 1
            && preg_match('/^[A-Za-z0-9★†.\-]+$/u', $printing['number']) === 1) {
            $line .= ' ('.strtoupper($printing['code']).') '.$printing['number'];
        }
        if ($row['category'] !== '') {
            $line .= ' ['.$row['category'].']';
        }

        return $line.match ($row['finish']) {
            'foil' => ' *F*',
            'etched' => ' *E*',
            default => '',
        };
    }

    /**
     * The app a table comes from, by its headers.
     *
     * @param  list<string>  $headers
     */
    private static function app(array $headers): ?string
    {
        $has = fn (string ...$names): bool => array_diff($names, $headers) === [];

        return match (true) {
            $has('quantityx') => 'delverlens',
            $has('count', 'name', 'section') => 'deckbox',
            $has('card type', 'quantity', 'card name') => 'dragonshield',
            default => null,
        };
    }
}
