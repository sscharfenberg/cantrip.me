<?php

use App\Services\Scryfall\MainSetResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a printing is part of its set's main set, as
 * {@see MainSetResolver} works it out during `scryfall:default_cards`.
 * Every printing starts outside it; the next `scryfall:update` fills it in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('default_cards', function (Blueprint $table): void {
            $table->boolean('main_set')->default(false)->after('digital');
        });
    }

    public function down(): void
    {
        Schema::table('default_cards', function (Blueprint $table): void {
            $table->dropColumn('main_set');
        });
    }
};
