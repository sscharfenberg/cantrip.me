<?php

namespace Tests\Feature;

use App\Models\CardStack;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Sets for set completion: "Test Set" is printed with three numbers, the
 * third in two variants (3a, 3b), plus #4 beyond its printed size, a #★2
 * outside it too and a digital #5; "No Size Set" has no printed size;
 * "Empty Set" one printing nobody owns; a memorabilia and a digital set.
 * The user owns #1 twice, #3b, #★2, #4 only as a proxy, the digital #5,
 * No Size Set's #2 and a card of the memorabilia and the digital set;
 * someone else owns #2.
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

        $this->set('tst', 'Test Set', 3, 'expansion', false, ['1', '2', '3a', '3b', '4', '5' => true, '★2']);
        $this->set('nos', 'No Size Set', 0, 'promo', false, ['1', '2']);
        $this->set('mem', 'Memorabilia Set', 0, 'memorabilia', false, ['1']);
        $this->set('dig', 'Digital Set', 0, 'alchemy', true, ['1']);
        $this->set('emp', 'Empty Set', 10, 'expansion', false, ['1']);

        $this->own('tst #1', 2);
        $this->own('tst #3b', 1);
        $this->own('tst #★2', 1);
        $this->own('tst #4', 1, proxy: true);
        $this->own('tst #5', 1);
        $this->own('nos #2', 1);
        $this->own('mem #1', 1);
        $this->own('dig #1', 1);
        $this->own('tst #2', 1, user: User::factory()->create());
    }

    /**
     * @param  array<int|string, string|bool>  $numbers  collector numbers; `number => true` is a digital printing
     */
    private function set(string $code, string $name, int $printedSize, string $type, bool $digital, array $numbers): void
    {
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'code' => $code,
            'name' => $name,
            'printed_size' => $printedSize,
            'card_count' => count($numbers),
            'set_type' => $type,
            'digital' => $digital,
            'released_at' => '2020-01-01',
            'scryfall_uri' => 'https://example.com/set',
            'path' => "/storage/set/{$code}.svg",
        ]);
        foreach ($numbers as $key => $value) {
            $number = is_string($value) ? $value : (string) $key;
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
                'digital' => $digital || $value === true,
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
