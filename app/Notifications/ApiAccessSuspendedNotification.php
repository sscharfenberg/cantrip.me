<?php

namespace App\Notifications;

use App\Http\Middleware\ThrottlePublicApi;
use App\Services\PublicApi\ApiViolations;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail an account's API suspension sets off (ApiViolations): why, what the limits are, and
 * whom to ask to lift it — only `php artisan api:unsuspend` does.
 */
class ApiAccessSuspendedNotification extends Notification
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
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('email.api_suspended.subject'))
            ->greeting(__('email.greeting'))
            ->line(__('email.api_suspended.line1', ['days' => ApiViolations::SUSPEND_AFTER_DAYS]))
            ->line(__('email.api_suspended.line2', ['per_minute' => ThrottlePublicApi::PER_MINUTE, 'per_day' => ThrottlePublicApi::PER_DAY]))
            ->line(__('email.api_suspended.line3', ['contact' => (string) config('app.contact')]))
            ->action(__('email.api_suspended.action'), route('help.api'))
            ->salutation(__('email.regards')."\n".__('email.team'));
    }
}
