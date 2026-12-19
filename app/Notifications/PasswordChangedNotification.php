<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail a changed password sets off — on the dashboard (UpdateUserPassword) and through a reset
 * link (NewPasswordController).
 *
 * Somebody who has taken over an account changes its password first, to lock its owner out; the
 * owner's one chance to notice is a mail to an address the thief cannot read. So it says what
 * happened, that every other device was signed out, and what to do if it was not the user: the
 * "forgot password" page, which needs nothing but the mailbox this arrives in.
 */
class PasswordChangedNotification extends Notification
{
    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    /**
     * What changed, that nothing is needed if it was the user, and what to do if it was not.
     *
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('email.password_changed.subject'))
            ->greeting(__('email.greeting'))
            ->line(__('email.password_changed.line1'))
            ->line(__('email.password_changed.line2'))
            ->line(__('email.password_changed.line3'))
            ->action(__('email.password_changed.action'), route('forgot'))
            ->salutation(__('email.regards')."\n".__('email.team'));
    }
}
