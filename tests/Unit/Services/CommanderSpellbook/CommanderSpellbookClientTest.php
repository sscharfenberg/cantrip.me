<?php

namespace Tests\Unit\Services\CommanderSpellbook;

use App\Services\CommanderSpellbook\CommanderSpellbookClient;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the combo lookup keeps of a combo Commander Spellbook describes
 * ({@see CommanderSpellbookClient::combo()}): its id for the link, its cards,
 * the pieces it requires and what it produces — the engine's own utilities
 * left out — and how many decks play it. No network: a pure mapping.
 */
class CommanderSpellbookClientTest extends TestCase
{
    #[Test]
    public function it_keeps_what_the_deck_page_shows(): void
    {
        $this->assertSame([
            'id' => '742-1295',
            'cards' => [
                ['oracle_id' => '9a1412db-45ad-46ea-8f12-a85d203113d8', 'name' => 'Demonic Consultation'],
                ['oracle_id' => null, 'name' => "Thassa's Oracle"],
            ],
            'requirements' => ['A spell with mana value 2 or less'],
            'produces' => ['Exile your library', 'Win the game'],
            'popularity' => 156105,
        ], CommanderSpellbookClient::combo([
            'id' => '742-1295',
            'uses' => [
                ['card' => ['name' => 'Demonic Consultation', 'oracleId' => '9A1412DB-45AD-46EA-8F12-A85D203113D8'], 'quantity' => 1],
                ['card' => ['name' => "Thassa's Oracle", 'oracleId' => 'not-an-id'], 'quantity' => 1],
                ['card' => ['name' => '   '], 'quantity' => 1],
                ['card' => 'Sol Ring'],
            ],
            'requires' => [['template' => ['name' => 'A spell with mana value 2 or less'], 'quantity' => 1], ['template' => []]],
            'produces' => [
                ['feature' => ['name' => 'Exile your library', 'status' => 'H'], 'quantity' => 1],
                ['feature' => ['name' => 'Hidden bookkeeping', 'status' => 'HU'], 'quantity' => 1],
                ['feature' => ['name' => 'Public bookkeeping', 'status' => 'PU'], 'quantity' => 1],
                ['feature' => ['name' => 'Win the game', 'status' => 'S'], 'quantity' => 1],
            ],
            'popularity' => 156105,
        ]));
    }

    #[Test]
    public function a_combo_without_a_usable_id_or_any_card_is_dropped(): void
    {
        $card = [['card' => ['name' => 'Sol Ring', 'oracleId' => null]]];

        $this->assertNull(CommanderSpellbookClient::combo(['id' => '../../evil', 'uses' => $card]));
        $this->assertNull(CommanderSpellbookClient::combo(['id' => 42, 'uses' => $card]));
        $this->assertNull(CommanderSpellbookClient::combo(['uses' => $card]));
        $this->assertNull(CommanderSpellbookClient::combo(['id' => '1-2', 'uses' => []]));
        $this->assertNull(CommanderSpellbookClient::combo('1-2'));
        $this->assertSame(0, CommanderSpellbookClient::combo(['id' => '1-2', 'uses' => $card, 'popularity' => null])['popularity'] ?? null);
    }
}
