<?php

namespace App\Services\Scryfall;

use App\Models\OracleCard;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the hand-kept Permanent Fast Mana list ({@see OracleCard::PERMANENT_FAST_MANA})
 * in step with the Game Changers Scryfall marks. `scryfall:update` runs it
 * on the shadow build, before the swap, and warns about what it finds:
 *
 *   - a listed card the build does not mark as a Game Changer (or no
 *     longer knows by that name) — Wizards took it off the list, so it
 *     should leave ours too;
 *   - a Game Changer the build marks and the live data does not — Wizards
 *     added it, and only a person can tell whether it is fast mana.
 *
 * A live table without any Game Changer (a fresh install) has nothing to
 * compare against, so no card counts as new.
 */
class GameChangerListCheck
{
    /**
     * @return list<string> One message per problem, empty when the list is in step.
     */
    public function problems(string $build = 'oracle_cards__shadow', string $live = 'oracle_cards'): array
    {
        $built = $this->gameChangers($build);
        $problems = [];

        $dropped = array_values(array_diff(OracleCard::PERMANENT_FAST_MANA, $built));
        if ($dropped !== []) {
            $problems[] = 'On the Permanent Fast Mana list, but not marked as a Game Changer by Scryfall: '.implode(', ', $dropped)
                .'. If Wizards took them off the Game Changer list, remove them from OracleCard::PERMANENT_FAST_MANA.';
        }

        $previous = $this->gameChangers($live);
        $added = $previous === [] ? [] : array_values(array_diff($built, $previous));
        if ($added !== []) {
            $problems[] = 'New Game Changers since the last run: '.implode(', ', $added)
                .'. If Wizards files any of them under Permanent Fast Mana, add them to OracleCard::PERMANENT_FAST_MANA.';
        }

        return $problems;
    }

    /**
     * Names of the cards a table marks as Game Changers, sorted.
     *
     * @return list<string>
     */
    private function gameChangers(string $table): array
    {
        return DB::table($table)
            ->where('game_changer', true)
            ->orderBy('name')
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();
    }
}
