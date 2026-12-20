<?php

namespace Tests\Feature;

use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every card search ranks by popularity on EDHREC (`oracle_cards.edhrec_rank`)
 * within its name tiers — exact, prefix, first word — before shorter names,
 * cards EDHREC does not rank after all ranked ones; a search by tokens alone
 * lists the most played cards first. Searches rooted at printings rank each by
 * its card's rank. The card details show the rank and EDHREC's link.
 */
class EdhrecRankingTest extends TestCase
{
    use RefreshDatabase;

    private Set $set;

    protected function setUp(): void
    {
        parent::setUp();

        // The name ranking every card search shares orders by CHAR_LENGTH,
        // which Postgres has and SQLite lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('CHAR_LENGTH', fn ($value): int => mb_strlen((string) $value), 1);

        $this->set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test Set',
            'code' => 'tst',
            'released_at' => '2024-01-01',
            'card_count' => 5,
            'scryfall_uri' => 'https://example.com/set',
            'path' => '/sets/test',
            'set_type' => 'expansion',
        ]);

        // Within the prefix tier, shortest first would be Sola, Solemnity,
        // Sol Talisman, Solemn Simulacrum; by rank it is the other way round
        // for the ranked ones, and the unranked Sola goes last.
        $this->card('Solemn Simulacrum', 3, 'Artifact Creature — Golem');
        $this->card('Sol Talisman', 400, 'Artifact');
        $this->card('Solemnity', 2000, 'Enchantment');
        $this->card('Sola', null, 'Artifact');
        $this->card('Sol', 9000, 'Artifact');
    }

    #[Test]
    public function a_name_search_ranks_the_most_played_first_within_a_tier(): void
    {
        $names = array_column($this->getJson('/api/cards/lookup?q=sol')->assertOk()->json('cards'), 'name');

        $this->assertSame(['Sol', 'Solemn Simulacrum', 'Sol Talisman', 'Solemnity', 'Sola'], $names, 'the exact match first however rarely played, then by rank, the unranked last');
    }

    #[Test]
    public function a_search_by_tokens_alone_lists_the_most_played_first(): void
    {
        $names = array_column($this->getJson('/api/cards/lookup?q='.urlencode('t:artifact'))->assertOk()->json('cards'), 'name');

        $this->assertSame(['Solemn Simulacrum', 'Sol Talisman', 'Sol', 'Sola'], $names);
    }

    #[Test]
    public function a_search_of_printings_ranks_each_by_its_cards_rank(): void
    {
        $names = array_column($this->getJson('/api/card-image?q=sol')->assertOk()->json('results'), 'name');

        $this->assertSame(['Sol', 'Solemn Simulacrum', 'Sol Talisman', 'Solemnity', 'Sola'], $names);
    }

    #[Test]
    public function the_card_details_show_the_rank_and_the_link(): void
    {
        $printing = DefaultCard::query()->where('name', 'Solemn Simulacrum')->firstOrFail();

        $this->actingAs(User::factory()->create())
            ->getJson("/cards/{$printing->id}/preview")
            ->assertOk()
            ->assertJsonPath('edhrec_rank', 3)
            ->assertJsonPath('edhrec_uri', 'https://edhrec.com/route/?cc=Solemn+Simulacrum');

        $unranked = DefaultCard::query()->where('name', 'Sola')->firstOrFail();
        $this->getJson("/cards/{$unranked->id}/preview")
            ->assertOk()
            ->assertJsonPath('edhrec_rank', null)
            ->assertJsonPath('edhrec_uri', null);
    }

    private function card(string $name, ?int $rank, string $typeLine): void
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 2,
            'type_line' => $typeLine,
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
            'edhrec_rank' => $rank,
            'edhrec_uri' => $rank === null ? null : 'https://edhrec.com/route/?cc='.urlencode($name),
        ]);
        OracleCardFace::create([
            'id' => (string) Str::uuid(),
            'oracle_card_id' => $oracle->id,
            'face_index' => 0,
            'name' => $name,
            'type_line' => $typeLine,
        ]);
        DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => mb_strtolower($name),
            'collector_number' => (string) random_int(1, 999),
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'rare',
            'set_id' => $this->set->id,
            'oracle_id' => $oracle->id,
            'card_image_0' => '/images/'.Str::slug($name).'.webp',
        ]);
    }
}
