<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the nightly Scryfall update changed about a card in a built deck — a new ban in the deck's
 * format, a card that joined or left the Game Changer list (DeckAlertService).
 *
 * `oracle_card_id` names the card without a foreign key. A key into `oracle_cards`, a swap table,
 * would make the night's swap refuse a build without a card an old alert names — an alert about
 * a card the deck no longer holds would stop the whole update. An alert shows only while its card
 * is in the deck (whose `deck_cards` the swap does check) and is pruned within half a year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deck_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('deck_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->uuid('oracle_card_id');
            $table->string('kind', 32);
            $table->string('format', 32);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();

            $table->index(['deck_id', 'dismissed_at']);
            $table->index(['oracle_card_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deck_alerts');
    }
};
