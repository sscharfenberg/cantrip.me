<?php

namespace Tests\Unit\Services;

use App\Contracts\CsvRowMapper;
use App\Contracts\DeckCsvRowMapper;
use App\Enums\DeckImportSource;
use App\Enums\ImportSource;
use App\Services\ImportFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The columns each import mapper lists ({@see CsvRowMapper::readColumns()}),
 * which the import help page shows, are the columns it reads: a row cut down
 * to them maps exactly like the whole row. The rows are the real exports in
 * `tests/Fixtures/exports/`, and for the files without one a row with every
 * column of the export filled.
 */
class ImportColumnsTest extends TestCase
{
    private const EXPORTS = __DIR__.'/../../Fixtures/exports/';

    /**
     * @return array<string, array{0: CsvRowMapper|DeckCsvRowMapper, 1: string}>
     */
    public static function exports(): array
    {
        $file = fn (string $path): string => (string) file_get_contents(self::EXPORTS.$path);

        return [
            'cantrip.me collection' => [
                ImportSource::Cantrip->mapper(),
                "Scryfall ID,Count,Name,Edition,Condition,Language,Foil,Last Modified,Collector Number,Container,Container ID,Proxy\n"
                ."0b3c3a47-5a1d-4f0e-9c1c-2c3f6a8c9d10,2,\"=\"\"Sol Ring\"\"\",c21,played,de,etched,2026-12-01 10:00:00,263,Box,7d1f5c3a-2b4e-4f6a-8c9d-0e1f2a3b4c5d,true\n",
            ],
            'Moxfield collection' => [ImportSource::Moxfield->mapper(), $file('moxfield/collection.csv')],
            'Archidekt collection' => [
                ImportSource::Archidekt->mapper(),
                "Quantity,Name,Finish,Condition,Date Added,Language,Purchase Price,Tags,Edition Name,Edition Code,Multiverse Id,Scryfall ID,MTGO ID,Collector Number\n"
                ."3,Sol Ring,Foil,LP,2026-12-01,DE,1.20,Ramp,Commander 2021,C21,523131,0b3c3a47-5a1d-4f0e-9c1c-2c3f6a8c9d10,94512,263\n",
            ],
            'ManaBox collection' => [ImportSource::ManaBox->mapper(), $file('manabox/collection.csv')],
            'Delver Lens collection' => [ImportSource::DelverLens->mapper(), $file('delver-lens/collection.csv')],
            'Dragon Shield collection' => [ImportSource::DragonShield->mapper(), $file('dragon-shield/collection.csv')],
            'Deckbox collection' => [ImportSource::Deckbox->mapper(), $file('deckbox/collection.csv')],
            'cantrip.me deck' => [
                DeckImportSource::Cantrip->mapper(),
                "Role,Deck Card ID,Scryfall ID,Name,Edition,Collector Number,Count,Zone,Category,Is Partner,Card Stack ID,Finish,Language,Proxy\n"
                ."partner,1f2e3d4c-5b6a-4978-8a9b-0c1d2e3f4a5b,0b3c3a47-5a1d-4f0e-9c1c-2c3f6a8c9d10,\"=\"\"Akiri\"\"\",znr,212,1,side,Voltron,true,7d1f5c3a-2b4e-4f6a-8c9d-0e1f2a3b4c5d,etched,de,true\n",
            ],
            'Archidekt deck' => [DeckImportSource::Archidekt->mapper(), $file('archidekt/deck-omnomnomnath.csv')],
            'Archidekt deck with secondary categories' => [DeckImportSource::Archidekt->mapper(), $file('archidekt/deck-equipment-voltron.csv')],
            'Archidekt deck with finish and language' => [
                DeckImportSource::Archidekt->mapper(),
                "Quantity,Name,Finish,Condition,Language,Edition Code,Category,Collector Number,Scryfall ID\n"
                ."1,Sol Ring,Etched,NM,JP,c21,Ramp,263,0b3c3a47-5a1d-4f0e-9c1c-2c3f6a8c9d10\n",
            ],
        ];
    }

    #[Test]
    #[DataProvider('exports')]
    public function a_row_cut_down_to_the_listed_columns_maps_like_the_whole_row(CsvRowMapper|DeckCsvRowMapper $mapper, string $content): void
    {
        $listed = $mapper->readColumns();
        $mapped = 0;
        foreach (self::rows($content) as $line => $row) {
            $whole = $mapper->mapRow($row);
            $this->assertEquals($whole, $mapper->mapRow(array_intersect_key($row, $listed)), "row {$line}");
            $mapped += $whole === null ? 0 : 1;
        }

        $this->assertGreaterThan(0, $mapped, 'no row of the export maps to a card');
    }

    #[Test]
    public function every_required_column_is_listed_and_every_field_has_a_description_on_the_help_page(): void
    {
        $fields = [];
        foreach (['en', 'de'] as $locale) {
            $messages = json_decode((string) file_get_contents(resource_path("app/lang/{$locale}.json")), true);
            $fields[$locale] = array_keys($messages['pages']['help']['import']['fields'] ?? []);
        }

        foreach ([...ImportSource::cases(), ...DeckImportSource::cases()] as $source) {
            $mapper = $source->mapper();
            $listed = $mapper->readColumns();
            $label = $source::class.'::'.$source->name;

            $this->assertSame([], array_values(array_diff($mapper->requiredHeaders(), array_keys($listed))), $label);
            foreach ($listed as $header => $field) {
                $this->assertSame(strtolower(trim($header)), $header, $label);
                $this->assertContains($field, $fields['en'], "{$label}: {$header}");
                $this->assertContains($field, $fields['de'], "{$label}: {$header}");
            }
        }
    }

    /**
     * The file's rows keyed by lower case header, as the imports read them.
     *
     * @return array<int, array<string, string>>
     */
    private static function rows(string $content): array
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, (string) ImportFile::normalize($content));
        rewind($handle);
        $header = ImportFile::readHeader($handle);
        self::assertNotNull($header);
        $columns = array_map(fn (string $name): string => strtolower(trim($name)), $header['headers']);

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, separator: $header['delimiter'], escape: '\\')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            $row = [];
            foreach ($columns as $index => $name) {
                $row[$name] = (string) ($cells[$index] ?? '');
            }
            $rows[$line] = $row;
        }
        fclose($handle);

        return $rows;
    }
}
