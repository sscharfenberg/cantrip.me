<?php

namespace Tests\Unit\Companions;

use App\Companions\JeganthaProfile;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class JeganthaProfileTest extends TestCase
{
    use BuildsTestDecks;

    #[Test]
    public function passes_when_every_colored_pip_is_unique_per_face(): void
    {
        $deck = $this->makeDeck([
            $this->makeDeckCard($this->makeOracleCard('Lightning Bolt', 1.0, 'Instant', '{R}')),
            $this->makeDeckCard($this->makeOracleCard('Esper Charm', 3.0, 'Instant', '{W}{U}{B}')),
            $this->makeDeckCard($this->makeOracleCard('Sol Ring', 1.0, 'Artifact', '{1}')),
            $this->makeDeckCard($this->makeOracleCard('Forest', 0.0, 'Basic Land — Forest')),
        ]);

        $this->assertNull((new JeganthaProfile)->validate($deck));
    }

    #[Test]
    public function flags_card_with_two_of_the_same_color(): void
    {
        $fireblast = $this->makeOracleCard('Fireblast', 6.0, 'Instant', '{4}{R}{R}');
        $offending = $this->makeDeckCard($fireblast);
        $deck = $this->makeDeck([
            $this->makeDeckCard($this->makeOracleCard('Lightning Bolt', 1.0, 'Instant', '{R}')),
            $offending,
        ]);

        $this->assertSame(['card_ids' => [$offending->id]], (new JeganthaProfile)->validate($deck));
    }

    #[Test]
    public function hybrid_pips_count_toward_both_colors(): void
    {
        // Kitchen Finks: {1}{G/W}{G/W} — G appears twice AND W appears twice.
        $finks = $this->makeOracleCard('Kitchen Finks', 3.0, 'Creature — Ouphe', '{1}{G/W}{G/W}');
        $offending = $this->makeDeckCard($finks);
        $deck = $this->makeDeck([$offending]);

        $this->assertSame(['card_ids' => [$offending->id]], (new JeganthaProfile)->validate($deck));
    }

    #[Test]
    public function different_symbols_never_collide(): void
    {
        // The ruling compares exact symbols: {W/P} is not {W}, {R/G} is not {R}.
        $deck = $this->makeDeck([
            $this->makeDeckCard($this->makeOracleCard('Phyrexian White', 2.0, 'Creature — Human', '{W/P}{W}')),
            $this->makeDeckCard($this->makeOracleCard('Hybrid Red', 2.0, 'Creature — Goblin', '{R}{R/G}')),
        ]);

        $this->assertNull((new JeganthaProfile)->validate($deck));
    }

    #[Test]
    public function repeated_variable_and_generic_symbols_count_too(): void
    {
        // The ruling's own example: {X}{X}{R}.
        $bonfire = $this->makeDeckCard($this->makeOracleCard('Bonfire of the Damned', 1.0, 'Sorcery', '{X}{X}{R}'));
        $walker = $this->makeDeckCard($this->makeOracleCard('Hangarback Walker', 0.0, 'Artifact Creature — Construct', '{X}{X}'));
        $eldrazi = $this->makeDeckCard($this->makeOracleCard('Colorless Pips', 4.0, 'Creature — Eldrazi', '{2}{C}{C}'));
        $deck = $this->makeDeck([$bonfire, $walker, $eldrazi]);

        $this->assertSame(['card_ids' => [$bonfire->id, $walker->id, $eldrazi->id]], (new JeganthaProfile)->validate($deck));
    }

    #[Test]
    public function a_double_faced_card_is_judged_by_its_front_face(): void
    {
        $mdfc = $this->makeOracleCard(
            'Front // Back', 2.0, 'Creature // Creature',
            faces: [
                ['type_line' => 'Creature — Human', 'mana_cost' => '{1}{R}'],
                ['type_line' => 'Creature — Horror', 'mana_cost' => '{R}{R}'],
            ],
            layout: 'modal_dfc',
        );

        $this->assertNull((new JeganthaProfile)->validate($this->makeDeck([$this->makeDeckCard($mdfc)])));
    }

    #[Test]
    public function split_card_faces_are_checked_independently(): void
    {
        // Fire // Ice: {1}{R} on one face, {1}{U} on the other. Each face only
        // has one of any color, so the card as a whole is legal — even though
        // combining both costs would show R=1, U=1 (still fine here anyway).
        $fireIce = $this->makeOracleCard(
            'Fire // Ice', 4.0, 'Instant // Instant',
            faces: [
                ['type_line' => 'Instant', 'mana_cost' => '{1}{R}'],
                ['type_line' => 'Instant', 'mana_cost' => '{1}{U}'],
            ],
            layout: 'split',
        );
        $deck = $this->makeDeck([$this->makeDeckCard($fireIce)]);

        $this->assertNull((new JeganthaProfile)->validate($deck));
    }

    #[Test]
    public function split_card_is_flagged_when_a_single_face_duplicates_a_color(): void
    {
        $bad = $this->makeOracleCard(
            'Bad // Split', 4.0, 'Instant // Instant',
            faces: [
                ['type_line' => 'Instant', 'mana_cost' => '{1}{U}'],
                ['type_line' => 'Instant', 'mana_cost' => '{R}{R}'],
            ],
            layout: 'split',
        );
        $offending = $this->makeDeckCard($bad);
        $deck = $this->makeDeck([$offending]);

        $this->assertSame(['card_ids' => [$offending->id]], (new JeganthaProfile)->validate($deck));
    }
}
