<?php

namespace Tests\Postgres;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use ArrayObject;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;

/**
 * A quantity change and a zone move re-read their deck card under a row lock,
 * so two requests arriving together (a burst of clicks, a second tab) add up
 * instead of the later one writing — or judging a copy limit by — a quantity
 * the earlier one replaced. SQLite has no row locks; `lockForUpdate()`
 * compiles to nothing there.
 *
 * A second connection watches: right after the request's first read of the
 * row inside its transaction, it must not be able to lock the row itself.
 */
class DeckCardQuantityLockTest extends PostgresTestCase
{
    private const OBSERVER = 'pgsql_observer';

    /**
     * No wrapping transaction: the observer, another connection, sees only
     * committed rows. tearDown() empties the tables instead.
     *
     * @var list<string>
     */
    protected $connectionsToTransact = [];

    protected function tearDown(): void
    {
        DB::purge(self::OBSERVER);
        if ($this->onThrowawayPostgres) {
            DB::statement('TRUNCATE users, oracle_cards, sets CASCADE');
        }

        parent::tearDown();
    }

    #[Test]
    public function the_row_is_locked_from_the_first_read_inside_the_transaction(): void
    {
        [$user, $deck, $deckCard] = $this->deckCard(quantity: 2);
        $observations = $this->watchLocksOn($deckCard);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$deckCard->id}/quantity", ['delta' => 1])
            ->assertOk();

        $this->assertLockedFromTheFirstRead($observations);
        $this->assertSame(3, $deckCard->fresh()->quantity);
    }

    #[Test]
    public function a_zone_move_locks_the_row_from_the_first_read_inside_the_transaction(): void
    {
        [$user, $deck, $deckCard] = $this->deckCard(quantity: 2);
        $observations = $this->watchLocksOn($deckCard);

        $this->actingAs($user)
            ->patchJson("/api/decks/{$deck->id}/cards/{$deckCard->id}/move-zone", ['zone' => DeckZone::Side->value])
            ->assertOk();

        $this->assertLockedFromTheFirstRead($observations);
        $this->assertSame(1, $deckCard->fresh()->quantity);
    }

    /**
     * Right after each read of `deck_cards` inside the request's transaction,
     * ask the observer connection whether it could lock `$deckCard` itself.
     *
     * @return ArrayObject<int, bool>
     */
    private function watchLocksOn(DeckCard $deckCard): ArrayObject
    {
        $observer = $this->observer();
        $observations = new ArrayObject;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($observer, $deckCard, $observations): void {
            if ($query->connectionName === self::OBSERVER
                || $query->connection->transactionLevel() === 0
                || ! preg_match('/^select .* from "deck_cards"/i', $query->sql)) {
                return;
            }
            $observations[] = $this->isLockedElsewhere($observer, $deckCard->id);
        });

        return $observations;
    }

    /**
     * @param  ArrayObject<int, bool>  $observations
     */
    private function assertLockedFromTheFirstRead(ArrayObject $observations): void
    {
        $this->assertNotSame([], $observations->getArrayCopy(), 'the request never read the deck card inside a transaction');
        $this->assertTrue($observations[0], 'the first read inside the transaction left the row unlocked');
    }

    private function observer(): Connection
    {
        config(['database.connections.'.self::OBSERVER => config('database.connections.'.config('database.default'))]);

        return DB::connection(self::OBSERVER);
    }

    /**
     * Whether another transaction holds the row: `NOWAIT` fails at once with
     * 55P03 (lock_not_available) instead of waiting for it.
     */
    private function isLockedElsewhere(Connection $observer, string $deckCardId): bool
    {
        try {
            $observer->select('select id from deck_cards where id = ? for update nowait', [$deckCardId]);

            return false;
        } catch (QueryException $e) {
            if ($e->getCode() === '55P03') {
                return true;
            }

            throw $e;
        }
    }

    /**
     * @return array{0: User, 1: Deck, 2: DeckCard}
     */
    private function deckCard(int $quantity): array
    {
        $user = User::factory()->create();
        $deck = Deck::create([
            'user_id' => $user->id,
            'name' => 'Lands',
            'format' => CardFormat::Legacy->value,
            'state' => DeckState::Built->value,
            'collection_mode' => 'A',
        ]);
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Forest',
            'searchable_name' => 'forest',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 0,
            'color_identity' => 'G',
            'type_line' => 'Basic Land — Forest',
            'scryfall_uri' => 'https://example.com/forest',
        ]);
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Alpha',
            'code' => 'lea',
            'released_at' => '1993-08-05',
            'card_count' => 1,
            'set_type' => 'core',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'lea',
        ]);
        $printing = DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Forest',
            'searchable_name' => 'forest',
            'collector_number' => '294',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
        $deckCard = DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $oracle->id,
            'default_card_id' => $printing->id,
            'zone' => DeckZone::Main->value,
            'quantity' => $quantity,
        ]);

        return [$user, $deck, $deckCard];
    }
}
