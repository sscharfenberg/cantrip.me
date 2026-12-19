<?php

namespace App\Notifications;

use App\Enums\CardFormat;
use App\Enums\DeckAlertKind;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail a night's deck alerts set off for an owner who turned it on (DeckAlertService): every
 * deck of theirs the Scryfall update touched, each change on a line of its own — a ban in the
 * deck's format, a card that joined or left the Game Changer list, either way.
 *
 * Takes plain data, not models: the mail tells what the run found, whatever becomes of the
 * alerts afterwards.
 */
class DeckAlertsNotification extends Notification
{
    /**
     * @param  list<array{id: string, name: string, changes: list<array{kind: DeckAlertKind, format: CardFormat, card: string}>}>  $decks
     */
    public function __construct(public readonly array $decks) {}

    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    /**
     * The decks in name order, each with its changes, then how to stop these mails.
     *
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('email.deck_alerts.subject'))
            ->greeting(__('email.greeting'))
            ->line(__('email.deck_alerts.intro'));

        foreach ($this->decks as $deck) {
            $mail->line(__('email.deck_alerts.deck', ['deck' => $deck['name']]));
            foreach ($deck['changes'] as $change) {
                $mail->line('– '.__('email.deck_alerts.kinds.'.$change['kind']->value, [
                    'card' => $change['card'],
                    'format' => $change['format']->label(),
                ]));
            }
        }

        return $mail
            ->action(__('email.deck_alerts.action'), route('decks'))
            ->line(__('email.deck_alerts.opt_out'))
            ->salutation(__('email.regards')."\n".__('email.team'));
    }
}
