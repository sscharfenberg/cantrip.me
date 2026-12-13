<?php

namespace App\Enums;

use App\Contracts\CsvRowMapper;
use App\Services\CsvMappers\ArchidektMapper;
use App\Services\CsvMappers\CantripMapper;
use App\Services\CsvMappers\DeckboxMapper;
use App\Services\CsvMappers\DelverLensMapper;
use App\Services\CsvMappers\DragonShieldMapper;
use App\Services\CsvMappers\ManaBoxMapper;
use App\Services\CsvMappers\MoxfieldMapper;
use App\Services\ImportFile;

/**
 * Supported CSV import source formats.
 *
 * Each case maps to a CsvRowMapper implementation that handles
 * column mapping and value normalization for that source.
 */
enum ImportSource: string
{
    case Cantrip = 'cantrip';
    case Moxfield = 'moxfield';
    case Archidekt = 'archidekt';
    case ManaBox = 'manabox';
    case DelverLens = 'delverlens';
    case DragonShield = 'dragonshield';
    case Deckbox = 'deckbox';

    /** The mapper that reads this source's rows. */
    public function mapper(): CsvRowMapper
    {
        return match ($this) {
            self::Cantrip => new CantripMapper,
            self::Moxfield => new MoxfieldMapper,
            self::Archidekt => new ArchidektMapper,
            self::ManaBox => new ManaBoxMapper,
            self::DelverLens => new DelverLensMapper,
            self::DragonShield => new DragonShieldMapper,
            self::Deckbox => new DeckboxMapper,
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
