<?php

namespace App\Services;

/**
 * Keeps a CSV cell from being read as a formula by a spreadsheet.
 *
 * Excel and LibreOffice evaluate a cell that starts with `=`, `+`, `-` or
 * `@` (and treat a leading tab or carriage return the same way), so text a
 * user typed — a deck category, a container name — could run a formula on
 * the machine of whoever opens someone else's export. Such a cell is written
 * with a leading apostrophe, the spreadsheet's own "this is text" marker,
 * and cantrip's importers take that apostrophe off again.
 */
class CsvCell
{
    private const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * The cell as written to an export.
     */
    public static function text(string $value): string
    {
        if ($value !== '' && in_array($value[0], self::FORMULA_STARTS, true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * The cell as read from one of cantrip's own exports.
     */
    public static function untext(string $value): string
    {
        if (strlen($value) > 1 && $value[0] === "'" && in_array($value[1], self::FORMULA_STARTS, true)) {
            return substr($value, 1);
        }

        return $value;
    }
}
