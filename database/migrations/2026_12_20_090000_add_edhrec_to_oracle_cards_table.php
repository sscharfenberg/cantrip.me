<?php

use App\Services\OracleNameSearch;
use App\Services\Scryfall\OracleCardsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Scryfall's card data says about a card on EDHREC, as
 * {@see OracleCardsService} imports it: `edhrec_rank`, the card's popularity
 * across EDHREC's Commander decks (1 is the most played; cards EDHREC does not
 * rank stay null), which {@see OracleNameSearch} ranks search results by, and
 * `edhrec_uri`, Scryfall's link to the card on EDHREC, for the card details.
 *
 * Every card starts without them; the next `scryfall:update` fills them in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oracle_cards', function (Blueprint $table): void {
            $table->unsignedInteger('edhrec_rank')->nullable()->after('game_changer');
            $table->string('edhrec_uri', 512)->nullable()->after('scryfall_uri');
        });
    }

    public function down(): void
    {
        Schema::table('oracle_cards', function (Blueprint $table): void {
            $table->dropColumn(['edhrec_rank', 'edhrec_uri']);
        });
    }
};
