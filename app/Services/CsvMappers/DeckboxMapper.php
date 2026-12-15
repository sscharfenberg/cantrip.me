<?php

namespace App\Services\CsvMappers;

/**
 * Deckbox's collection export: Scryfall's set code (`Edition Code`) and a
 * card number of digits only — a variant's letter ("64a") is missing, and
 * a few sets are numbered Deckbox's own way, so the import checks the
 * name and finds such a card by set and name — unless the export carries
 * the optional `Scryfall ID` column, which then decides. Conditions
 * as US grades (`Good (Lightly Played)`), languages by English name, and
 * an etched card marked in `Printing Note` ("Foil Etched") with `Foil`
 * empty.
 */
class DeckboxMapper extends AppExportMapper
{
    public function requiredHeaders(): array
    {
        return ['count', 'name', 'edition code', 'card number'];
    }

    protected function columns(): array
    {
        return [
            'quantity' => 'count',
            'name' => 'name',
            'set_code' => 'edition code',
            'number' => 'card number',
            'scryfall_id' => 'scryfall id',
            'language' => 'language',
            'condition' => 'condition',
            'finish' => 'foil',
        ];
    }

    public function readColumns(): array
    {
        return parent::readColumns() + ['printing note' => 'finish_note'];
    }

    protected function finishValue(array $row, string $finishCell): string
    {
        return str_contains(strtolower($row['printing note'] ?? ''), 'etched') ? 'etched' : $finishCell;
    }
}
