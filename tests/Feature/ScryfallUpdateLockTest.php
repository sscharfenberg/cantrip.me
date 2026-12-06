<?php

namespace Tests\Feature;

use App\Console\Commands\Scryfall\UpdateEverything;
use App\Notifications\ScryfallUpdateFailedNotification;
use App\Services\Scryfall\ScryfallFailureAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A `scryfall:update` started while another one runs — by hand next to the
 * scheduled run, or the other way round — stops before it touches anything,
 * and says so. It does not count as the run's own alert: the run still going
 * must be able to die and be alerted about by the schedule.
 */
class ScryfallUpdateLockTest extends TestCase
{
    #[Test]
    public function a_second_run_stops_and_alerts(): void
    {
        Notification::fake();
        $running = Cache::lock('scryfall:update', 60);
        $this->assertTrue($running->get());

        $this->artisan('scryfall:update')
            ->expectsOutputToContain('another scryfall:update is still running')
            ->assertExitCode(UpdateEverything::ALREADY_RUNNING);

        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn (ScryfallUpdateFailedNotification $notification): bool => $notification->commandName === 'scryfall:update'
                && str_contains($notification->exception->getMessage(), 'another scryfall:update is still running'),
        );
        $this->assertFalse(Cache::has(ScryfallFailureAlert::SENT_MARKER));
        $running->release();
    }
}
