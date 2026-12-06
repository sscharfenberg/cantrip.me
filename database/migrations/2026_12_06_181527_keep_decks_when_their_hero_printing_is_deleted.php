<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deck's `default_card_id` names the printing its hero image shows.
 * Deleting that printing must leave the deck without a hero image — it falls
 * back to the commander's — not delete the deck: the foreign key sets the
 * column to NULL instead of cascading.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('decks', function (Blueprint $table) {
            $table->dropForeign(['default_card_id']);
            $table->foreign('default_card_id')->references('id')->on('default_cards')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('decks', function (Blueprint $table) {
            $table->dropForeign(['default_card_id']);
            $table->foreign('default_card_id')->references('id')->on('default_cards')->cascadeOnDelete();
        });
    }
};
