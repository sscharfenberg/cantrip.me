<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deck's `container_id` names its deckbox. Deleting that container must
 * leave the deck without a deckbox, not delete the deck: the foreign key
 * sets the column to NULL instead of cascading.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('decks', function (Blueprint $table) {
            $table->dropForeign(['container_id']);
            $table->foreign('container_id')->references('id')->on('containers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('decks', function (Blueprint $table) {
            $table->dropForeign(['container_id']);
            $table->foreign('container_id')->references('id')->on('containers')->cascadeOnDelete();
        });
    }
};
