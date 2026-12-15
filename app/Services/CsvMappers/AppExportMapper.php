<?php

namespace App\Services\CsvMappers;

use App\Contracts\CsvRowMapper;

/**
 * A collection export of a card-scanner app: one column per field, named
 * the app's way, and the values read by {@see ImportValues}.
 *
 * The apps let the user choose the exported columns, so only what finds a
 * card and its count is required; every other field is read where the file
 * has it. A value the file has but {@see ImportValues} does not know is
 * named in the row's `unread`: the import takes the default and reports it.
 */
abstract class AppExportMapper implements CsvRowMapper
{
    /**
     * The app's column for each field, lower case: `quantity`, `name`,
     * `set_code` or `set_name`, `number`, `scryfall_id`, `language`,
     * `condition`, `finish`, `proxy`. A field the app does not export is
     * left out.
     *
     * @return array<string, string>
     */
    abstract protected function columns(): array;

    public function readColumns(): array
    {
        return array_flip($this->columns());
    }

    public function mapRow(array $row): ?array
    {
        $columns = $this->columns();
        $cell = fn (string $field): string => isset($columns[$field]) ? trim($row[$columns[$field]] ?? '') : '';

        $amount = preg_match('/^(\d+)\s*x?$/i', $cell('quantity'), $match) === 1 ? (int) $match[1] : 0;
        if ($amount < 1) {
            return null;
        }

        $languageValue = $cell('language');
        $conditionValue = $cell('condition');
        $finishValue = $this->finishValue($row, $cell('finish'));
        $language = ImportValues::language($languageValue);
        $condition = ImportValues::condition($conditionValue);
        $finish = ImportValues::finish($finishValue);

        return [
            'scryfall_id' => $cell('scryfall_id') ?: null,
            'set_code' => strtolower($cell('set_code')),
            'set_name' => $cell('set_name'),
            'collector_number' => $cell('number'),
            'amount' => $amount,
            'name' => $cell('name'),
            'language' => $language,
            'condition' => $condition,
            'finish' => $finish ?? 'nonfoil',
            'proxy' => in_array(strtolower($cell('proxy')), ['true', 'yes', '1'], true),
            'unread' => ImportValues::unread([
                'language' => [$languageValue, $language],
                'condition' => [$conditionValue, $condition],
                'finish' => [$finishValue, $finish],
            ]),
        ];
    }

    /**
     * The value the row's finish is read from: the finish column's, unless
     * the app keeps part of it elsewhere.
     *
     * @param  array<string, string>  $row
     */
    protected function finishValue(array $row, string $finishCell): string
    {
        return $finishCell;
    }
}
