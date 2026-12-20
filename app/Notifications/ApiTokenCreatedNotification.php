<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail every new API token sets off. A token reads the account's statistics without the
 * password or a second factor, and outlives a password change, so — like a new passkey — nobody
 * may make one silently: the mail names it and says what to do if it was not the account holder.
 */
class ApiTokenCreatedNotification extends Notification
{
    /** The name the new token carries on the dashboard. */
    public function __construct(public readonly string $tokenName) {}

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
            ->subject(__('email.api_token_created.subject'))
            ->greeting(__('email.greeting'))
            ->line(__('email.api_token_created.line1', ['name' => $this->tokenName]))
            ->line(__('email.api_token_created.line2'))
            ->line(__('email.api_token_created.line3'))
            ->action(__('email.api_token_created.action'), route('dashboard').'#apiTokensSection')
            ->salutation(__('email.regards')."\n".__('email.team'));
    }
}
