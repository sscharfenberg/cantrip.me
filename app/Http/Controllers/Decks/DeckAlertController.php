<?php

namespace App\Http\Controllers\Decks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Decks\Alerts\DismissDeckAlertRequest;
use App\Http\Requests\Decks\Alerts\DismissDeckAlertsRequest;
use App\Models\DeckAlert;
use Illuminate\Http\Response;

/**
 * Dismissing deck alerts (DeckAlertService) — on the decks page or the deck page, one flag for
 * both. JSON with 204: the pages drop the alerts themselves.
 */
class DeckAlertController extends Controller
{
    /**
     * Dismiss one alert.
     */
    public function destroy(DismissDeckAlertRequest $request, DeckAlert $deckAlert): Response
    {
        if ($deckAlert->dismissed_at === null) {
            $deckAlert->forceFill(['dismissed_at' => now()])->save();
        }

        return response()->noContent();
    }

    /**
     * Dismiss the alerts named, of the user's own decks.
     */
    public function destroyAll(DismissDeckAlertsRequest $request): Response
    {
        DeckAlert::query()
            ->whereIn('id', $request->validated('ids'))
            ->whereNull('dismissed_at')
            ->whereHas('deck', fn ($decks) => $decks->where('user_id', $request->user()->id))
            ->update(['dismissed_at' => now()]);

        return response()->noContent();
    }
}
