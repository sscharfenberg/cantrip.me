<?php

use App\Services\FoldedSearch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trigram indexes for the card search's `t:` and `o:` tokens, which look for
 * text anywhere in a type line or in rules text: without one, every such
 * search reads all ~40 000 faces (about 100 ms over the full card data, against
 * 3–20 ms with it).
 *
 * The indexes are built on `cantrip_fold()` ({@see FoldedSearch::FOLD_FUNCTION}), lower case
 * without accents, which {@see FoldedSearch::whereContainsIndexed} compares
 * against. It names unaccent's dictionary itself: Postgres indexes only an
 * immutable expression, and `unaccent()` alone is not one, since it looks
 * its dictionary up through the search path.
 *
 * Postgres keeps statistics for an indexed expression only from the next
 * ANALYZE on: until then it guesses that `t:instant` matches a handful of
 * cards rather than thousands, and joins the colour tokens by a nested
 * loop (a second, not 50 ms). Hence the ANALYZE here; `scryfall:update`
 * analyzes its shadow tables before every swap.
 *
 * `scryfall:update` builds its shadow tables `LIKE … INCLUDING ALL`, which
 * copies these indexes with every other one, and the swap pairs them by
 * definition like any other index.
 *
 * `pg_trgm` is trusted, so the database's owner can create it without
 * superuser rights, like `unaccent` in `adapt_schema_to_postgres`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement(
            'CREATE OR REPLACE FUNCTION cantrip_fold(text) RETURNS text'
            .' LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT'
            ." AS \$\$ SELECT lower(public.unaccent('public.unaccent'::regdictionary, \$1)) \$\$"
        );
        DB::statement('CREATE INDEX oracle_cards_type_line_trigram_index ON oracle_cards USING gin (cantrip_fold(type_line) gin_trgm_ops)');
        DB::statement('CREATE INDEX oracle_card_faces_oracle_text_trigram_index ON oracle_card_faces USING gin (cantrip_fold(oracle_text) gin_trgm_ops)');
        DB::statement('ANALYZE oracle_cards');
        DB::statement('ANALYZE oracle_card_faces');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS oracle_card_faces_oracle_text_trigram_index');
        DB::statement('DROP INDEX IF EXISTS oracle_cards_type_line_trigram_index');
        DB::statement('DROP FUNCTION IF EXISTS cantrip_fold(text)');
    }
};
