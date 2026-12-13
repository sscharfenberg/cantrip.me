<?php

namespace Tests\Unit\Services;

use App\Services\ImportFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ImportFileTest extends TestCase
{
    #[Test]
    public function normalize_refuses_binary_content_converts_windows_1252_and_drops_the_bom(): void
    {
        $this->assertNull(ImportFile::normalize("PNG\0data"));
        $this->assertSame('Jötun Grunt', ImportFile::normalize(mb_convert_encoding('Jötun Grunt', 'Windows-1252', 'UTF-8')));
        $this->assertSame("Count,Name\n", ImportFile::normalize("\xEF\xBB\xBFCount,Name\n"));
        $this->assertSame('Lim-Dûl', ImportFile::normalize('Lim-Dûl'));
    }

    #[Test]
    public function headers_skip_the_bom_and_excels_placeholder_row_and_read_semicolons(): void
    {
        $this->assertSame(['count', 'name'], ImportFile::headers("\xEF\xBB\xBF Count ,Name\n1,Forest\n"));
        $this->assertSame(['quantity', 'name'], ImportFile::headers("Column1;Column2\nQuantity;Name\n1;Forest\n"));
        $this->assertSame(['quantity', 'name'], ImportFile::headers("\"Column1;Column2\"\nQuantity,Name\n1,Forest\n"));
        $this->assertSame(['quantity', 'name'], ImportFile::headers("Quantity;Name\n1;Forest\n"));
        $this->assertSame([], ImportFile::headers(''));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function tables(): array
    {
        return [
            'a csv file' => ["Count,Name\n1,Forest\n2,Island\n", true],
            'blank lines between rows' => ["Count,Name\n\n1,Forest\n", true],
            'a header only' => ["Count,Name\n", true],
            'a single column' => ["Name\nForest\n", false],
            'a row of another width' => ["Count,Name\n1,Forest,extra\n", false],
            'nothing' => ['', false],
        ];
    }

    #[Test]
    #[DataProvider('tables')]
    public function is_table_needs_two_columns_and_rows_as_wide_as_the_header(string $content, bool $expected): void
    {
        $this->assertSame($expected, ImportFile::isTable($content));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function lists(): array
    {
        return [
            'quantities and names' => ["4 Lightning Bolt\n20 Mountain\n", true],
            'quantities with an x' => ["4x Lightning Bolt\n1x Sol Ring\n", true],
            'MTGO sideboard lines' => ["4 Lightning Bolt\n\nSB: 2 Duress\n", true],
            'headers among the cards' => ["// COMMANDER\n1 Atraxa, Praetors' Voice\n\nCreatures (2)\n1 Birds of Paradise\n1 Llanowar Elves\n", true],
            'more headers than cards' => ["Deck\nCreatures\nSpells\nLands\n1 Forest\n", false],
            'csv rows' => ["Count,Name,Section\n1,Sol Ring,main\n1,Forest,main\n", false],
            'prose' => ["Dear diary,\ntoday I bought cards.\n", false],
            'nothing' => ["\n\n", false],
        ];
    }

    #[Test]
    #[DataProvider('lists')]
    public function is_deck_list_needs_at_least_half_card_lines(string $content, bool $expected): void
    {
        $this->assertSame($expected, ImportFile::isDeckList($content));
    }

    #[Test]
    public function best_match_takes_the_most_specific_source_that_fits(): void
    {
        $required = [
            'moxfield' => ['count', 'name', 'edition'],
            'cantrip' => ['scryfall id', 'count', 'name', 'edition'],
            'archidekt' => ['quantity', 'name', 'edition code'],
        ];

        $this->assertSame('cantrip', ImportFile::bestMatch(['scryfall id', 'count', 'name', 'edition', 'foil'], $required));
        $this->assertSame('moxfield', ImportFile::bestMatch(['count', 'name', 'edition', 'foil'], $required));
        $this->assertSame('archidekt', ImportFile::bestMatch(['quantity', 'name', 'edition code'], $required));
        $this->assertNull(ImportFile::bestMatch(['quantity', 'name'], $required));
    }

    #[Test]
    public function best_match_names_no_source_when_two_fit_equally(): void
    {
        $this->assertNull(ImportFile::bestMatch(['a', 'b', 'c'], ['one' => ['a', 'b'], 'two' => ['b', 'c']]));
        $this->assertSame('three', ImportFile::bestMatch(['a', 'b', 'c'], ['one' => ['a', 'b'], 'two' => ['b', 'c'], 'three' => ['a', 'b', 'c']]));
    }
}
