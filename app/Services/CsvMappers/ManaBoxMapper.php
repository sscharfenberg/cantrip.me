<?php

namespace App\Services\CsvMappers;

/**
 * ManaBox's collection export (CSV): one row per printing, finish,
 * condition and language, with the Scryfall id, Scryfall's set code and
 * collector number, `normal`/`foil`/`etched`, cantrip.me's own condition
 * values and language codes (`zh_CN`, `zh_TW` for Chinese). Binders are
 * not imported: the container picked on the form takes every card.
 */
class ManaBoxMapper extends AppExportMapper
{
    public function requiredHeaders(): array
    {
        return ['quantity', 'name', 'set code', 'collector number'];
    }

    protected function columns(): array
    {
        return [
            'quantity' => 'quantity',
            'name' => 'name',
            'set_code' => 'set code',
            'number' => 'collector number',
            'scryfall_id' => 'scryfall id',
            'language' => 'language',
            'condition' => 'condition',
            'finish' => 'foil',
            'proxy' => 'proxy',
        ];
    }
}
