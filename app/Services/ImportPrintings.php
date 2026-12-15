<?php

namespace App\Services;

use App\Models\DefaultCard;
use App\Models\Set;
use Illuminate\Support\Facades\DB;

/**
 * The printing each row of an import file names, for the collection and the
 * deck CSV import alike.
 *
 * A row's Scryfall id decides when cantrip.me knows it. Otherwise its set —
 * by code, or by name where the app writes no code (Delver Lens) or a code
 * names no set — and its
 * collector number find the printing, **if it carries the row's name**: an
 * app numbers some sets its own way (Deckbox's Portal and Foreign Black
 * Border) or leaves out the letter of a variant ("64" for "64a"). When the
 * name does not fit, or nothing has that number, the printing of that name
 * in the same set is taken — the one numbered like the row ("64" → "64a")
 * where the set has several, else the lowest number. When the set has no
 * card of that name either, a printing found by number stays the answer: a
 * name the app spells differently does not cost the row its card.
 *
 * Names compare as {@see CardNameNormalizer} folds them, a double-faced
 * card's front face standing for the card ("Delver of Secrets" for "Delver
 * of Secrets // Insectile Aberration", "Mountain" for the reversible
 * "Mountain // Mountain"). A printing also answers to its flavor name, the
 * name printed on it beside the card's ("Mermaid's Pendant" on Secret Lair's
 * Wedding Ring), as apps write it.
 */
final class ImportPrintings
{
    /**
     * The printing id of every row, null where none is found; keys kept.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{scryfall_id: ?string, set_code: string, set_name?: string, collector_number: string, name: string, ...}>  $rows
     * @return array<TKey, ?string>
     */
    public static function resolve(array $rows): array
    {
        $known = self::knownIds($rows);
        $setIds = self::setIds($rows);

        $byNumber = self::printingsByNumber($rows, $known, $setIds);

        $resolved = [];
        $needName = [];
        foreach ($rows as $key => $row) {
            if ($row['scryfall_id'] !== null && isset($known[$row['scryfall_id']])) {
                $resolved[$key] = $row['scryfall_id'];

                continue;
            }

            $setId = self::setIdOf($row, $setIds);
            $atNumber = $setId === null ? null : ($byNumber[$setId.'|'.$row['collector_number']] ?? null);
            $names = self::nameVariants($row['name']);
            $resolved[$key] = $atNumber['id'] ?? null;
            if ($setId !== null && $names !== [] && ($atNumber === null || array_intersect($names, $atNumber['names']) === [])) {
                $needName[$key] = $setId;
            }
        }

        $byName = self::printingsByName(array_values(array_unique($needName)));
        foreach ($needName as $key => $setId) {
            $found = self::pickByName($byName[$setId] ?? [], self::nameVariants($rows[$key]['name']), $rows[$key]['collector_number']);
            if ($found !== null) {
                $resolved[$key] = $found;
            }
        }

        return $resolved;
    }

