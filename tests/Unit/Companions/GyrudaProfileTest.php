<?php

namespace Tests\Unit\Companions;

use App\Companions\GyrudaProfile;
use App\Enums\DeckZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class GyrudaProfileTest extends TestCase
{
    use BuildsTestDecks;

    #[Test]
    public function passes_with_only_even_cmc_nonlands_and_lands(): void
    {
        $deck = $this->makeDeck([
            $this->makeDeckCard($this->makeOracleCard('Counterspell', 2.0, 'Instant')),
            $this->makeDeckCard($this->makeOracleCard('Wrath of God', 4.0, 'Sorcery')),
            $this->makeDeckCard($this->makeOracleCard('Island', 0.0, 'Basic Land — Island')),
        ]);

        $this->assertNull((new GyrudaProfile)->validate($deck));
    }

    #[Test]
    public function flags_nonland_with_odd_cmc(): void
    {
        $bolt = $this->makeOracleCard('Lightning Bolt', 1.0, 'Instant');
        $offending = $this->makeDeckCard($bolt);
        $deck = $this->makeDeck([
            $this->makeDeckCard($this->makeOracleCard('Counterspell', 2.0, 'Instant')),
            $offending,
        ]);

        $result = (new GyrudaProfile)->validate($deck);

        $this->assertSame(['card_ids' => [$offending->id]], $result);
    }

    #[Test]
    public function ignores_the_sideboard(): void
    {
        // Only the starting deck counts: a sideboard card that breaks the
        // condition is legal, it only keeps the companion out of a game it
        // is boarded into. The main-deck offender proves the check ran.
        $bolt = $this->makeOracleCard('Lightning Bolt', 1.0, 'Instant');
        $mainOffender = $this->makeDeckCard($this->makeOracleCard('Opt', 1.0, 'Instant'));
        $deck = $this->makeDeck([
            $this->makeDeckCard($this->makeOracleCard('Counterspell', 2.0, 'Instant')),
            $this->makeDeckCard($bolt, zone: DeckZone::Side),
            $mainOffender,
        ]);

        $this->assertSame(['card_ids' => [$mainOffender->id]], (new GyrudaProfile)->validate($deck));
    }

    #[Test]
    public function flags_the_commander_too(): void
    {
        // The commander is part of the starting deck the condition speaks of.
        $commander = $this->makeDeckCard($this->makeOracleCard('Krenko, Mob Boss', 4.0, 'Legendary Creature — Goblin'), zone: DeckZone::Command);
        $oddCommander = $this->makeDeckCard($this->makeOracleCard('Isshin, Two Heavens as One', 3.0, 'Legendary Creature — Human Samurai'), zone: DeckZone::Command);

        $this->assertNull((new GyrudaProfile)->validate($this->makeDeck([$commander])));
        $this->assertSame(['card_ids' => [$oddCommander->id]], (new GyrudaProfile)->validate($this->makeDeck([$oddCommander])));
    }

    #[Test]
    public function fails_adding_nonland_with_odd_cmc(): void
    {
        $profile = new GyrudaProfile;
        $deck = $this->makeDeck([]);
        $bolt = $this->makeOracleCard('Lightning Bolt', 1.0, 'Instant');
        $counter = $this->makeOracleCard('Counterspell', 2.0, 'Instant');
        $land = $this->makeOracleCard('Plains', 0.0, 'Basic Land — Plains');

        $this->assertTrue($profile->failsAddingCard($deck, $bolt));
        $this->assertFalse($profile->failsAddingCard($deck, $counter));
        $this->assertFalse($profile->failsAddingCard($deck, $land));
    }
}
