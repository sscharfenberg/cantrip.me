<?php

use App\Services\CardNameNormalizer;
use App\Services\Scryfall\DefaultCardsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The name printed on a printing beside the card's own — Scryfall's
 * `flavor_name`, "Mermaid's Pendant" on Secret Lair's Wedding Ring — as
 * {@see DefaultCardsService} imports it, and folded by
 * {@see CardNameNormalizer} for the imports and the card search. Indexed for
 * the few hundred printings that have one; every other row is null.
 *
 * Every printing starts without one; the next `scryfall:update` fills them in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('default_cards', function (Blueprint $table): void {
            $table->string('flavor_name', 160)->nullable()->after('searchable_name');
            $table->string('searchable_flavor_name', 160)->nullable()->after('flavor_name');
            $table->index('searchable_flavor_name');
        });
    }

    public function down(): void
    {
        Schema::table('default_cards', function (Blueprint $table): void {
            $table->dropIndex(['searchable_flavor_name']);
            $table->dropColumn(['flavor_name', 'searchable_flavor_name']);
        });
    }
};
