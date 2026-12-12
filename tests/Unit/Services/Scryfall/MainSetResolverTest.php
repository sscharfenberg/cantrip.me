<?php

namespace Tests\Unit\Services\Scryfall;

use App\Services\Scryfall\MainSetResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MainSetResolverTest extends TestCase
{
    private const SET = 'set-id';

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function printings(): array
    {
        return [
            'a plain printing' => [[], false],
            'a promo' => [['promo' => true], true],
            'an oversized card' => [['oversized' => true], true],
            'a booster-fun treatment' => [['promo_types' => ['boosterfun']], true],
            'a foil treatment' => [['promo_types' => ['chocobotrackfoil']], true],
            'a bundle promo' => [['promo_types' => ['bundle']], true],
            'a Universes Beyond card' => [['promo_types' => ['universesbeyond', 'ffvii']], false],
            'a starter-collection card' => [['promo_types' => ['startercollection']], false],
            'a borderless card' => [['border_color' => 'borderless'], true],
            'a borderless basic land' => [['border_color' => 'borderless', 'type_line' => 'Basic Land — Forest'], false],
            'a borderless snow basic' => [['border_color' => 'borderless', 'type_line' => 'Basic Snow Land — Forest'], false],
            'a booster-fun basic land' => [['promo_types' => ['boosterfun'], 'type_line' => 'Basic Land — Forest'], true],
            'a showcase frame' => [['frame_effects' => ['legendary', 'showcase']], true],
            'an extended-art frame' => [['frame_effects' => ['extendedart']], true],
            'an inverted frame' => [['frame_effects' => ['inverted']], false],
        ];
    }

    /**
     * @param  array<string, mixed>  $card
     */
    #[Test]
    #[DataProvider('printings')]
    public function a_special_version_is_a_variant(array $card, bool $variant): void
    {
        $this->assertSame($variant, MainSetResolver::isVariant($this->card('1', $card)));
    }

    #[Test]
    public function a_collector_number_counts_by_its_leading_digits(): void
    {
        $this->assertSame('49', MainSetResolver::slotOf('49a'));
        $this->assertSame('7', MainSetResolver::slotOf('007'));
        $this->assertSame('123456', MainSetResolver::slotOf('1234567'));
        $this->assertSame('★2', MainSetResolver::slotOf('★2'));
        $this->assertSame('S1', MainSetResolver::slotOf('S1'));
        $this->assertSame('2XM-1', MainSetResolver::slotOf('2XM-1'));
    }

    #[Test]
    public function a_set_without_a_printed_size_is_its_regular_printings(): void
    {
        $main = $this->resolve('expansion', 0, [
            $this->card('1', ['booster' => true]),
            $this->card('2', ['booster' => true]),
            $this->card('300', ['booster' => true, 'promo_types' => ['boosterfun']]),
            $this->card('301', ['booster' => true, 'digital' => true]),
        ]);

        $this->assertSame(['1', '2'], $main);
    }

    #[Test]
    public function a_booster_set_leaves_out_the_printings_not_in_its_boosters(): void
    {
        $main = $this->resolve('core', 0, [
            $this->card('1', ['booster' => true]),
            $this->card('2', ['booster' => true]),
            $this->card('400', ['booster' => false, 'promo_types' => ['startercollection']]),
        ]);

        $this->assertSame(['1', '2'], $main);
    }

    #[Test]
    public function a_set_sold_otherwise_keeps_the_printings_no_booster_holds(): void
    {
        $main = $this->resolve('commander', 0, [
            $this->card('1', ['booster' => false]),
            $this->card('90', ['booster' => false]),
            $this->card('300', ['booster' => false, 'promo_types' => ['boosterfun']]),
        ]);

        $this->assertSame(['1', '90'], $main);
    }

    #[Test]
    public function a_printed_size_that_describes_the_set_is_its_main_set(): void
    {
        $main = $this->resolve('expansion', 3, [
            $this->card('1', ['booster' => true]),
            $this->card('2', ['booster' => true, 'frame_effects' => ['showcase']]),
            $this->card('3', ['booster' => true]),
            $this->card('4', ['booster' => true]),
        ]);

        $this->assertSame(['1', '2', '3'], $main);
    }

    #[Test]
    public function a_commander_sets_printed_size_counts_only_its_new_cards(): void
    {
        $main = $this->resolve('commander', 1, [
            $this->card('1'),
            $this->card('2'),
        ]);

        $this->assertSame(['1', '2'], $main);
    }

    #[Test]
    public function a_printed_size_under_half_the_regular_cards_counts_only_the_new_ones(): void
    {
        $cards = [$this->card('1', ['booster' => true]), $this->card('2', ['booster' => true]), $this->card('3', ['booster' => true]), $this->card('4', ['booster' => true]), $this->card('5', ['booster' => true])];

        $this->assertSame(['1', '2', '3', '4', '5'], $this->resolve('draft_innovation', 2, $cards));
        $this->assertSame(['1', '2', '3'], $this->resolve('draft_innovation', 3, $cards));
    }

    #[Test]
    public function a_set_of_special_versions_has_no_main_set(): void
    {
        $this->assertSame([], $this->resolve('promo', 0, [$this->card('1', ['promo' => true])]));
    }

    #[Test]
    public function a_printing_of_an_unknown_set_is_left_out(): void
    {
        $resolver = new MainSetResolver;
        $resolver->add($this->card('1'));

        $this->assertSame([], $resolver->mainPrintingIds([]));
    }

    /**
     * @param  list<array<string, mixed>>  $cards
     * @return list<string> the main printings' collector numbers
     */
    private function resolve(string $type, int $printedSize, array $cards): array
    {
        $resolver = new MainSetResolver;
        foreach ($cards as $card) {
            $resolver->add($card);
        }
        $ids = $resolver->mainPrintingIds([self::SET => ['printed_size' => $printedSize, 'set_type' => $type]]);
        $numbers = array_map(fn (string $id): string => substr($id, strlen('id-')), $ids);
        sort($numbers, SORT_NATURAL);

        return $numbers;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function card(string $number, array $overrides = []): array
    {
        return array_merge([
            'id' => "id-{$number}",
            'set_id' => self::SET,
            'collector_number' => $number,
            'type_line' => 'Creature — Elf',
            'digital' => false,
        ], $overrides);
    }
}
