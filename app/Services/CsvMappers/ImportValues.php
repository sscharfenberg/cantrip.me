<?php

namespace App\Services\CsvMappers;

use App\Enums\CardCondition;
use App\Enums\CardLanguage;

/**
 * The words the card-scanner apps use for a copy's language, condition and
 * finish, read into cantrip.me's values. Each app spells them its own way —
 * `zh_CN`, `Simplified Chinese`, `NearMint`, `Good (Lightly Played)`,
 * `Surge Foil` — so the readers compare letters only, ignoring case, spaces
 * and punctuation.
 *
 * A reader answers null for a value it does not know. The mapper names it
 * in its row's `unread` ({@see unread()}); the import then takes the default
 * and lists the row in its report.
 */
final class ImportValues
{
    /** @var array<string, string> letters only, lower case → language */
    private const LANGUAGES = [
        'en' => 'en', 'english' => 'en',
        'de' => 'de', 'german' => 'de', 'deutsch' => 'de',
        'fr' => 'fr', 'french' => 'fr',
        'it' => 'it', 'italian' => 'it',
        'es' => 'es', 'sp' => 'es', 'spanish' => 'es',
        'pt' => 'pt', 'portuguese' => 'pt', 'portuguesebrazil' => 'pt', 'brazilianportuguese' => 'pt',
        'ja' => 'ja', 'jp' => 'ja', 'japanese' => 'ja',
        'ko' => 'ko', 'kr' => 'ko', 'korean' => 'ko',
        'ru' => 'ru', 'russian' => 'ru',
        'zhs' => 'zhs', 'zhcn' => 'zhs', 'zhhans' => 'zhs', 'chinese' => 'zhs', 'simplifiedchinese' => 'zhs', 'chinesesimplified' => 'zhs',
        'zht' => 'zht', 'zhtw' => 'zht', 'zhhant' => 'zht', 'traditionalchinese' => 'zht', 'chinesetraditional' => 'zht',
        'ph' => 'ph', 'phyrexian' => 'ph',
    ];

    /**
     * Letters only, lower case → condition. The US grades fold into
     * cantrip.me's European ones: lightly played is light played, moderately
     * played is played, heavily played and damaged are poor. Deckbox's
     * "Good (Lightly Played)" is light played, as the US grade it names.
     *
     * @var array<string, string>
     */
    private const CONDITIONS = [
        'mint' => 'mint', 'mt' => 'mint',
        'nearmint' => 'near_mint', 'nm' => 'near_mint',
        'excellent' => 'excellent', 'ex' => 'excellent',
        'good' => 'good', 'gd' => 'good',
        'goodlightlyplayed' => 'light_played',
        'lightplayed' => 'light_played', 'lightlyplayed' => 'light_played', 'lp' => 'light_played',
        'played' => 'played', 'pl' => 'played', 'moderatelyplayed' => 'played', 'mp' => 'played',
        'poor' => 'poor', 'po' => 'poor', 'heavilyplayed' => 'poor', 'hp' => 'poor', 'damaged' => 'poor', 'dmg' => 'poor',
    ];

    /** The language a value names; English for an empty one, null for one not known. */
    public static function language(string $value): ?string
    {
        $letters = self::letters($value);
        if ($letters === '') {
            return CardLanguage::En->value;
        }

        return self::LANGUAGES[$letters] ?? null;
    }

    /**
     * The condition a value names; null for an empty one and for one not
     * known — {@see unread()} tells the two apart.
     */
    public static function condition(string $value): ?string
    {
        $condition = self::CONDITIONS[self::letters($value)] ?? null;

        return $condition !== null && CardCondition::tryFrom($condition) !== null ? $condition : null;
    }

    /**
     * The finish a value names: nonfoil for an empty one ("Normal",
     * "nonfoil"), etched where it says so, foil for every named foil
     * ("Surge Foil", "Oilslick Foil"); null for one not known.
     */
    public static function finish(string $value): ?string
    {
        $letters = self::letters($value);

        return match (true) {
            in_array($letters, ['', 'normal', 'nonfoil', 'regular', 'no', 'false'], true) => 'nonfoil',
            str_contains($letters, 'etched') => 'etched',
            str_contains($letters, 'foil'), in_array($letters, ['yes', 'true'], true) => 'foil',
            default => null,
        };
    }

    /**
     * The values of a row that were there but could not be read: field →
     * the value as the file has it, for the report.
     *
     * @param  array<string, array{0: string, 1: ?string}>  $fields  field → [the value in the file, what it was read as]
     * @return array<string, string>
     */
    public static function unread(array $fields): array
    {
        $unread = [];
        foreach ($fields as $field => [$value, $read]) {
            if (trim($value) !== '' && $read === null) {
                $unread[$field] = trim($value);
            }
        }

        return $unread;
    }

    /** The value's letters and digits, lower case. */
    private static function letters(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value)) ?? '';
    }
}
