<?php

namespace Tests\Feature;

use App\Console\Commands\Scryfall\UpdateEverything;
use App\Notifications\ScryfallUpdateFailedNotification;
use App\Services\Scryfall\ScryfallRunStats;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * `scryfall:update` alerts when more image downloads failed than CDN
 * hiccups explain: more than 50, and more than 1% of the downloads it
 * attempted. Fewer stay in the summary.
 */
class ScryfallFailedDownloadsAlertTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        ScryfallRunStats::reset();
    }

    #[Test]
    public function fifty_failures_stay_quiet(): void
    {
        ScryfallRunStats::$cardImagesFailed = 30;
        ScryfallRunStats::$artCropsFailed = 15;
        ScryfallRunStats::$svgDownloadsFailed = 5;
        ScryfallRunStats::$cardImagesDownloaded = 100;

        $this->check();

        Notification::assertNothingSent();
    }

    #[Test]
    public function more_than_fifty_failures_alert_and_name_where_they_failed(): void
    {
        ScryfallRunStats::$cardImagesFailed = 30;
        ScryfallRunStats::$artCropsFailed = 15;
        ScryfallRunStats::$svgDownloadsFailed = 6;
        ScryfallRunStats::$cardImagesDownloaded = 1000;
        ScryfallRunStats::$artCropsDownloaded = 900;
        ScryfallRunStats::$svgDownloaded = 49;
        ScryfallRunStats::$cardImagesSkipped = 100000;
        ScryfallRunStats::$artCropsSkipped = 100000;

        $this->check();

        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification): bool => $notification->commandName === 'scryfall:images'
                && $notification->exception->getMessage() === '51 of 2.000 attempted downloads failed (card faces 30, art crops 15, set icons and symbols 6); new cards show no image until a later run downloads theirs. Details in the scryfall log.',
        );
    }

    #[Test]
    public function in_a_large_run_up_to_one_percent_of_the_attempts_stay_quiet(): void
    {
        ScryfallRunStats::$cardImagesFailed = 100;
        ScryfallRunStats::$artCropsFailed = 50;
        ScryfallRunStats::$cardImagesDownloaded = 14850;

        $this->check();

        Notification::assertNothingSent();
    }

    #[Test]
    public function in_a_large_run_more_than_one_percent_alert(): void
    {
        ScryfallRunStats::$cardImagesFailed = 100;
        ScryfallRunStats::$artCropsFailed = 51;
        ScryfallRunStats::$cardImagesDownloaded = 14849;

        $this->check();

        Notification::assertSentOnDemand(ScryfallUpdateFailedNotification::class);
    }

    private function check(): void
    {
        $command = new UpdateEverything;
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

        (new ReflectionMethod($command, 'alertAboutFailedDownloads'))->invoke($command);
    }
}
