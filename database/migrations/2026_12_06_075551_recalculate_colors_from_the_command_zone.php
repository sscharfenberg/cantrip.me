<?php

use App\Enums\CardFormat;
use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Re-derive `decks.colors` for every deck in a format that enforces colour
 * identity: the union of its commander's and partner's identities. A
 * companion or signature spell folded into the column widened the identity
 * cards are judged and searched against. Decks whose column is already
 * right are left alone, so running this where nothing is wrong changes
 * nothing.
 */
return new class extends Migration
{
    private const WUBRG = ['W', 'U', 'B', 'R', 'G'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $formats = array_values(array_map(
            fn (CardFormat $format): string => $format->value,
            array_filter(CardFormat::cases(), fn (CardFormat $format): bool => $format->rules()->enforcesColorIdentity()),
        ));

        $identities = DB::table('deck_cards')
            ->join('decks', 'decks.id', '=', 'deck_cards.deck_id')
            ->join('oracle_cards', 'oracle_cards.id', '=', 'deck_cards.oracle_card_id')
            ->whereIn('decks.format', $formats)
            ->where('deck_cards.zone', DeckZone::Command->value)
            ->whereIn('deck_cards.role', [DeckCardRole::Commander->value, DeckCardRole::Partner->value])
            ->get(['deck_cards.deck_id', 'oracle_cards.color_identity'])
            ->groupBy('deck_id');

        DB::table('decks')
            ->whereIn('format', $formats)
            ->orderBy('id')
            ->get(['id', 'colors'])
            ->each(function (object $deck) use ($identities): void {
                $letters = [];
                foreach ($identities->get($deck->id, collect()) as $row) {
                    foreach (str_split((string) $row->color_identity) as $letter) {
                        $letters[$letter] = true;
                    }
                }
                $colors = implode('', array_filter(self::WUBRG, fn (string $letter): bool => isset($letters[$letter])));
                $colors = $colors === '' ? null : $colors;

                if ($colors !== $deck->colors) {
                    DB::table('decks')->where('id', $deck->id)->update(['colors' => $colors]);
                }
            });
    }

    /**
     * Reverse the migrations.
     *
     * Nothing to undo: the companion's and signature spell's colours were
     * never the deck's.
     */
    public function down(): void {}
};
