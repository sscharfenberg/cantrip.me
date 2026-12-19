<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deck's history (DeckHistoryService): what each change did to its cards, one row per change,
 * the rows of one request sharing a batch.
 *
 * The card is named by its oracle id without a foreign key — a key into `oracle_cards`, a swap
 * table, would let a card Scryfall drops stop the nightly update — and by the name it had then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deck_card_events', function (Blueprint $table) {
            // Increasing, so the newest entry is always the last one — a burst of +/− merges into it.
            $table->id();
            $table->foreignUuid('deck_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->uuid('batch_id');
            $table->string('kind', 16);
            $table->uuid('oracle_card_id')->nullable();
            $table->string('card_name')->nullable();
            $table->integer('quantity')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['deck_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deck_card_events');
    }
};
