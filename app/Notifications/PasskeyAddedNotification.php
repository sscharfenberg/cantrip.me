<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail every new passkey sets off — the account holder's one chance to notice a passkey they
 * did not add.
 *
 * Why a mail at all: a passkey is a way in that outlives the password. Changing the password ends
 * the other sessions and rotates remember-me (UpdateUserPassword), but it leaves every passkey in
 * place — they are a separate way in, and a user changing a password for any other reason must
 * not lose them. So somebody who once knew the password could plant a passkey and keep it through
 * the change that was meant to lock them out, and a passkey sign-in asks for no two-factor code
 * either. The defence is that nobody can add one silently: the mail names it, says what to do if
 * it was not the user, and links to the list it can be removed from.
 *
 * Takes the passkey's name rather than the model: the mail says what the row is called on the
 * dashboard, and needs nothing else of it.
 */
class PasskeyAddedNotification extends Notification
{
    /** The name the new passkey carries on the dashboard. */
    public function __construct(public readonly string $passkeyName) {}

    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    /**
     * What was added, that nothing is needed if it was the user, and what to do if it was not.
     *
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('email.passkey_added.subject'))
            ->greeting(__('email.greeting'))
            ->line(__('email.passkey_added.line1', ['name' => $this->passkeyName]))
            ->line(__('email.passkey_added.line2'))
            ->line(__('email.passkey_added.line3'))
            ->action(__('email.passkey_added.action'), route('dashboard').'#passkeysSection')
            ->salutation(__('email.regards')."\n".__('email.team'));
    }
}
