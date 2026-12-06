<?php

namespace Tests\Unit\Services;

use App\Enums\CardFormat;
use App\Enums\CardLegality;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\OracleCardLegality;
use App\Services\CommandZoneService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who may lead a deck and who may share the command zone with a commander,
 * judged on the cards' faces alone. Plain Partner pairs only with plain
 * Partner, never with a "Partner with" or "Partner—X" card, whose keywords
 * name their own partners; a planeswalker leads only in Brawl; a card
 * restricted in Duel Commander may not lead a Duel deck.
 */
class CommandZoneEligibilityTest extends TestCase
{
    #[Test]
    public function a_planeswalker_leads_a_brawl_deck_only(): void
    {
        $teferi = $this->card('Teferi, Master of Time', '+1: Draw a card, then discard a card.', 'Legendary Planeswalker — Teferi', power: null);

        $this->assertTrue(CommandZoneService::isCommanderCandidate($teferi, CardFormat::Brawl));
        $this->assertTrue(CommandZoneService::isCommanderCandidate($teferi, CardFormat::StandardBrawl));
        $this->assertFalse(CommandZoneService::isCommanderCandidate($teferi, CardFormat::Commander));
    }

    #[Test]
    public function a_legendary_creature_leads_in_every_commander_format(): void
    {
        $thrasios = $this->card('Thrasios, Triton Hero', '');

        $this->assertTrue(CommandZoneService::isCommanderCandidate($thrasios, CardFormat::Commander));
        $this->assertTrue(CommandZoneService::isCommanderCandidate($thrasios, CardFormat::Brawl));
    }

    #[Test]
    public function a_card_restricted_in_duel_does_not_lead_a_duel_deck(): void
    {
        $restrictedInDuel = $this->card('Thrasios, Triton Hero', '');
        $restrictedInDuel->setRelation('legalities', collect([
            new OracleCardLegality(['format' => CardFormat::Duel->value, 'legality' => CardLegality::Restricted->value]),
            new OracleCardLegality(['format' => CardFormat::Commander->value, 'legality' => CardLegality::Legal->value]),
        ]));
        $restrictedElsewhere = $this->card('Tymna the Weaver', '');
        $restrictedElsewhere->setRelation('legalities', collect([
            new OracleCardLegality(['format' => CardFormat::Duel->value, 'legality' => CardLegality::Legal->value]),
            new OracleCardLegality(['format' => CardFormat::Vintage->value, 'legality' => CardLegality::Restricted->value]),
        ]));

        $this->assertFalse(CommandZoneService::isCommanderCandidate($restrictedInDuel, CardFormat::Duel));
        $this->assertTrue(CommandZoneService::isCommanderCandidate($restrictedInDuel, CardFormat::Commander));
        $this->assertTrue(CommandZoneService::isCommanderCandidate($restrictedElsewhere, CardFormat::Duel));
    }

    #[Test]
    public function plain_partner_pairs_with_plain_partner(): void
    {
        $this->assertTrue(CommandZoneService::pairsWithCommander(
            $this->card('Thrasios, Triton Hero', 'Partner (You can have two commanders if both have partner.)'),
            $this->card('Tymna the Weaver', 'Lifelink'."\n".'Partner (You can have two commanders if both have partner.)'),
            CardFormat::Commander,
        ));
    }

    #[Test]
    public function plain_partner_does_not_pair_with_partner_with(): void
    {
        $this->assertFalse(CommandZoneService::pairsWithCommander(
            $this->card('Thrasios, Triton Hero', 'Partner (You can have two commanders if both have partner.)'),
            $this->card('Pir, Imaginative Rascal', 'Partner with Toothy, Imaginary Friend (When this creature enters, target player may put Toothy into their hand from their library, then shuffle.)'),
            CardFormat::Commander,
        ));
    }

    #[Test]
    public function plain_partner_does_not_pair_with_a_typed_partner(): void
    {
        $this->assertFalse(CommandZoneService::pairsWithCommander(
            $this->card('Thrasios, Triton Hero', 'Partner (You can have two commanders if both have partner.)'),
            $this->card('Wyll, Blade of Frontiers', "Partner\u{2014}Character select (You can have two commanders if both have this ability.)"),
            CardFormat::Commander,
        ));
    }

    #[Test]
    public function a_doctor_and_a_doctors_companion_pair_in_either_order(): void
    {
        $doctor = $this->card('The Tenth Doctor', 'Allons-y!', 'Legendary Creature — Time Lord Doctor');
        $rose = $this->card('Rose Tyler', "Doctor's companion (You can have two commanders if the other is the Doctor.)");

        $this->assertTrue(CommandZoneService::pairsWithCommander($doctor, $rose, CardFormat::Commander));
        $this->assertTrue(CommandZoneService::pairsWithCommander($rose, $doctor, CardFormat::Commander));
    }

    #[Test]
    public function a_doctors_companion_pairs_with_a_time_lord_doctor_only(): void
    {
        $rose = $this->card('Rose Tyler', "Doctor's companion (You can have two commanders if the other is the Doctor.)");

        $this->assertFalse(CommandZoneService::pairsWithCommander($rose, $this->card('Clara Oswald', "Doctor's companion"), CardFormat::Commander));
        $this->assertFalse(CommandZoneService::pairsWithCommander($rose, $this->card('Thrasios, Triton Hero', 'Partner'), CardFormat::Commander));
        $this->assertFalse(CommandZoneService::pairsWithCommander($rose, $this->card('Davros, Dalek Creator', '', 'Legendary Creature — Kaled Scientist'), CardFormat::Commander));
    }

    private function card(string $name, string $oracleText, string $typeLine = 'Legendary Creature — Human', ?string $power = '1'): OracleCard
    {
        $card = new OracleCard(['name' => $name]);
        $card->id = md5($name);
        $card->setRelation('faces', collect([new OracleCardFace([
            'face_index' => 0,
            'type_line' => $typeLine,
            'oracle_text' => $oracleText,
            'power' => $power,
            'toughness' => $power,
        ])]));

        return $card;
    }
}
