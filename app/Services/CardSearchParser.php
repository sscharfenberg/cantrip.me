<?php

namespace App\Services;

/**
 * Parses a card search query string into structured tokens.
 *
 * Supported syntax:
 *   - Space-separated name segments: "sol ring" → name LIKE %sol% AND name LIKE %ring%
 *   - set:xxx (aliases: s:, e:)     → filter by set code
 *   - number:xxx (alias: cn:)       → filter by collector number
 *   - t:xxx (type:)                 → type line contains xxx
 *   - o:xxx (oracle:)               → rules text of any face contains xxx
 *   - mv, cmc, manavalue            → mana value, with : = != < <= > >=
 *   - r:xxx (rarity:)               → rarity, with : = != < <= > >=
 *   - c:xxx (color:, colour:)       → colours, with : = != < <= > >= (`:` means at least these)
 *   - id:xxx (identity:, ci:)       → colour identity, likewise (`:` means at most these)
 *   - a `-` before any token negates it: -t:land, -set:sld
 *   - a value with spaces goes in double quotes: o:"draw a card"
 *
 * Only these prefixes are tokens, so a name like "Circle of Protection: Red"
 * stays a name. A token whose value is empty or unknown (`r:`, `mv>=x`,
 * `c:purple`) is dropped, so a query being typed narrows step by step
 * instead of turning into a name search for "r:".
 *
 * @phpstan-type CardFilter array{
 *     field: 'type'|'oracle'|'mv'|'rarity'|'color'|'identity'|'set'|'number',
 *     negated: bool,
 *     operator: string,
 *     value: string|float|list<string>
 * }
 * @phpstan-type ParsedSearch array{
 *     name_segments: string[],
 *     normalized_name_segments: string[],
 *     set_code: string|null,
 *     collector_number: string|null,
 *     filters: list<CardFilter>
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
     * Scryfall's order of rarities, which `r>=rare` and the like compare by.
     */
    public const RARITIES = ['common', 'uncommon', 'rare', 'special', 'mythic', 'bonus'];

    /** The five colours in WUBRG order. */
    public const COLORS = ['W', 'U', 'B', 'R', 'G'];

    /**
     * Colour words a `c:` or `id:` value may be instead of letters.
     * `C` is colourless, `M` multicoloured.
     */
    private const COLOR_NAMES = [
        'white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G',
        'colorless' => 'C', 'colourless' => 'C', 'multicolor' => 'M', 'multicolour' => 'M', 'multi' => 'M',
        'azorius' => 'WU', 'dimir' => 'UB', 'rakdos' => 'BR', 'gruul' => 'RG', 'selesnya' => 'GW',
        'orzhov' => 'WB', 'izzet' => 'UR', 'golgari' => 'BG', 'boros' => 'RW', 'simic' => 'GU',
        'bant' => 'GWU', 'esper' => 'WUB', 'grixis' => 'UBR', 'jund' => 'BRG', 'naya' => 'RGW',
        'abzan' => 'WBG', 'jeskai' => 'URW', 'sultai' => 'BGU', 'mardu' => 'RWB', 'temur' => 'GUR',
    ];

    /** Token prefix → the field it filters. */
    private const PREFIXES = [
        'type' => 'type', 't' => 'type',
        'oracle' => 'oracle', 'o' => 'oracle',
        'manavalue' => 'mv', 'mv' => 'mv', 'cmc' => 'mv',
        'rarity' => 'rarity', 'r' => 'rarity',
        'color' => 'color', 'colour' => 'color', 'c' => 'color',
        'identity' => 'identity', 'id' => 'identity', 'ci' => 'identity',
    ];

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
     * (no token and a name query < 2 characters).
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

        // The card tokens go first: their quoted values may hold anything,
        // a `set:` included, which must not be read as a token of its own.
        $filters = [];
        $prefixes = implode('|', array_keys(self::PREFIXES));
        $remaining = preg_replace_callback(
            '/(?<!\S)(-?)('.$prefixes.')(!=|<=|>=|:|=|<|>)("[^"]*"?|\S*)/iu',
            function (array $m) use (&$filters): string {
                $value = trim($m[4], '"');
                $filter = self::filter(self::PREFIXES[strtolower($m[2])], $m[3], trim($value), $m[1] === '-');
                if ($filter !== null) {
                    $filters[] = $filter;
                }

                return ' ';
            },
            $query
        );

        // A negated set or collector number is a filter: what the search
        // leaves out depends on what it lists, cards or printings.
        $remaining = preg_replace_callback(
            '/(?<!\S)-(set|s|e|number|cn):(\S+)/i',
            function (array $m) use (&$filters): string {
                $isSet = in_array(strtolower($m[1]), ['set', 's', 'e'], true);
                $filters[] = [
                    'field' => $isSet ? 'set' : 'number',
                    'negated' => true,
                    'operator' => ':',
                    'value' => $isSet ? strtolower($m[2]) : $m[2],
                ];

                return ' ';
            },
            (string) $remaining
        );

        // Extract "set:xxx" (aliases: s:, e:) tokens.
        $setCode = null;
        $remaining = preg_replace_callback(
            '/\b(?:set|s|e):(\S+)/i',
            function (array $m) use (&$setCode): string {
                $setCode = strtolower($m[1]);

                return '';
            },
            (string) $remaining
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

        // Require at least a token or a name query of ≥ 2 characters.
        if (! $setCode && ! $collectorNumber && $filters === [] && mb_strlen($remaining) < 2) {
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
            'filters' => $filters,
        ];
    }

    /**
     * One card token in its normal form, or null when its value means
     * nothing for its field.
     *
     * - type, oracle: `value` is the text to find; the operator is `:`.
     * - mv: `value` is the number, `operator` one of = != < <= > >=.
     * - rarity: `value` lists the rarities that match; the operator is `:`.
     * - set, number (negated only, see {@see parse}): `value` is the set
     *   code or collector number; the operator is `:`.
     * - color, identity: `value` is the colours in WUBRG order (empty for
     *   colourless) or `M` for multicoloured, `operator` one of
     *   = != < <= > >= — `:` is `>=` for colours and `<=` for identity, as
     *   on Scryfall: `c:r` is any red card, `id:rg` fits a Gruul deck.
     *   Against colourless and multicoloured `:` means "is": `c:c`, `c:m`.
     *
     * @return CardFilter|null
     */
    private static function filter(string $field, string $operator, string $value, bool $negated): ?array
    {
        if ($value === '') {
            return null;
        }

        return match ($field) {
            'type', 'oracle' => in_array($operator, [':', '='], true)
                ? ['field' => $field, 'negated' => $negated, 'operator' => ':', 'value' => $value]
                : null,
            'mv' => is_numeric($value) && abs((float) $value) < 1000
                ? ['field' => 'mv', 'negated' => $negated, 'operator' => $operator === ':' ? '=' : $operator, 'value' => (float) $value]
                : null,
            'rarity' => self::rarityFilter($operator, $value, $negated),
            'color', 'identity' => self::colorFilter($field, $operator, $value, $negated),
        };
    }

    /**
     * @return CardFilter|null
     */
    private static function rarityFilter(string $operator, string $value, bool $negated): ?array
    {
        $value = strtolower($value);
        $rank = array_search($value, self::RARITIES, true);
        if ($rank === false) {
            $byInitial = array_values(array_filter(self::RARITIES, fn (string $rarity): bool => $rarity[0] === $value));
            $rank = count($byInitial) === 1 ? array_search($byInitial[0], self::RARITIES, true) : false;
        }
        if ($rank === false) {
            return null;
        }

        $matching = array_values(array_filter(
            self::RARITIES,
            function (string $rarity, int $index) use ($operator, $rank): bool {
                return match ($operator) {
                    ':', '=' => $index === $rank,
                    '!=' => $index !== $rank,
                    '<' => $index < $rank,
                    '<=' => $index <= $rank,
                    '>' => $index > $rank,
                    '>=' => $index >= $rank,
                };
            },
            ARRAY_FILTER_USE_BOTH,
        ));

        return ['field' => 'rarity', 'negated' => $negated, 'operator' => ':', 'value' => $matching];
    }

    /**
     * @return CardFilter|null
     */
    private static function colorFilter(string $field, string $operator, string $value, bool $negated): ?array
    {
        $value = strtolower($value);
        $letters = self::COLOR_NAMES[$value] ?? strtoupper($value);
        if (preg_match('/^(?:[WUBRG]+|C|M)$/', $letters) !== 1) {
            return null;
        }

        // Multicoloured is two colours or more: `c:m`, `c=m` and `c>=m` are
        // that, `c!=m` and `c<m` fewer. `c<=m` holds for every card and
        // `c>m` for none that has a name, so both are no token.
        if ($letters === 'M') {
            return match ($operator) {
                ':', '=', '>=' => ['field' => $field, 'negated' => $negated, 'operator' => '>=', 'value' => 'M'],
                '!=', '<' => ['field' => $field, 'negated' => ! $negated, 'operator' => '>=', 'value' => 'M'],
                default => null,
            };
        }

        // Colourless is the empty set of colours, compared like any other:
        // `c:c` is "exactly none", `c!=c` and `c>c` any coloured card.
        if ($letters === 'C') {
            return ['field' => $field, 'negated' => $negated, 'operator' => $operator === ':' ? '=' : $operator, 'value' => ''];
        }

        if ($operator === ':') {
            $operator = $field === 'color' ? '>=' : '<=';
        }

        $colors = implode('', array_filter(self::COLORS, fn (string $color): bool => str_contains($letters, $color)));

        return ['field' => $field, 'negated' => $negated, 'operator' => $operator, 'value' => $colors];
    }
}
