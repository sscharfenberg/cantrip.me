<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The days an account's API requests went over the limits (ApiViolations): one row per account
 * and day, counting the minutes in which requests were refused. Three such days within a week suspend the account's
 * API access. No address and no request is kept, and `model:prune` deletes a row after 90 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_violations', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('refused_minutes')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_violations');
    }
};
