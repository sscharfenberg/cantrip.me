<?php

namespace App\Services\CsvMappers;

/**
 * CSV row mapper for Moxfield exports.
 *
 * Full language names, US condition grades (`Lightly Played`, `Damaged`)
 * and `foil`/`etched` or an empty foil column, read by {@see ImportValues}.
 * Moxfield has no Scryfall ID column — card lookup always uses set code +
 * collector number, the name checked.
 */
class MoxfieldMapper extends AppExportMapper
{
    public function requiredHeaders(): array
    {
        return ['count', 'name', 'edition', 'condition', 'language', 'foil', 'collector number'];
    }

    protected function columns(): array
    {
        return [
            'quantity' => 'count',
            'name' => 'name',
            'set_code' => 'edition',
            'number' => 'collector number',
            'language' => 'language',
            'condition' => 'condition',
            'finish' => 'foil',
            'proxy' => 'proxy',
        ];
    }
}
