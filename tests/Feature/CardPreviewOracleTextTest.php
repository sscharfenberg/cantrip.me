<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\Finish;
use App\Models\CardStack;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\Set;
use App\Models\Symbol;
use App\Models\User;
use App\Services\CardPreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Both card previews (`GET /cards/{defaultCard}/preview` and the card stack's)
 * send each face's Oracle text, front first, by its index and without the
 * faces that have none, and the symbols that text uses as the symbols table knows them: the
 * SVG to draw and what it means. A notation the table does not know is left
 * to stay text, and a symbol the text does not use is not sent.
 */
class CardPreviewOracleTextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->symbol('{T}', '/symbol/T.svg', 'tap this permanent');
        $this->symbol('{G}', '/symbol/G.svg', 'one green mana');
        $this->symbol('{R}', '/symbol/R.svg', 'one red mana');
    }

    #[Test]
    public function it_sends_the_text_and_the_symbols_it_uses(): void
    {
        $printing = $this->printing('Llanowar Elves', [[0, 'Llanowar Elves', '{T}: Add {G}. ({Z} is no symbol.)']]);

        $response = $this->getJson("/cards/{$printing->id}/preview")
            ->assertOk()
            ->assertJsonPath('oracle_text', [['face' => 0, 'name' => 'Llanowar Elves', 'text' => '{T}: Add {G}. ({Z} is no symbol.)']]);

        // Keyed by notation, in no particular order; {R} is known but unused, {Z} used but unknown.
        $this->assertEquals([
            '{T}' => ['path' => '/symbol/T.svg', 'english' => 'tap this permanent'],
            '{G}' => ['path' => '/symbol/G.svg', 'english' => 'one green mana'],
        ], $response->json('symbols'));
    }

    #[Test]
    public function it_sends_each_face_front_first_and_leaves_out_a_face_without_text(): void
    {
        $printing = $this->printing('Delver of Secrets // Insectile Aberration', [
            [1, 'Insectile Aberration', null],
            [0, 'Delver of Secrets', 'At the beginning of your upkeep, look at the top card of your library.'],
        ]);

        $this->getJson("/cards/{$printing->id}/preview")
            ->assertOk()
            ->assertJsonPath('oracle_text', [
                ['face' => 0, 'name' => 'Delver of Secrets', 'text' => 'At the beginning of your upkeep, look at the top card of your library.'],
            ])
            ->assertJsonPath('symbols', []);

        $split = $this->printing('Fire // Ice', [
            [1, 'Ice', 'Tap target permanent. Draw a card.'],
            [0, 'Fire', 'Fire deals 2 damage divided as you choose among one or two targets.'],
        ]);

        $this->assertSame(
            ['Fire', 'Ice'],
            array_column($this->getJson("/cards/{$split->id}/preview")->json('oracle_text'), 'name'),
        );
    }

    #[Test]
    public function it_puts_the_front_face_first_in_whatever_order_the_faces_arrive(): void
    {
        // Postgres returns rows in no promised order; SQLite reads these
        // through the unique (oracle_card_id, face_index) index, sorted.
        $oracle = new OracleCard(['name' => 'Fire // Ice']);
        $oracle->setRelation('faces', collect([
            new OracleCardFace(['face_index' => 1, 'name' => 'Ice', 'oracle_text' => 'Draw a card.']),
            new OracleCardFace(['face_index' => 0, 'name' => 'Fire', 'oracle_text' => 'Fire deals 2 damage.']),
        ]));
        $oracle->setRelation('legalities', collect());
        $oracle->setRelation('rulings', collect());
        $card = new DefaultCard(['name' => 'Fire // Ice']);
        $card->setRelation('oracle', $oracle);
        $card->setRelation('set', null);
        $card->setRelation('artist', null);

        $payload = CardPreviewService::payloadFor($card, Currency::Eur);

        $this->assertSame(['Fire', 'Ice'], array_column($payload['oracle_text'], 'name'));
    }

    #[Test]
    public function a_face_keeps_its_index_when_a_face_before_it_has_no_text(): void
    {
        $printing = $this->printing('Vanilla Front // Ability Back', [
            [0, 'Vanilla Front', null],
            [1, 'Ability Back', 'Flying'],
        ]);

        $this->getJson("/cards/{$printing->id}/preview")
            ->assertOk()
            ->assertJsonPath('oracle_text', [['face' => 1, 'name' => 'Ability Back', 'text' => 'Flying']]);
    }

    #[Test]
    public function the_card_stack_preview_sends_them_too(): void
    {
        $user = User::factory()->create();
        $printing = $this->printing('Prodigal Pyromancer', [[0, 'Prodigal Pyromancer', '{T}: This creature deals 1 damage to any target.']]);
        $stack = CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'amount' => 1,
            'finish' => Finish::Nonfoil->value,
            'language' => 'en',
        ]);

        $this->actingAs($user)
            ->getJson("/collection/cardstack/{$stack->id}/preview")
            ->assertOk()
            ->assertJsonPath('oracle_text.0.text', '{T}: This creature deals 1 damage to any target.')
            ->assertJsonPath('symbols', ['{T}' => ['path' => '/symbol/T.svg', 'english' => 'tap this permanent']]);
    }

    /**
     * A printing of a new card with the given faces.
     *
     * @param  list<array{0: int, 1: string, 2: string|null}>  $faces  Face index, name, Oracle text.
     */
    private function printing(string $name, array $faces): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => '1',
            'layout' => count($faces) > 1 ? 'transform' : 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
        ]);
        foreach ($faces as [$index, $faceName, $text]) {
            OracleCardFace::create([
                'id' => (string) Str::uuid(),
                'oracle_card_id' => $oracle->id,
                'face_index' => $index,
                'name' => $faceName,
                'type_line' => 'Creature',
                'oracle_text' => $text,
            ]);
        }
        $code = Str::lower(Str::random(4));
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => "Set {$code}",
            'code' => $code,
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }

    private function symbol(string $notation, string $path, string $english): void
    {
        Symbol::create([
            'id' => (string) Str::uuid(),
            'symbol' => $notation,
            'english' => $english,
            'colors' => '',
            'path' => $path,
        ]);
    }
}
