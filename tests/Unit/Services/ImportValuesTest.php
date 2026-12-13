<?php

namespace Tests\Unit\Services;

use App\Services\CsvMappers\ImportValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The scanner apps' words for a copy's language, condition and finish:
 * every spelling the demo exports use, read into cantrip.me's values, and
 * null for one no app is known to write.
 */
class ImportValuesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function languages(): array
    {
        return [
            'empty is English' => ['', 'en'],
            'ManaBox code' => ['de', 'de'],
            'ManaBox simplified Chinese' => ['zh_CN', 'zhs'],
            'ManaBox traditional Chinese' => ['zh_TW', 'zht'],
            'English name' => ['Japanese', 'ja'],
            "Deckbox's Chinese" => ['Chinese', 'zhs'],
            "Deckbox's traditional Chinese" => ['Traditional Chinese', 'zht'],
            'Moxfield simplified Chinese' => ['Simplified Chinese', 'zhs'],
            'upper case code' => ['JP', 'ja'],
            'unknown' => ['Klingon', null],
        ];
    }

    #[Test]
    #[DataProvider('languages')]
    public function a_language_is_read_whatever_the_spelling(string $value, ?string $expected): void
    {
        $this->assertSame($expected, ImportValues::language($value));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function conditions(): array
    {
        return [
            'empty' => ['', null],
            'ManaBox value' => ['near_mint', 'near_mint'],
            'Dragon Shield camel case' => ['NearMint', 'near_mint'],
            'Dragon Shield good' => ['Good', 'good'],
            "Deckbox's good" => ['Good (Lightly Played)', 'light_played'],
            'Deckbox heavily played' => ['Heavily Played', 'poor'],
            'Moxfield moderately played' => ['Moderately Played', 'played'],
            'abbreviation' => ['EX', 'excellent'],
            'unknown' => ['Gem Mint 10', null],
        ];
    }

    #[Test]
    #[DataProvider('conditions')]
    public function a_condition_is_read_whatever_the_spelling(string $value, ?string $expected): void
    {
        $this->assertSame($expected, ImportValues::condition($value));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function finishes(): array
    {
        return [
            'empty' => ['', 'nonfoil'],
            'ManaBox normal' => ['normal', 'nonfoil'],
            'ManaBox etched' => ['etched', 'etched'],
            'Dragon Shield foil' => ['Foil', 'foil'],
            'Dragon Shield named foil' => ['Surge Foil', 'foil'],
            "Deckbox's printing note" => ['Foil Etched', 'etched'],
            'unknown' => ['Shiny', null],
        ];
    }

    #[Test]
    #[DataProvider('finishes')]
    public function a_finish_is_read_whatever_the_spelling(string $value, ?string $expected): void
    {
        $this->assertSame($expected, ImportValues::finish($value));
    }

    #[Test]
    public function unread_names_each_value_that_was_there_and_could_not_be_read(): void
    {
        $this->assertSame(
            ['language' => 'Klingon', 'finish' => 'Shiny'],
            ImportValues::unread([
                'language' => [' Klingon ', null],
                'condition' => ['', null],
                'finish' => ['Shiny', null],
                'proxy' => ['true', 'true'],
            ]),
        );
    }
}
