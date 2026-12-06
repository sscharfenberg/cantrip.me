<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Accounts that never verified their address are deleted after a grace
 * period ({@see User::prunable}); an account that owns anything, or was
 * changed recently, stays.
 */
class PruneUnverifiedUsersTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function only_an_old_unverified_account_that_owns_nothing_is_deleted(): void
    {
        $old = now()->subDays(User::UNVERIFIED_GRACE_DAYS + 1);
        $stale = $this->unverified($old, $old);
        $young = $this->unverified(now()->subDays(User::UNVERIFIED_GRACE_DAYS - 1), now()->subDays(User::UNVERIFIED_GRACE_DAYS - 1));
        $changedLately = $this->unverified($old, now()->subDays(5));
        $verified = User::factory()->create(['created_at' => $old, 'updated_at' => $old]);
        $reverifying = User::factory()->reverifying()->create();
        User::query()->whereKey($reverifying->id)->update(['created_at' => $old, 'updated_at' => $old]);
        $withDeck = $this->unverified($old, $old);
        Deck::create([
            'user_id' => $withDeck->id,
            'name' => 'Burn',
            'format' => CardFormat::Legacy->value,
            'state' => DeckState::Planned->value,
        ]);
        $withContainer = $this->unverified($old, $old);
        Container::create(['user_id' => $withContainer->id, 'name' => 'Binder', 'type' => 'binder', 'sort_order' => 1]);
        $withStack = $this->unverified($old, $old);
        CardStack::create([
            'user_id' => $withStack->id,
            'default_card_id' => $this->printing()->id,
            'amount' => 1,
            'finish' => 1,
            'language' => 'en',
        ]);

        $this->artisan('model:prune', ['--model' => [User::class]])->assertSuccessful();

        $this->assertNull($stale->fresh());
        foreach ([$young, $changedLately, $verified, $reverifying, $withDeck, $withContainer, $withStack] as $kept) {
            $this->assertNotNull($kept->fresh());
        }
    }

    #[Test]
    public function verifying_remembers_the_first_time(): void
    {
        $fresh = User::factory()->unverified()->create();
        $fresh->markEmailAsVerified();
        $this->assertNotNull($fresh->fresh()->first_verified_at);

        $reverifying = User::factory()->reverifying()->create();
        $first = $reverifying->first_verified_at->toDateTimeString();
        $reverifying->markEmailAsVerified();
        $this->assertSame($first, $reverifying->fresh()->first_verified_at->toDateTimeString());
        $this->assertNotNull($reverifying->fresh()->email_verified_at);
    }

    #[Test]
    public function the_migration_counts_a_verified_or_since_changed_account_as_verified_once(): void
    {
        $migration = require database_path('migrations/2026_12_06_190712_add_first_verified_at_to_users_table.php');
        $migration->down();
        $created = now()->subYear();
        $verified = $this->rawUser('verified', $created, $created, $created->copy()->addDay());
        $changed = $this->rawUser('changed', $created, $created->copy()->addMonth(), null);
        $untouched = $this->rawUser('untouched', $created, $created, null);

        $migration->up();

        $firstVerified = DB::table('users')->pluck('first_verified_at', 'id');
        $this->assertNotNull($firstVerified[$verified]);
        $this->assertNotNull($firstVerified[$changed]);
        $this->assertNull($firstVerified[$untouched]);
    }

    #[Test]
    public function the_prune_is_scheduled_nightly_for_users(): void
    {
        $schedule = new Schedule;
        ScheduleFacade::swap($schedule);
        require base_path('routes/console.php');

        $events = array_values(array_filter(
            $schedule->events(),
            fn (Event $event): bool => str_contains((string) $event->command, 'model:prune'),
        ));

        $this->assertCount(1, $events);
        $this->assertStringContainsString('User', (string) $events[0]->command);
        $this->assertSame('15 3 * * *', $events[0]->expression);
    }

    private function rawUser(string $name, mixed $createdAt, mixed $updatedAt, mixed $verifiedAt): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'name' => $name.'-account',
            'email' => $name.'@example.com',
            'password' => 'x',
            'locale' => 'de',
            'currency' => 'eur',
            'email_verified_at' => $verifiedAt,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ]);

        return $id;
    }

    private function unverified(mixed $createdAt, mixed $updatedAt): User
    {
        $user = User::factory()->unverified()->create();
        User::query()->whereKey($user->id)->update(['created_at' => $createdAt, 'updated_at' => $updatedAt]);

        return $user;
    }

    private function printing(): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Sol Ring',
            'searchable_name' => 'sol ring',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/sol-ring',
        ]);
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Commander',
            'code' => 'cmd',
            'released_at' => '2011-06-17',
            'card_count' => 1,
            'set_type' => 'commander',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'cmd',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Sol Ring',
            'searchable_name' => 'sol ring',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'uncommon',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
