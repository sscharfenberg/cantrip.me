<?php

namespace App\Services\CsvMappers;

/**
 * Dragon Shield's MTG Card Manager collection export: an Excel `sep=,` line
 * above the header, Scryfall's set code and card number, no Scryfall id,
 * conditions in camel case (`NearMint`), the finish as `Printing` (`Normal`,
 * `Foil`, `Surge Foil`, empty for nonfoil) and languages by English name.
 * Folders are not imported: the container picked on the form takes every
 * card.
 */
class DragonShieldMapper extends AppExportMapper
{
    public function requiredHeaders(): array
    {
        return ['quantity', 'card name', 'set code', 'card number'];
    }

    protected function columns(): array
    {
        return [
            'quantity' => 'quantity',
            'name' => 'card name',
            'set_code' => 'set code',
            'number' => 'card number',
            'language' => 'language',
            'condition' => 'condition',
            'finish' => 'printing',
        ];
    }
}
