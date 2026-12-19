<?php

namespace App\Services;

class FormatService
{
    /**
     * Format a duration in milliseconds to a human-readable string.
     *
     * Breaks the value down into hours, minutes, seconds and milliseconds,
     * omitting zero-valued segments for brevity (e.g. "2m 30s 150ms"). The
     * duration is rounded to whole milliseconds first: Carbon measures with
     * fractions, and PHP's `%` takes whole numbers only (a fraction raises a
     * deprecation).
     *
     * @param  float  $input  Duration in milliseconds.
     */
    public function formatMs(float $input): string
    {
        $total = (int) round($input);
        $ms = $total % 1000;
        $seconds = intdiv($total, 1000) % 60;
        $minutes = intdiv($total, 60_000) % 60;
        $hours = intdiv($total, 3_600_000);

        $dateString = $ms.'ms';
        if ($seconds > 0) {
            $dateString = $seconds.'s '.$dateString;
        }
        if ($minutes > 0) {
            $dateString = $minutes.'m '.$dateString;
        }
        if ($hours > 0) {
            $dateString = $hours.'h '.$dateString;
        }

        return $dateString;
    }

    /**
     * Format a byte count to a human-readable size string.
     *
     * Automatically selects the most appropriate unit (B, KB, MB, GB, TB)
     * based on magnitude and rounds to the given precision.
     *
     * @param  int|float  $bytes  The number of bytes.
     * @param  int  $precision  Decimal places to round to.
     */
    public function formatBytes(int|float $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= pow(1024, $pow);
        // this will also work in place of the above line:
        // $bytes /= (1 << (10 * $pow));

        return round($bytes, $precision).$units[$pow];
    }
}
