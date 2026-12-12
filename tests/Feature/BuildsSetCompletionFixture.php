<?php

namespace Tests\Feature;

use App\Models\CardStack;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Sets for set completion: "Test Set"'s main set is #1 (double-faced), #2,
 * #2XM-1 (a number of its own), #3 in two variants (3a, 3b) and #S1; #2s,
 * #4 and #★2 are special versions outside it, #5 a digital printing.
 * "No Size Set" — a promo set — has no main set;
 * "Empty Set" one main printing nobody owns; a memorabilia and a digital
 * set. The user owns #1 twice, #2s, #3b, #S1, #★2, #4 only as a proxy, the
 * digital #5, No Size Set's #2 and a card of the memorabilia and the
 * digital set; someone else owns #2. #1 costs 2.25 €, #2s 0.40 €, the
 * proxied #4 100 € and the digital #5 50 €; nothing else has a price.
 */
trait BuildsSetCompletionFixture
{
    private User $user;

    private string $oracleId;

    /** @var array<string, DefaultCard> "set code #number" → printing */
    private array $printings = [];

    private function buildSetCompletionFixture(): void
    {
        $this->user = User::factory()->create();
        $this->oracleId = (string) Str::uuid();
        OracleCard::create([
            'id' => $this->oracleId,
            'name' => 'Llanowar Elves',
            'searchable_name' => 'llanowar elves',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'type_line' => 'Creature — Elf Druid',
            'scryfall_uri' => 'https://example.com/elves',
        ]);

        $this->set('tst', 'Test Set', 'expansion', false, ['1', '2', '2s', '2XM-1', '3a', '3b', '4', '5', 'S1', '★2'], main: ['1', '2', '2XM-1', '3a', '3b', 'S1'], digitalPrintings: ['5']);
        $this->set('nos', 'No Size Set', 'promo', false, ['1', '2']);
        $this->set('mem', 'Memorabilia Set', 'memorabilia', false, ['1'], main: ['1']);
        $this->set('dig', 'Digital Set', 'alchemy', true, ['1']);
        $this->set('emp', 'Empty Set', 'expansion', false, ['1'], main: ['1']);
        $this->printings['tst #1']->update(['card_image_1' => 'back.jpg', 'price_eur' => 2.25]);
        $this->printings['tst #2s']->update(['price_eur' => 0.40]);
        $this->printings['tst #4']->update(['price_eur' => 100]);
        $this->printings['tst #5']->update(['price_eur' => 50]);

        $this->own('tst #1', 2);
        $this->own('tst #2s', 1);
        $this->own('tst #3b', 1);
        $this->own('tst #S1', 1);
        $this->own('tst #★2', 1);
        $this->own('tst #4', 1, proxy: true);
        $this->own('tst #5', 1);
        $this->own('nos #2', 1);
        $this->own('mem #1', 1);
        $this->own('dig #1', 1);
        $this->own('tst #2', 1, user: User::factory()->create());
    }

    /**
     * @param  list<string>  $numbers  collector numbers
     * @param  list<string>  $main  the numbers that are part of the main set
     * @param  list<string>  $digitalPrintings  the numbers printed only digitally
     */
    private function set(string $code, string $name, string $type, bool $digital, array $numbers, array $main = [], array $digitalPrintings = []): void
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'code' => $code,
            'name' => $name,
            'card_count' => count($numbers),
            'set_type' => $type,
            'digital' => $digital,
            'released_at' => '2020-01-01',
            'scryfall_uri' => 'https://example.com/set',
            'path' => "/storage/set/{$code}.svg",
        ]);
        foreach ($numbers as $number) {
            $this->printings["{$code} #{$number}"] = DefaultCard::create([
                'id' => (string) Str::uuid(),
                'name' => 'Llanowar Elves',
                'searchable_name' => 'llanowar elves',
                'collector_number' => $number,
                'layout' => 'normal',
                'lang' => 'en',
                'finishes' => 1,
                'games' => 1,
                'rarity' => 'common',
                'digital' => $digital || in_array($number, $digitalPrintings, true),
                'main_set' => in_array($number, $main, true),
                'set_id' => $set->id,
                'oracle_id' => $this->oracleId,
                'card_image_0' => 'image.jpg',
            ]);
        }
    }

    private function own(string $printing, int $amount, bool $proxy = false, ?User $user = null): void
    {
        CardStack::create([
            'user_id' => ($user ?? $this->user)->id,
            'default_card_id' => $this->printings[$printing]->id,
            'amount' => $amount,
            'finish' => 1,
            'language' => 'en',
            'proxy' => $proxy,
        ]);
    }
}
