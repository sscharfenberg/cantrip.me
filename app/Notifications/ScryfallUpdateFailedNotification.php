<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

class ScryfallUpdateFailedNotification extends Notification
{
    public function __construct(
        public string $commandName,
        public Throwable $exception,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        $host = gethostname() ?: 'unknown host';
        $time = now()->toDateTimeString();

        return (new MailMessage)
            ->subject(__('email.scryfall_failure.subject', ['site' => $this->site(), 'command' => $this->commandName]))
            ->greeting(__('email.greeting'))
            ->line(__('email.scryfall_failure.intro', ['site' => $this->site(), 'host' => $host]))
            ->line(__('email.scryfall_failure.command_label').' `'.$this->commandName.'`')
            ->line(__('email.scryfall_failure.exception_label').' `'.$this->exception::class.'`')
            ->line(__('email.scryfall_failure.message_label').' '.$this->exception->getMessage())
            ->line(__('email.scryfall_failure.location_label').' '.$this->exception->getFile().':'.$this->exception->getLine())
            ->line(__('email.scryfall_failure.time_label').' '.$time)
            ->line(__('email.scryfall_failure.closing'))
            ->salutation(__('email.regards')."\n".__('email.team'));
    }

    /**
     * The site the alert comes from — `cantrip.local` or `cantrip.me`,
     * from APP_URL. Staging and production run on the same server, so the
     * hostname cannot tell them apart, and staging runs with APP_ENV=local.
     */
    private function site(): string
    {
        $url = (string) config('app.url');

        return parse_url($url, PHP_URL_HOST) ?: $url;
    }
}
