<?php

namespace App\Services\CsvMappers;

/**
 * Delver Lens's collection export: tab-separated, the count written `2x`,
 * names folded to ASCII, the set by name only (`Edition`) beside its
 * collector number, and the Scryfall id where the user exports it.
 */
class DelverLensMapper extends AppExportMapper
{
    public function requiredHeaders(): array
    {
        return ['quantityx', 'name'];
    }

    protected function columns(): array
    {
        return [
            'quantity' => 'quantityx',
            'name' => 'name',
            'set_name' => 'edition',
            'number' => "collector's number",
            'scryfall_id' => 'scryfall id',
            'language' => 'language',
            'condition' => 'condition',
            'finish' => 'foil',
        ];
    }
}
