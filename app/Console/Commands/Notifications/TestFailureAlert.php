<?php

namespace App\Console\Commands\Notifications;

use App\Notifications\ScryfallUpdateFailedNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

class TestFailureAlert extends Command
{
    /**
     * @var string
     */
    protected $signature = 'notifications:test-failure-alert
        {--command=scryfall:oracle : The fake failing command name to embed in the alert}';

    /**
     * @var string
     */
    protected $description = 'Mail a fake ScryfallUpdateFailedNotification to verify the alert wiring in isolation.';

    public function handle(): int
    {
        $contact = (string) config('app.contact');
        $commandName = (string) $this->option('command');

        if ($contact === '') {
            $this->error('config(app.contact) is empty — set APP_CONTACT in .env.');

            return self::FAILURE;
        }

        Notification::route('mail', $contact)->notify(new ScryfallUpdateFailedNotification(
            $commandName,
            new RuntimeException(
                "Synthetic test failure dispatched by 'notifications:test-failure-alert' — no real failure occurred."
            ),
        ));

        $this->info('Test failure alert sent.');
        $this->line("  mail to:    {$contact}");
        $this->line("  command:    {$commandName}");
        $this->newLine();
        $this->line('Check the inbox. If nothing arrives, check the Laravel log for mail errors.');

        return self::SUCCESS;
    }
}
