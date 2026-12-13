<?php

namespace App\Services;

/**
 * What every import file has in common, whichever app wrote it.
 *
 * Files arrive from cantrip.me, Moxfield, Archidekt and the card-scanner
 * apps: comma-, semicolon- or tab-separated tables, or plain deck lists. The upload
 * turns them into clean UTF-8 text once ({@see normalize()}); detection and
 * the imports then read the header row the same way ({@see readHeader()}),
 * and the upload tells a table from a deck list ({@see isTable()},
 * {@see isDeckList()}) and recognises the app from the headers
 * ({@see bestMatch()}).
 */
final class ImportFile
{
    /**
     * An upload's content as UTF-8 text without a byte order mark, or null
     * when it is no text at all (a null byte: a binary file).
     */
    public static function normalize(string $content): ?string
    {
        if (str_contains($content, "\0")) {
            return null;
        }

        if (! mb_check_encoding($content, 'UTF-8')) {
            $converted = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
            if ($converted === false) {
                return null;
            }
            $content = $converted;
        }

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return $content;
    }

    /**
     * Read a table up to and including its header row: step over a byte
     * order mark and an extra first line — the placeholder names Excel's
     * data import writes ("Column1;Column2;…"), or the `sep=,` line that
     * tells Excel the delimiter (Dragon Shield) — then take the delimiter
     * from that line or the header.
     *
     * @param  resource  $handle  at the start of the file
     * @return array{headers: list<string>, delimiter: string}|null null when
     *                                                              the file has no header row
     */
    public static function readHeader($handle): ?array
    {
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $position = ftell($handle);
        $firstLine = fgets($handle);
        $named = $firstLine === false ? null : self::separatorLineDelimiter($firstLine);
        if ($firstLine === false || ($named === null && ! self::isExcelPlaceholderLine($firstLine))) {
            fseek($handle, (int) $position);
        }

        $delimiter = $named ?? self::detectDelimiter($handle);

        $row = fgetcsv($handle, separator: $delimiter, escape: '\\');
        if (! is_array($row) || $row === [null]) {
            return null;
        }

        return [
            'headers' => array_map(fn (mixed $cell): string => (string) $cell, $row),
            'delimiter' => $delimiter,
        ];
    }

    /**
     * The header names of a table, lower case and trimmed the way the
     * mappers name their required headers; empty when there is none.
     *
     * @return list<string>
     */
    public static function headers(string $content): array
    {
        $stream = self::stream($content);
        $header = self::readHeader($stream);
        fclose($stream);

        return $header === null
            ? []
            : array_map(fn (string $name): string => strtolower(trim($name)), $header['headers']);
    }

    /**
     * Whether the text reads as a table: a header of at least two columns,
     * and the first rows below it just as wide. Blank lines don't count.
     */
    public static function isTable(string $content): bool
    {
        $stream = self::stream($content);
        $header = self::readHeader($stream);
        if ($header === null || count($header['headers']) < 2) {
            fclose($stream);

            return false;
        }

        $width = count($header['headers']);
        $checked = 0;
        while ($checked < 5 && ($row = fgetcsv($stream, separator: $header['delimiter'], escape: '\\')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== $width) {
                fclose($stream);

                return false;
            }
            $checked++;
        }
        fclose($stream);

        return true;
    }

    /**
     * Whether the text plainly is a deck list: at least half of its lines are
     * card lines with a quantity, then a space and a name ("4 Lightning Bolt",
     * "1x Sol Ring", MTGO's "SB: 2 Duress", "4⇥Lightning Bolt" out of a
     * spreadsheet), and the rest headers, titles and dividers. A table's rows
     * have no space after the quantity ("1,Sol Ring,main") or more cells
     * after a tab (Delver Lens's "1x⇥Sol Ring⇥…"). Checked before
     * {@see isTable()}, which a list of names with one comma each
     * ("1 Atraxa, Praetors' Voice") would pass too.
     */
    public static function isDeckList(string $content): bool
    {
        $lines = array_filter(
            preg_split('/\r\n|\r|\n/', $content) ?: [],
            fn (string $line): bool => trim($line) !== '',
        );
        if ($lines === []) {
            return false;
        }

        $cardLines = count(array_filter(
            $lines,
            fn (string $line): bool => preg_match('/^\s*(SB: *)?\d+ *x?(?: +\S|\t+[^\t]+$)/i', rtrim($line)) === 1,
        ));

        return $cardLines > 0 && $cardLines * 2 >= count($lines);
    }

    /**
     * The delimiter of a table, read from its first line: a tab or a
     * semicolon when the line has more of it than of the other two
     * (Delver Lens writes tabs), otherwise a comma.
     *
     * @param  string|resource  $input  the text, or a stream at its first line (left where it was)
     */
    public static function detectDelimiter($input): string
    {
        if (is_string($input)) {
            $firstLine = strtok($input, "\n") ?: '';
        } else {
            $position = ftell($input);
            $firstLine = fgets($input) ?: '';
            fseek($input, $position);
        }

        $counts = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $delimiter = array_key_first($counts);

        return $counts[$delimiter] > $counts[','] ? (string) $delimiter : ',';
    }

    /**
     * The source whose required headers a file has. When several fit, the
     * one requiring the most wins — the most specific: cantrip.me's
     * collection file has every column Moxfield's has, plus a Scryfall ID.
     * Null when none fits, or the best two fit equally.
     *
     * @param  list<string>  $headers  lower case, as {@see headers()} gives them
     * @param  array<string, list<string>>  $requiredHeaders  source → its mapper's required headers
     */
    public static function bestMatch(array $headers, array $requiredHeaders): ?string
    {
        $fits = array_filter(
            $requiredHeaders,
            fn (array $required): bool => array_diff($required, $headers) === [],
        );
        if ($fits === []) {
            return null;
        }

        $sizes = array_map('count', $fits);
        arsort($sizes);
        $ranked = array_keys($sizes);
        if (count($ranked) > 1 && $sizes[$ranked[0]] === $sizes[$ranked[1]]) {
            return null;
        }

        return (string) $ranked[0];
    }

    /**
     * Excel's data import on the Mac puts a line of placeholder names
     * ("Column1;Column2;…") above the real header, quoted or not, with
     * either delimiter.
     */
    private static function isExcelPlaceholderLine(string $line): bool
    {
        return preg_match('/^"?Column\d+([;,\t]Column\d+)*"?$/i', trim($line)) === 1;
    }

    /**
     * The delimiter an Excel `sep=` line names ("sep=,", quoted or not), or
     * null when the line is none.
     */
    private static function separatorLineDelimiter(string $line): ?string
    {
        return preg_match('/^"?sep=([,;\t])"?$/i', rtrim($line, "\r\n"), $match) === 1 ? $match[1] : null;
    }

    /**
     * The text as a readable stream.
     *
     * @return resource
     */
    private static function stream(string $content)
    {
        /** @var resource $stream php://memory always opens */
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
