<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\TestCase;

/**
 * The Scryfall sub-commands' `--target`: anything but `live` or `shadow` is
 * refused before a table is touched, so a typo never falls back to the live
 * tables.
 */
class ScryfallTargetOptionTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function commands(): array
    {
        return array_combine($names = [
            'scryfall:bulk',
            'scryfall:sets',
            'scryfall:symbols',
            'scryfall:oracle',
            'scryfall:oracle-tags',
            'scryfall:translations',
            'scryfall:default_cards',
            'scryfall:rulings',
            'scryfall:images',
            'scryfall:resolve-paths',
        ], array_map(fn (string $name): array => [$name], $names));
    }

    #[Test]
    #[DataProvider('commands')]
    public function an_unknown_target_is_refused_before_any_query(string $command): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        try {
            $this->artisan($command, ['--target' => 'shdow'])->run();
            $this->fail("$command accepted --target=shdow");
        } catch (InvalidOptionException $e) {
            $this->assertSame("--target must be 'live' or 'shadow', not 'shdow'.", $e->getMessage());
        }

        $this->assertSame(0, $queries);
    }
}
