<?php

namespace App\Services;

/**
 * Parses a card search query string into structured tokens.
 *
 * Supported syntax:
 *   - Space-separated name segments: "sol ring" → name LIKE %sol% AND name LIKE %ring%
 *   - set:xxx (aliases: s:, e:)     → filter by set code
 *   - number:xxx (alias: cn:)       → filter by collector number
 *
 * @phpstan-type ParsedSearch array{
 *     name_segments: string[],
 *     normalized_name_segments: string[],
 *     set_code: string|null,
 *     collector_number: string|null
 * }
 */
class CardSearchParser
{
    /**
     * Longer input is cut off: every name segment costs the search its own
     * LIKE and subqueries, and no card name needs more than this.
     */
    public const MAX_QUERY_LENGTH = 150;

    /**
     * Parse a search box's request value: anything but a string (`?q[]=x`)
     * is no search at all.
     *
     * @return ParsedSearch|null
     */
    public static function parseQuery(mixed $value): ?array
    {
        return is_string($value) ? self::parse(trim($value)) : null;
    }

    /**
     * Parse a raw search string into structured filter tokens.
     *
     * Returns null when the input is too short to run a meaningful search
     * (no set/number filter and name query < 2 characters).
     *
     * The result exposes both `name_segments` (raw, as typed) and
     * `normalized_name_segments` (passed through {@see CardNameNormalizer})
     * so legacy consumers that match against `name` keep working while new
     * consumers can match against `searchable_name`.
     *
     * @return ParsedSearch|null
     */
    public static function parse(string $query): ?array
    {
        $query = mb_substr($query, 0, self::MAX_QUERY_LENGTH);

        // Extract "set:xxx" (aliases: s:, e:) tokens.
        $setCode = null;
        $remaining = preg_replace_callback(
            '/\b(?:set|s|e):(\S+)/i',
            function (array $m) use (&$setCode): string {
                $setCode = strtolower($m[1]);

                return '';
            },
            $query
        );

        // Extract "number:xxx" (alias: cn:) tokens.
        $collectorNumber = null;
        $remaining = preg_replace_callback(
            '/\b(?:number|cn):(\S+)/i',
            function (array $m) use (&$collectorNumber): string {
                $collectorNumber = $m[1];

                return '';
            },
            (string) $remaining
        );

        $remaining = trim((string) preg_replace('/\s+/', ' ', $remaining));

        // Require at least a filter or a name query of ≥ 2 characters.
        if (! $setCode && ! $collectorNumber && mb_strlen($remaining) < 2) {
            return null;
        }

        $rawSegments = array_values(
            array_filter(explode(' ', $remaining), fn (string $s) => $s !== '')
        );
        $normalizedRemaining = CardNameNormalizer::normalize($remaining);
        $normalizedSegments = $normalizedRemaining === ''
            ? []
            : array_values(
                array_filter(explode(' ', $normalizedRemaining), fn (string $s) => $s !== '')
            );

        return [
            'name_segments' => $rawSegments,
            'normalized_name_segments' => $normalizedSegments,
            'set_code' => $setCode,
            'collector_number' => $collectorNumber,
        ];
    }
}
