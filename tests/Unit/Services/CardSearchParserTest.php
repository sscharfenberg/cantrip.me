<?php

namespace Tests\Unit\Services;

use App\Services\CardSearchParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CardSearchParserTest extends TestCase
{
    #[Test]
    public function a_name_alone_needs_two_characters(): void
    {
        $this->assertNull(CardSearchParser::parse('g'));
        $this->assertSame(['goblin', 'guide'], CardSearchParser::parse('goblin guide')['name_segments']);
        $this->assertSame([], CardSearchParser::parse('goblin guide')['filters']);
    }

    #[Test]
    public function a_card_token_alone_is_a_search(): void
    {
        $parsed = CardSearchParser::parse('t:goblin');

        $this->assertNotNull($parsed);
        $this->assertSame([], $parsed['name_segments']);
        $this->assertSame([['field' => 'type', 'negated' => false, 'operator' => ':', 'value' => 'goblin']], $parsed['filters']);
    }

    #[Test]
    public function tokens_and_name_segments_mix_in_any_order(): void
    {
        $parsed = CardSearchParser::parse('t:legendary goblin -o:"haste" mv<=3 set:m10 cn:140');

        $this->assertSame(['goblin'], $parsed['name_segments']);
        $this->assertSame('m10', $parsed['set_code']);
        $this->assertSame('140', $parsed['collector_number']);
        $this->assertSame([
            ['field' => 'type', 'negated' => false, 'operator' => ':', 'value' => 'legendary'],
            ['field' => 'oracle', 'negated' => true, 'operator' => ':', 'value' => 'haste'],
            ['field' => 'mv', 'negated' => false, 'operator' => '<=', 'value' => 3.0],
        ], $parsed['filters']);
    }

    #[Test]
    public function a_negated_set_or_collector_number_is_a_filter(): void
    {
        $parsed = CardSearchParser::parse('bolt -set:M10 -cn:140 -e:lea');

        $this->assertSame(['bolt'], $parsed['name_segments']);
        $this->assertNull($parsed['set_code']);
        $this->assertNull($parsed['collector_number']);
        $this->assertSame([
            ['field' => 'set', 'negated' => true, 'operator' => ':', 'value' => 'm10'],
            ['field' => 'number', 'negated' => true, 'operator' => ':', 'value' => '140'],
            ['field' => 'set', 'negated' => true, 'operator' => ':', 'value' => 'lea'],
        ], $parsed['filters']);
    }

    #[Test]
    public function a_comparison_with_multicoloured_that_holds_for_every_card_or_none_is_no_token(): void
    {
        $this->assertNull(CardSearchParser::parse('c<=m'));
        $this->assertNull(CardSearchParser::parse('id>m'));
    }

    #[Test]
    public function a_quoted_value_keeps_its_spaces_and_hides_what_looks_like_a_token(): void
    {
        $parsed = CardSearchParser::parse('o:"draw a card. set:abc" bolt');

        $this->assertSame(['bolt'], $parsed['name_segments']);
        $this->assertNull($parsed['set_code']);
        $this->assertSame('draw a card. set:abc', $parsed['filters'][0]['value']);
    }

    #[Test]
    public function an_unclosed_quote_takes_the_rest_of_the_query(): void
    {
        $this->assertSame('draw a', CardSearchParser::parse('o:"draw a')['filters'][0]['value']);
    }

    #[Test]
    public function only_known_prefixes_are_tokens(): void
    {
        $parsed = CardSearchParser::parse('Circle of Protection: Red');

        $this->assertSame([], $parsed['filters']);
        $this->assertSame(['Circle', 'of', 'Protection:', 'Red'], $parsed['name_segments']);
        $this->assertSame([], CardSearchParser::parse('cn:12')['filters'], 'cn: is the collector number, not c: with "n:12"');
        $this->assertSame([], CardSearchParser::parse('bolt-t:land')['filters'], 'a token starts a word');
    }

    #[Test]
    public function a_token_without_a_meaningful_value_is_dropped(): void
    {
        $this->assertNull(CardSearchParser::parse('r:'));
        $this->assertNull(CardSearchParser::parse('mv>=x'));
        $this->assertNull(CardSearchParser::parse('c:purple'));
        $this->assertNull(CardSearchParser::parse('t<creature'));
        $this->assertSame(['elf'], CardSearchParser::parse('elf r:')['name_segments']);
    }

    /**
     * @return array<string, array{string, string, float}>
     */
    public static function manaValues(): array
    {
        return [
            'colon is equals' => ['mv:3', '=', 3.0],
            'cmc alias' => ['cmc>2', '>', 2.0],
            'manavalue alias' => ['manavalue!=0', '!=', 0.0],
            'half' => ['mv>=0.5', '>=', 0.5],
        ];
    }

    #[Test]
    #[DataProvider('manaValues')]
    public function mana_value_compares(string $query, string $operator, float $value): void
    {
        $filter = CardSearchParser::parse($query)['filters'][0];

        $this->assertSame(['mv', $operator, $value], [$filter['field'], $filter['operator'], $filter['value']]);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function rarities(): array
    {
        return [
            'word' => ['rarity:mythic', ['mythic']],
            'initial' => ['r:u', ['uncommon']],
            'at least rare' => ['r>=rare', ['rare', 'special', 'mythic', 'bonus']],
            'below rare' => ['r<r', ['common', 'uncommon']],
            'not common' => ['r!=c', ['uncommon', 'rare', 'special', 'mythic', 'bonus']],
        ];
    }

    #[Test]
    #[DataProvider('rarities')]
    public function rarity_names_the_rarities_that_match(string $query, array $rarities): void
    {
        $this->assertSame($rarities, CardSearchParser::parse($query)['filters'][0]['value']);
    }

    /**
     * @return array<string, array{string, string, string, string, bool}>
     */
    public static function colors(): array
    {
        return [
            'c: is at least' => ['c:rg', 'color', '>=', 'RG', false],
            'id: is at most' => ['id:gr', 'identity', '<=', 'RG', false],
            'letters in WUBRG order' => ['color=gwu', 'color', '=', 'WUG', false],
            'colour words' => ['ci:esper', 'identity', '<=', 'WUB', false],
            'one colour word' => ['c:red', 'color', '>=', 'R', false],
            'colourless' => ['c:c', 'color', '=', '', false],
            'colourless identity' => ['id:colorless', 'identity', '=', '', false],
            'coloured' => ['c!=c', 'color', '!=', '', false],
            'more than colourless' => ['c>c', 'color', '>', '', false],
            'multicoloured' => ['c:m', 'color', '>=', 'M', false],
            'multicoloured identity' => ['id:m', 'identity', '>=', 'M', false],
            'not multicoloured' => ['-c:multi', 'color', '>=', 'M', true],
            'not exactly multicoloured' => ['c!=m', 'color', '>=', 'M', true],
            'fewer than multicoloured' => ['c<m', 'color', '>=', 'M', true],
            'negated' => ['-id:b', 'identity', '<=', 'B', true],
        ];
    }

    #[Test]
    #[DataProvider('colors')]
    public function colors_compare_as_scryfall_reads_them(string $query, string $field, string $operator, string $value, bool $negated): void
    {
        $filter = CardSearchParser::parse($query)['filters'][0];

        $this->assertSame([$field, $operator, $value, $negated], [$filter['field'], $filter['operator'], $filter['value'], $filter['negated']]);
    }
}