    /**
     * The rows' Scryfall ids that name a printing.
     *
     * @param  array<array-key, array{scryfall_id: ?string, ...}>  $rows
     * @return array<string, true>
     */
    private static function knownIds(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'scryfall_id'))));
        $known = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DefaultCard::query()->whereIn('id', $chunk)->pluck('id') as $id) {
                $known[(string) $id] = true;
            }
        }

        return $known;
    }

    /**
     * The sets the rows name, by code (`code:…`) and by folded name (`name:…`).
     *
     * @param  array<array-key, array{set_code: string, set_name?: string, ...}>  $rows
     * @return array<string, string> key → set id
     */
    private static function setIds(array $rows): array
    {
        $codes = [];
        $names = [];
        foreach ($rows as $row) {
            if ($row['set_code'] !== '') {
                $codes[$row['set_code']] = true;
            }
            if (($row['set_name'] ?? '') !== '') {
                $names[$row['set_name']] = true;
            }
        }

        $map = [];
        if ($codes !== []) {
            foreach (Set::query()->whereIn('code', array_keys($codes))->pluck('id', 'code') as $code => $id) {
                $map['code:'.$code] = (string) $id;
            }
        }
        if ($names !== []) {
            // An app writes a set's name its own way ("Commander Legends
            // Battle for Baldurs Gate"), so both sides are folded in PHP —
            // a few hundred sets, read only when a file names sets.
            $wanted = [];
            foreach (array_keys($names) as $name) {
                $wanted[CardNameNormalizer::normalize((string) $name)] = true;
            }
            foreach (Set::query()->orderBy('code')->get(['id', 'name']) as $set) {
                $folded = CardNameNormalizer::normalize((string) $set->name);
                if (isset($wanted[$folded])) {
                    $map['name:'.$folded] ??= (string) $set->id;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array{set_code: string, set_name?: string, ...}  $row
     * @param  array<string, string>  $setIds
     */
    private static function setIdOf(array $row, array $setIds): ?string
    {
        if ($row['set_code'] !== '' && isset($setIds['code:'.$row['set_code']])) {
            return $setIds['code:'.$row['set_code']];
        }

        $name = CardNameNormalizer::normalize($row['set_name'] ?? '');

        return $name === '' ? null : ($setIds['name:'.$name] ?? null);
    }

    /**
     * The printings at the rows' set and collector number, for the rows no
     * known id answers.
     *
     * @param  array<array-key, array{scryfall_id: ?string, set_code: string, set_name?: string, collector_number: string, ...}>  $rows
     * @param  array<string, true>  $known
     * @param  array<string, string>  $setIds
     * @return array<string, array{id: string, names: list<string>}> keyed `set id|number`
     */
    private static function printingsByNumber(array $rows, array $known, array $setIds): array
    {
        $numbers = [];
        foreach ($rows as $row) {
            if ($row['scryfall_id'] !== null && isset($known[$row['scryfall_id']])) {
                continue;
            }
            $setId = self::setIdOf($row, $setIds);
            if ($setId !== null && $row['collector_number'] !== '') {
                $numbers[$setId][$row['collector_number']] = true;
            }
        }

        $map = [];
        foreach ($numbers as $setId => $setNumbers) {
            foreach (array_chunk(array_map('strval', array_keys($setNumbers)), 1000) as $chunk) {
                $printings = DB::table('default_cards')
                    ->where('set_id', $setId)
                    ->whereIn('collector_number', $chunk)
                    ->get(['id', 'collector_number', 'name', 'flavor_name']);
                foreach ($printings as $printing) {
                    $map[$setId.'|'.$printing->collector_number] = [
                        'id' => (string) $printing->id,
                        'names' => self::printingNames($printing),
                    ];
                }
            }
        }

        return $map;
    }

    /**
     * Every printing of the given sets, by folded name: under the card's
     * name, and under its flavor name apart (`flavor:…`), so that a card
     * that has the name itself comes first.
     *
     * @param  list<string>  $setIds
     * @return array<string, array<string, list<array{id: string, number: string}>>> set id → name → printings
     */
    private static function printingsByName(array $setIds): array
    {
        $map = [];
        foreach (array_chunk($setIds, 50) as $chunk) {
            $printings = DB::table('default_cards')
                ->whereIn('set_id', $chunk)
                ->get(['id', 'set_id', 'collector_number', 'name', 'flavor_name']);
            foreach ($printings as $printing) {
                $entry = ['id' => (string) $printing->id, 'number' => (string) $printing->collector_number];
                foreach (self::nameVariants((string) $printing->name) as $name) {
                    $map[(string) $printing->set_id][$name][] = $entry;
                }
                foreach (self::nameVariants((string) ($printing->flavor_name ?? '')) as $name) {
                    $map[(string) $printing->set_id]['flavor:'.$name][] = $entry;
                }
            }
        }

        return $map;
    }

    /**
     * The printing of a set that carries the name: the one numbered like the
     * row where several do, else the lowest number. A printing whose flavor
     * name it is only where no card of the set has the name itself.
     *
     * @param  array<string, list<array{id: string, number: string}>>  $setPrintings  name → printings
     * @param  list<string>  $names
     */
    private static function pickByName(array $setPrintings, array $names, string $number): ?string
    {
        $candidates = [];
        foreach (['', 'flavor:'] as $prefix) {
            foreach ($names as $name) {
                foreach ($setPrintings[$prefix.$name] ?? [] as $printing) {
                    $candidates[$printing['id']] = $printing;
                }
            }
            if ($candidates !== []) {
                break;
            }
        }
        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));
        $digits = self::leadingDigits($number);
        foreach ($candidates as $candidate) {
            if ($digits !== '' && self::leadingDigits($candidate['number']) === $digits) {
                return $candidate['id'];
            }
        }

        return $candidates[0]['id'];
    }

    /** A collector number's leading digits ("64" of "64a"), empty when it starts otherwise. */
    private static function leadingDigits(string $number): string
    {
        return preg_match('/^\d+/', $number, $match) === 1 ? ltrim($match[0], '0') ?: '0' : '';
    }

    /**
     * A card name folded, and its front face folded where it has faces.
     *
     * @return list<string>
     */
    private static function nameVariants(string $name): array
    {
        return CardNameNormalizer::variants($name);
    }

    /**
     * The names a printing answers to: the card's, and its flavor name where
     * it has one, each with its front face.
     *
     * @return list<string>
     */
    private static function printingNames(object $printing): array
    {
        return array_values(array_unique([
            ...self::nameVariants((string) $printing->name),
            ...self::nameVariants((string) ($printing->flavor_name ?? '')),
        ]));
    }
}
