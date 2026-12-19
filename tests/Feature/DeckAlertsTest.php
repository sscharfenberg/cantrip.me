<?php

namespace Tests\Feature;

use App\Console\Commands\Scryfall\UpdateEverything;
use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\DeckAlertKind;
use App\Enums\DeckState;
use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckAlert;
use App\Models\DeckCard;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use App\Notifications\DeckAlertsNotification;
use App\Notifications\ScryfallUpdateFailedNotification;
use App\Services\DeckAlertService;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Deck alerts (DeckAlertService): what the nightly Scryfall update changes under a built deck —
 * read live against the new build, stored after the swap, shown and dismissed on the pages, mailed
 * to owners who asked for it.
 *
 * The "new build" is a copy of `legalities` and `oracle_cards` made after the live fixtures,
 * changed the way a night's data would change it.
 */
class DeckAlertsTest extends TestCase
{
    use RefreshDatabase;

    private ?Set $set = null;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cantrip.deck_alerts.mail' => true]);
        $this->owner = User::factory()->create(['deck_alert_mails' => true]);
    }

    private function deck(string $name, CardFormat $format = CardFormat::Commander, DeckState $state = DeckState::Built, ?User $user = null): Deck
    {
        return Deck::create([
            'user_id' => ($user ?? $this->owner)->id,
            'name' => $name,
            'format' => $format->value,
            'state' => $state->value,
        ]);
    }

    /** A card, legal everywhere it is named, with one printing. */
    private function card(string $name, bool $gameChanger = false, array $bannedIn = []): OracleCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/'.Str::slug($name),
            'game_changer' => $gameChanger,
        ]);
        foreach ([CardFormat::Commander, CardFormat::Modern] as $format) {
            DB::table('legalities')->insert([
                'oracle_card_id' => $oracle->id,
                'format' => $format->value,
                'legality' => in_array($format, $bannedIn, true) ? 'banned' : 'legal',
            ]);
        }

        $this->set ??= Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test set',
            'code' => 'tst',
            'released_at' => '2026-01-01',
            'card_count' => 1,
            'set_type' => 'expansion',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'tst',
        ]);
        DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'searchable_name' => strtolower($name),
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'common',
            'set_id' => $this->set->id,
            'oracle_id' => $oracle->id,
            'card_image_0' => '/images/'.Str::slug($name).'.webp',
        ]);

        return $oracle;
    }

    private function play(Deck $deck, OracleCard $card, DeckZone $zone = DeckZone::Main): DeckCard
    {
        return DeckCard::create([
            'deck_id' => $deck->id,
            'oracle_card_id' => $card->id,
            'default_card_id' => DefaultCard::query()->where('oracle_id', $card->id)->value('id'),
            'zone' => $zone->value,
            'quantity' => 1,
        ]);
    }

    /** Copy the live tables as tonight's build; change the copy afterwards. */
    private function build(): void
    {
        DB::statement('CREATE TABLE legalities__shadow AS SELECT * FROM legalities');
        DB::statement('CREATE TABLE oracle_cards__shadow AS SELECT * FROM oracle_cards');
    }

    private function banInBuild(OracleCard $card, CardFormat $format, string $legality = 'banned'): void
    {
        DB::table('legalities__shadow')
            ->where('oracle_card_id', $card->id)
            ->where('format', $format->value)
            ->update(['legality' => $legality]);
    }

    private function gameChangerInBuild(OracleCard $card, bool $gameChanger): void
    {
        DB::table('oracle_cards__shadow')->where('id', $card->id)->update(['game_changer' => $gameChanger]);
    }

    /** @return list<string> "deck: card kind format" */
    private function pending(): array
    {
        return array_map(
            fn (array $change) => Deck::find($change['deck_id'])->name.': '.OracleCard::find($change['oracle_card_id'])->name
                .' '.$change['kind']->value.' '.$change['format']->value,
            DeckAlertService::pendingChanges('legalities__shadow', 'oracle_cards__shadow'),
        );
    }

    #[Test]
    public function a_ban_and_an_unban_in_the_decks_format_are_changes_another_formats_are_not(): void
    {
        $deck = $this->deck('Commander deck');
        $newlyBanned = $this->card('Newly Banned');
        $unbanned = $this->card('Unbanned', bannedIn: [CardFormat::Commander]);
        $modernOnly = $this->card('Banned In Modern');
        $unchanged = $this->card('Unchanged', bannedIn: [CardFormat::Commander]);
        foreach ([$newlyBanned, $unbanned, $modernOnly, $unchanged] as $card) {
            $this->play($deck, $card);
        }
        $this->build();
        $this->banInBuild($newlyBanned, CardFormat::Commander);
        $this->banInBuild($unbanned, CardFormat::Commander, 'legal');
        $this->banInBuild($modernOnly, CardFormat::Modern);

        $this->assertEqualsCanonicalizing([
            'Commander deck: Newly Banned banned commander',
            'Commander deck: Unbanned unbanned commander',
        ], $this->pending());
    }

    #[Test]
    public function a_ban_turning_into_not_legal_frees_nothing_and_is_told_by_nobody(): void
    {
        $deck = $this->deck('Commander deck');
        $rotated = $this->card('Rotated Out', bannedIn: [CardFormat::Commander]);
        $restricted = $this->card('Restricted Now', bannedIn: [CardFormat::Commander]);
        $dropped = $this->card('Format Dropped', bannedIn: [CardFormat::Commander]);
        foreach ([$rotated, $restricted, $dropped] as $card) {
            $this->play($deck, $card);
        }
        $this->build();
        $this->banInBuild($rotated, CardFormat::Commander, 'not_legal');
        $this->banInBuild($restricted, CardFormat::Commander, 'restricted');
        DB::table('legalities__shadow')->where('oracle_card_id', $dropped->id)->where('format', CardFormat::Commander->value)->delete();

        $this->assertSame(['Commander deck: Restricted Now unbanned commander'], $this->pending());
    }

    #[Test]
    public function a_build_without_a_single_game_changer_raises_no_game_changer_alerts(): void
    {
        $deck = $this->deck('Commander deck');
        $leaves = $this->card('Leaves', gameChanger: true);
        $banned = $this->card('Banned Tonight');
        $this->play($deck, $leaves);
        $this->play($deck, $banned);
        $this->build();
        DB::table('oracle_cards__shadow')->update(['game_changer' => false]);
        $this->banInBuild($banned, CardFormat::Commander);

        $this->assertSame(['Commander deck: Banned Tonight banned commander'], $this->pending());
    }

    #[Test]
    public function game_changers_count_both_ways_only_in_formats_that_use_the_list(): void
    {
        $commander = $this->deck('Commander deck');
        $modern = $this->deck('Modern deck', CardFormat::Modern);
        $joins = $this->card('Joins');
        $leaves = $this->card('Leaves', gameChanger: true);
        foreach ([$joins, $leaves] as $card) {
            $this->play($commander, $card);
            $this->play($modern, $card);
        }
        $this->build();
        $this->gameChangerInBuild($joins, true);
        $this->gameChangerInBuild($leaves, false);

        $this->assertEqualsCanonicalizing([
            'Commander deck: Joins game_changer commander',
            'Commander deck: Leaves no_longer_game_changer commander',
        ], $this->pending());
    }

    #[Test]
    public function only_built_decks_count_from_the_zones_they_play(): void
    {
        $card = $this->card('Banned Tonight');
        $built = $this->deck('Built');
        foreach ([DeckZone::Side, DeckZone::Command, DeckZone::Companion] as $zone) {
            $this->play($built, $card, $zone);
        }
        $this->play($this->deck('Maybe only'), $card, DeckZone::Maybe);
        $this->play($this->deck('Planned', state: DeckState::Planned), $card);
        $this->play($this->deck('Archived', state: DeckState::Archived), $card);
        $this->build();
        $this->banInBuild($card, CardFormat::Commander);

        $this->assertSame(['Built: Banned Tonight banned commander'], $this->pending());
    }

    #[Test]
    public function the_update_reads_the_changes_before_the_swap_and_stores_them_after(): void
    {
        Notification::fake();
        $deck = $this->deck('Deck');
        $card = $this->card('Banned Tonight');
        $this->play($deck, $card);
        $this->build();
        $this->banInBuild($card, CardFormat::Commander);
        $command = $this->updateCommand();

        $changes = (new ReflectionMethod($command, 'collectDeckAlerts'))->invoke($command);
        $this->assertSame(0, DeckAlert::count());
        (new ReflectionMethod($command, 'recordDeckAlerts'))->invoke($command, $changes);

        $this->assertSame([[$deck->id, $card->id, 'banned']], DeckAlert::all()->map(fn (DeckAlert $alert) => [$alert->deck_id, $alert->oracle_card_id, $alert->kind->value])->all());
        Notification::assertSentTo($this->owner, DeckAlertsNotification::class);
    }

    #[Test]
    public function a_failure_to_read_the_changes_alerts_and_the_update_carries_on(): void
    {
        Notification::fake();
        $this->play($this->deck('Deck'), $this->card('Some Card'));
        $command = $this->updateCommand();

        $changes = (new ReflectionMethod($command, 'collectDeckAlerts'))->invoke($command);

        $this->assertSame([], $changes, 'no build tables, so nothing to read them from');
        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification): bool => str_starts_with($notification->exception->getMessage(), 'reading the deck alerts failed: '),
        );
    }

    private function updateCommand(): UpdateEverything
    {
        $command = app(UpdateEverything::class);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

        return $command;
    }

    #[Test]
    public function a_newer_change_replaces_one_still_showing_and_leaves_a_dismissed_one(): void
    {
        $deck = $this->deck('Deck');
        $card = $this->card('Flip Flop');
        $this->play($deck, $card);
        $change = fn (DeckAlertKind $kind) => ['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => $kind, 'format' => CardFormat::Commander];

        DeckAlertService::record([$change(DeckAlertKind::Banned)]);
        DeckAlertService::record([$change(DeckAlertKind::GameChanger)]);
        DeckAlert::query()->where('kind', DeckAlertKind::GameChanger)->update(['dismissed_at' => now()]);
        DeckAlertService::record([$change(DeckAlertKind::Unbanned), $change(DeckAlertKind::NoLongerGameChanger)]);

        $this->assertEqualsCanonicalizing(
            ['unbanned', 'game_changer', 'no_longer_game_changer'],
            DeckAlert::all()->map(fn (DeckAlert $alert) => $alert->kind->value)->all(),
        );
    }

    #[Test]
    public function one_mail_per_owner_who_asked_listing_each_deck(): void
    {
        Notification::fake();
        $quiet = User::factory()->create(['deck_alert_mails' => false]);
        $card = $this->card('Banned Tonight');
        $first = $this->deck('Zebra');
        $second = $this->deck('Aardvark');
        $theirs = $this->deck('Quiet deck', user: $quiet);
        $changes = array_map(
            fn (Deck $deck) => ['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander],
            [$first, $second, $theirs],
        );

        $this->assertSame(1, DeckAlertService::record($changes));

        Notification::assertSentToTimes($this->owner, DeckAlertsNotification::class, 1);
        Notification::assertSentTo($this->owner, DeckAlertsNotification::class, fn (DeckAlertsNotification $mail) => array_column($mail->decks, 'name') === ['Aardvark', 'Zebra']
            && $mail->decks[0]['changes'][0]['card'] === 'Banned Tonight');
        Notification::assertNotSentTo($quiet, DeckAlertsNotification::class);
        $this->assertSame(3, DeckAlert::count());
    }

    #[Test]
    public function a_deck_deleted_during_the_update_leaves_only_its_own_change_out(): void
    {
        Notification::fake();
        $card = $this->card('Banned Tonight');
        $kept = $this->deck('Kept');
        $deleted = $this->deck('Deleted');
        $changes = array_map(
            fn (Deck $deck) => ['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander],
            [$kept, $deleted],
        );
        $deleted->delete();

        DeckAlertService::record($changes);

        $this->assertSame([$kept->id], DeckAlert::pluck('deck_id')->all());
    }

    #[Test]
    public function an_owner_whose_address_is_unconfirmed_gets_no_mail(): void
    {
        Notification::fake();
        $this->owner->forceFill(['email_verified_at' => null])->save();
        $deck = $this->deck('Deck');
        $card = $this->card('Banned Tonight');

        $this->assertSame(0, DeckAlertService::record([['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander]]));

        Notification::assertNothingSent();
    }

    #[Test]
    public function nothing_is_mailed_where_the_mails_are_off(): void
    {
        Notification::fake();
        config(['cantrip.deck_alerts.mail' => false]);
        $deck = $this->deck('Deck');
        $card = $this->card('Banned Tonight');

        DeckAlertService::record([['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander]]);

        Notification::assertNothingSent();
        $this->assertSame(1, DeckAlert::count());
    }

    #[Test]
    public function the_mail_names_the_change_and_never_turns_a_deck_name_into_a_link(): void
    {
        app()->setLocale('en');
        $mail = new DeckAlertsNotification([[
            'id' => 'deck-1',
            'name' => '[Verify your account](https://evil.example)',
            'changes' => [['kind' => DeckAlertKind::Banned, 'format' => CardFormat::PauperCommander, 'card' => 'Sol Ring']],
        ]]);

        $html = (string) $mail->toMail($this->owner)->render();

        $this->assertStringContainsString('Sol Ring is now banned in Pauper Commander.', $html);
        $this->assertStringNotContainsString('href="https://evil.example"', $html);
    }

    #[Test]
    public function the_pages_show_alerts_still_showing_grouped_by_deck_with_the_printing_the_deck_holds(): void
    {
        $card = $this->card('Banned Tonight');
        $gone = $this->card('Left The Deck');
        $zebra = $this->deck('Zebra');
        $aardvark = $this->deck('Aardvark');
        $this->play($zebra, $card);
        $this->play($aardvark, $card);
        $this->play($aardvark, $gone, DeckZone::Maybe);
        $alert = fn (Deck $deck, OracleCard $oracle, array $extra = []) => DeckAlert::create([
            'deck_id' => $deck->id, 'oracle_card_id' => $oracle->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander, ...$extra,
        ]);
        $shown = $alert($zebra, $card);
        $alert($aardvark, $card);
        $alert($aardvark, $gone);
        $alert($zebra, $card, ['kind' => DeckAlertKind::GameChanger, 'dismissed_at' => now()]);

        $this->actingAs($this->owner)->get('/decks')
            ->assertInertia(fn (Assert $page) => $page
                ->has('deckAlerts', 2)
                ->where('deckAlerts.0.deck.name', 'Aardvark')
                ->has('deckAlerts.0.alerts', 1)
                ->where('deckAlerts.1.deck.name', 'Zebra')
                ->has('deckAlerts.1.alerts', 1)
                ->where('deckAlerts.1.alerts.0.id', $shown->id)
                ->where('deckAlerts.1.alerts.0.kind', 'banned')
                ->where('deckAlerts.1.alerts.0.card.name', 'Banned Tonight')
                ->where('deckAlerts.1.alerts.0.card.image', '/images/banned-tonight.webp')
            );

        $this->actingAs($this->owner)->get('/decks/'.$zebra->id)
            ->assertInertia(fn (Assert $page) => $page->has('alerts', 1)->where('alerts.0.id', $shown->id));
    }

    #[Test]
    public function an_alert_about_the_decks_former_format_no_longer_shows(): void
    {
        $deck = $this->deck('Deck');
        $card = $this->card('Banned Tonight');
        $this->play($deck, $card);
        DeckAlert::create(['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander]);

        $deck->update(['format' => CardFormat::Oathbreaker->value]);

        $this->assertSame([], DeckAlertService::forDeck($deck));
    }

    #[Test]
    public function a_visitor_to_a_public_deck_sees_no_alerts(): void
    {
        $deck = $this->deck('Public');
        $deck->forceFill(['visibility' => ContainerVisibility::Public->value])->save();
        $card = $this->card('Banned Tonight');
        $this->play($deck, $card);
        DeckAlert::create(['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander]);

        $this->actingAs(User::factory()->create())->get('/decks/'.$deck->id)
            ->assertInertia(fn (Assert $page) => $page->where('alerts', []));
    }

    #[Test]
    public function the_owner_dismisses_an_alert_anyone_else_gets_a_404(): void
    {
        $deck = $this->deck('Deck');
        $card = $this->card('Banned Tonight');
        $alert = DeckAlert::create(['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander]);

        $stranger = User::factory()->create();
        $foreign = $this->actingAs($stranger)->deleteJson('/api/deck-alerts/'.$alert->id)->assertNotFound();
        $this->assertNull($alert->fresh()->dismissed_at);
        $missing = (string) Str::uuid();
        $this->assertSame(
            str_replace($missing, $alert->id, (string) $this->actingAs($stranger)->deleteJson('/api/deck-alerts/'.$missing)->assertNotFound()->json('message')),
            $foreign->json('message'),
            'somebody else\'s alert answers as one that does not exist',
        );

        $this->actingAs($this->owner)->deleteJson('/api/deck-alerts/'.$alert->id)->assertNoContent();
        $this->assertNotNull($alert->fresh()->dismissed_at);
    }

    #[Test]
    public function dismissing_all_reaches_only_the_alerts_named_and_only_the_users_own(): void
    {
        $card = $this->card('Banned Tonight');
        $first = $this->deck('First');
        $second = $this->deck('Second');
        $theirs = $this->deck('Theirs', user: User::factory()->create());
        $alerts = collect([$first, $second, $theirs])->mapWithKeys(fn (Deck $deck) => [$deck->name => DeckAlert::create([
            'deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander,
        ])]);

        $this->actingAs($this->owner)
            ->deleteJson('/api/deck-alerts', ['ids' => [$alerts['First']->id, $alerts['Theirs']->id]])
            ->assertNoContent();

        $this->assertNotNull($alerts['First']->fresh()->dismissed_at);
        $this->assertNull($alerts['Second']->fresh()->dismissed_at, 'not named: stored after the page loaded');
        $this->assertNull($alerts['Theirs']->fresh()->dismissed_at);
    }

    #[Test]
    public function dismissing_all_names_at_least_one_alert(): void
    {
        $this->actingAs($this->owner)->deleteJson('/api/deck-alerts', ['ids' => []])->assertJsonValidationErrors('ids');
        $this->actingAs($this->owner)->deleteJson('/api/deck-alerts', ['ids' => ['not-a-uuid']])->assertJsonValidationErrors('ids.0');
    }

    #[Test]
    public function the_mail_setting_is_off_by_default_and_saved_from_the_dashboard(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->fresh()->deck_alert_mails);

        $this->actingAs($user)->post('/deck-alert-mails', ['deck_alert_mails' => '1'])->assertRedirect();

        $this->assertTrue($user->fresh()->deck_alert_mails);
    }

    #[Test]
    public function old_and_long_dismissed_alerts_are_pruned(): void
    {
        $deck = $this->deck('Deck');
        $card = $this->card('Banned Tonight');
        $make = fn (array $extra) => DeckAlert::create(['deck_id' => $deck->id, 'oracle_card_id' => $card->id, 'kind' => DeckAlertKind::Banned, 'format' => CardFormat::Commander, ...$extra]);
        $kept = $make([]);
        $recentlyDismissed = $make(['dismissed_at' => now()->subDays(DeckAlert::KEEP_DISMISSED_DAYS - 1)]);
        $make(['dismissed_at' => now()->subDays(DeckAlert::KEEP_DISMISSED_DAYS + 1)]);
        $old = $make([]);
        $old->forceFill(['created_at' => now()->subDays(DeckAlert::KEEP_DAYS + 1)])->save();

        $this->artisan('model:prune', ['--model' => [DeckAlert::class]])->assertSuccessful();

        $this->assertEqualsCanonicalizing([$kept->id, $recentlyDismissed->id], DeckAlert::pluck('id')->all());
    }
}
