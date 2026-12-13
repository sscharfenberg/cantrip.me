<?php

namespace App\Enums;

use App\Contracts\DeckCsvRowMapper;
use App\Services\DeckCsvMappers\ArchidektDeckMapper;
use App\Services\DeckCsvMappers\CantripDeckMapper;
use App\Services\ImportFile;

/**
 * Supported source formats for deck CSV imports.
 *
 * Distinct from {@see ImportSource} (collection-side) because deck rows
 * map to a different shape — deck_cards quantity / zone / category /
 * commander role, not card-stack condition / finish / language.
 */
enum DeckImportSource: string
{
    case Cantrip = 'cantrip';
    case Archidekt = 'archidekt';

    /** The mapper that reads this source's rows. */
    public function mapper(): DeckCsvRowMapper
    {
        return match ($this) {
            self::Cantrip => new CantripDeckMapper,
            self::Archidekt => new ArchidektDeckMapper,
        };
    }

    /**
     * The source a file comes from, recognised by its header row
     * ({@see ImportFile::bestMatch()}); null when no source fits.
     *
     * @param  list<string>  $headers  lower case, as {@see ImportFile::headers()} gives them
     */
    public static function detect(array $headers): ?self
    {
        $required = [];
        foreach (self::cases() as $source) {
            $required[$source->value] = $source->mapper()->requiredHeaders();
        }

        $match = ImportFile::bestMatch($headers, $required);

        return $match === null ? null : self::from($match);
    }
}
