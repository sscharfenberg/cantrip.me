<?php

namespace Tests\Unit\Services;

use App\Services\CsvCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CsvCellTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cells(): array
    {
        return [
            'formula' => ['=1+1', "'=1+1"],
            'plus (a real card name)' => ['+2 Mace', "'+2 Mace"],
            'minus' => ['-5', "'-5"],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'tab' => ["\t=1", "'\t=1"],
            'carriage return' => ["\r=1", "'\r=1"],
            'plain text' => ['Ramp', 'Ramp'],
            'apostrophe text' => ["'Tis the season", "'Tis the season"],
            'empty' => ['', ''],
        ];
    }

    #[Test]
    #[DataProvider('cells')]
    public function a_cell_round_trips_and_never_starts_with_a_formula_character(string $value, string $written): void
    {
        $this->assertSame($written, CsvCell::text($value));
        $this->assertSame($value, CsvCell::untext(CsvCell::text($value)));
    }
}
