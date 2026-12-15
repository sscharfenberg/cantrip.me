<?php

namespace Tests\Feature;

use App\Console\Commands\Scryfall\UpdateEverything;
use App\Models\OracleCard;
use App\Notifications\ScryfallUpdateFailedNotification;
use App\Services\Scryfall\GameChangerListCheck;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * The hand-kept Permanent Fast Mana list ({@see OracleCard::PERMANENT_FAST_MANA})
 * against the Game Changers Scryfall marks: `scryfall:update` warns when a
 * listed card is no Game Changer any more and when a new one appears.
 * Plain reads, so it runs on SQLite against a throwaway live/build pair.
 */
class GameChangerListCheckTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE = '_gc_live';

    private const BUILD = '_gc_build';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([self::LIVE, self::BUILD] as $table) {
            Schema::create($table, function ($table): void {
                $table->id();
                $table->string('name');
                $table->boolean('game_changer');
            });
        }
    }

    #[Test]
    public function a_list_in_step_with_both_tables_raises_nothing(): void
    {
        $this->gameChangers(self::LIVE, [...OracleCard::PERMANENT_FAST_MANA, 'Rhystic Study']);
        $this->gameChangers(self::BUILD, [...OracleCard::PERMANENT_FAST_MANA, 'Rhystic Study']);
        $this->insert(self::BUILD, 'Sol Ring', false);

        $this->assertSame([], (new GameChangerListCheck)->problems(self::BUILD, self::LIVE));
    }

    #[Test]
    public function it_names_a_listed_card_the_build_no_longer_marks(): void
    {
        $kept = array_values(array_diff(OracleCard::PERMANENT_FAST_MANA, ['Mox Amber']));
        $this->gameChangers(self::LIVE, OracleCard::PERMANENT_FAST_MANA);
        $this->gameChangers(self::BUILD, $kept);
        $this->insert(self::BUILD, 'Mox Amber', false);

        $this->assertSame(
            ['On the Permanent Fast Mana list, but not marked as a Game Changer by Scryfall: Mox Amber. If Wizards took them off the Game Changer list, remove them from OracleCard::PERMANENT_FAST_MANA.'],
            (new GameChangerListCheck)->problems(self::BUILD, self::LIVE),
        );
    }

    #[Test]
    public function it_names_a_game_changer_the_live_data_did_not_have(): void
    {
        $this->gameChangers(self::LIVE, [...OracleCard::PERMANENT_FAST_MANA, 'Rhystic Study']);
        $this->gameChangers(self::BUILD, [...OracleCard::PERMANENT_FAST_MANA, 'Rhystic Study', 'Jeweled Lotus', 'Dockside Extortionist']);

        $this->assertSame(
            ['New Game Changers since the last run: Dockside Extortionist, Jeweled Lotus. If Wizards files any of them under Permanent Fast Mana, add them to OracleCard::PERMANENT_FAST_MANA.'],
            (new GameChangerListCheck)->problems(self::BUILD, self::LIVE),
        );
    }

    #[Test]
    public function on_a_fresh_install_no_game_changer_counts_as_new(): void
    {
        $this->gameChangers(self::BUILD, [...OracleCard::PERMANENT_FAST_MANA, 'Rhystic Study']);

        $this->assertSame([], (new GameChangerListCheck)->problems(self::BUILD, self::LIVE));
    }

    #[Test]
    public function the_update_alerts_each_problem_after_the_oracle_step(): void
    {
        Notification::fake();
        Schema::create('oracle_cards__shadow', function ($table): void {
            $table->uuid('id');
            $table->string('name');
            $table->boolean('game_changer');
        });
        DB::table('oracle_cards__shadow')->insert(['id' => 'a', 'name' => 'Rhystic Study', 'game_changer' => true]);

        $this->warnAboutGameChangerList();

        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification): bool => $notification->commandName === 'scryfall:oracle'
                && str_starts_with($notification->exception->getMessage(), 'On the Permanent Fast Mana list, but not marked as a Game Changer by Scryfall: Ancient Tomb, Chrome Mox, '),
        );
    }

    #[Test]
    public function a_failing_check_alerts_and_does_not_stop_the_update(): void
    {
        Notification::fake();

        $this->warnAboutGameChangerList();

        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification): bool => str_starts_with($notification->exception->getMessage(), 'checking the Permanent Fast Mana list failed: '),
        );
    }

    private function warnAboutGameChangerList(): void
    {
        $command = new UpdateEverything;
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

        (new ReflectionMethod($command, 'warnAboutGameChangerList'))->invoke($command);
    }

    /**
     * @param  list<string>  $names
     */
    private function gameChangers(string $table, array $names): void
    {
        foreach ($names as $name) {
            $this->insert($table, $name, true);
        }
    }

    private function insert(string $table, string $name, bool $gameChanger): void
    {
        DB::table($table)->insert(['name' => $name, 'game_changer' => $gameChanger]);
    }
}
