<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\UpdateDeckAlertMailsRequest;
use Illuminate\Http\RedirectResponse;

class DeckAlertMailsController extends Controller
{
    /**
     * Turn the deck alert mails on or off (DeckAlertService). Off by default; the alerts show on
     * the decks page and the deck page either way.
     */
    public function update(UpdateDeckAlertMailsRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->deck_alert_mails = (bool) $request->validated('deck_alert_mails');
        $user->save();

        $request->session()->flash('message', __('decks.deck_alerts.flash.saved'));
        $request->session()->flash('type', 'success');

        return back();
    }
}
