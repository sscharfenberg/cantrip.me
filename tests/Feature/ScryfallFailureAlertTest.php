<?php

namespace Tests\Feature;

use App\Notifications\ScryfallUpdateFailedNotification;
use App\Services\Scryfall\ScryfallFailureAlert;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Coverage for {@see ScryfallFailureAlert}: that the alert goes to
 * APP_CONTACT by mail, that a broken mail server cannot mask the failure
 * being reported, and that a scheduled run that failed the ordinary way
 * is reported once, not twice.
 *
 * No database: the cache is the array store under test.
 */
class ScryfallFailureAlertTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Log::shouldReceive('channel')->with('scryfall')->andReturnSelf();
    }

    #[Test]
    public function a_mail_server_that_is_down_does_not_mask_the_failure(): void
    {
        app(ChannelManager::class)->extend('mail', fn () => new class
        {
            public function send(): void
            {
                throw new RuntimeException('mail server down');
            }
        });
        Log::shouldReceive('error')->once()->with(
            'Failed to send the scryfall failure alert.',
            Mockery::on(fn (array $context): bool => $context['message'] === 'mail server down'),
        );

        (new ScryfallFailureAlert)->send('scryfall:rulings', new RuntimeException('boom'));
    }

    #[Test]
    public function the_alert_goes_out_by_mail_to_the_contact_address(): void
    {
        config(['app.contact' => 'alerts@cantrip.test']);
        Notification::fake();

        (new ScryfallFailureAlert)->send('scryfall:rulings', new RuntimeException('boom'));

        Notification::assertSentOnDemandTimes(ScryfallUpdateFailedNotification::class, 1);
        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification, array $channels, AnonymousNotifiable $notifiable): bool => $channels === ['mail']
                && $notifiable->routes['mail'] === 'alerts@cantrip.test'
                && $notification->commandName === 'scryfall:rulings',
        );
    }

    /**
     * Staging and production share a server and staging runs APP_ENV=local,
     * so neither the hostname nor the environment says where an alert
     * came from — the site does.
     */
    #[Test]
    public function the_alert_names_the_site_it_comes_from(): void
    {
        config(['app.url' => 'https://cantrip.local']);
        $notification = new ScryfallUpdateFailedNotification('scryfall:rulings', new RuntimeException('boom'));
        $notifiable = new AnonymousNotifiable;

        $mail = $notification->toMail($notifiable);

        $this->assertStringStartsWith('[cantrip.local] ', $mail->subject);
        $this->assertStringContainsString('cantrip.local', $mail->introLines[0]);
    }

    #[Test]
    public function a_run_that_already_alerted_is_not_reported_again(): void
    {
        Notification::fake();
        $alert = new ScryfallFailureAlert;

        $alert->send('scryfall:rulings', new RuntimeException('boom'));
        $alert->sendUnlessAlreadySent();

        Notification::assertSentOnDemandTimes(ScryfallUpdateFailedNotification::class, 1);
    }

    #[Test]
    public function a_warning_does_not_count_as_the_run_having_alerted(): void
    {
        Notification::fake();
        $alert = new ScryfallFailureAlert;

        $alert->warn('scryfall:oracle-tags', 'kept the previous run\'s values for mld.');
        $alert->sendUnlessAlreadySent();

        Notification::assertSentOnDemandTimes(ScryfallUpdateFailedNotification::class, 2);
        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification): bool => $notification->commandName === 'scryfall:update',
        );
    }

    #[Test]
    public function a_run_that_died_without_alerting_is_reported(): void
    {
        Notification::fake();
        $alert = new ScryfallFailureAlert;
        $alert->send('scryfall:rulings', new RuntimeException('last night'));

        $alert->forgetSent();
        $alert->sendUnlessAlreadySent();

        Notification::assertSentOnDemandTimes(ScryfallUpdateFailedNotification::class, 2);
        Notification::assertSentOnDemand(
            ScryfallUpdateFailedNotification::class,
            fn ($notification): bool => $notification->commandName === 'scryfall:update'
                && str_contains($notification->exception->getMessage(), 'without reporting a failure of its own'),
        );
    }
}
