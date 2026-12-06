<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Sent to the address an account had before its email address changed: the
 * address is where password resets go, so its owner learns of a change they
 * did not make while they can still act on it. The new address is masked
 * ({@see mask}) — the mail must not hand it to whoever reads the old inbox.
 */
class EmailChangedNotification extends Notification
{
    public function __construct(public string $name, public string $newEmail) {}

    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('email.email_changed.subject'))
            ->greeting(__('email.greeting'))
            ->line(__('email.email_changed.line1', ['name' => $this->name, 'email' => self::mask($this->newEmail)]))
            ->line(__('email.email_changed.line2'))
            ->line(__('email.email_changed.line3', ['contact' => config('app.contact')]))
            ->salutation(__('email.regards')."\n".__('email.team'));
    }

    /**
     * The address with its local part starred out but for the first character.
     *
     * `sven@example.org` → `s***@example.org`.
     */
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }

        return Str::substr($email, 0, 1).'***'.substr($email, $at);
    }
}
