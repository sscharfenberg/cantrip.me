<?php

namespace Tests\Unit\Services;

use App\Services\FormatService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class FormatServiceTest extends TestCase
{
    /**
     * @return array<string, array{0: float, 1: string}>
     */
    public static function durations(): array
    {
        return [
            'nothing' => [0.0, '0ms'],
            'under a second' => [999.0, '999ms'],
            'a fraction rounds to the nearest millisecond' => [1500.75, '1s 501ms'],
            'a fraction below one half rounds down' => [1500.25, '1s 500ms'],
            'every segment' => [3_723_004.0, '1h 2m 3s 4ms'],
            'zero minutes and seconds are left out' => [3_600_000.0, '1h 0ms'],
            'a whole minute' => [60_000.0, '1m 0ms'],
        ];
    }

    #[Test]
    #[DataProvider('durations')]
    public function it_formats_a_duration(float $milliseconds, string $expected): void
    {
        $this->assertSame($expected, (new FormatService)->formatMs($milliseconds));
    }

    /**
     * Carbon 3 measures durations with fractions of a millisecond; PHP's `%`
     * on such a float raises "Implicit conversion … loses precision".
     */
    #[Test]
    public function a_fraction_raises_no_deprecation(): void
    {
        $raised = [];
        set_error_handler(function (int $level, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });

        try {
            (new FormatService)->formatMs(1234.5678);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $raised);
    }
}
