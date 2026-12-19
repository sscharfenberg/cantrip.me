<?php

namespace App\Http\Requests\Decks\Alerts;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Dismissing the alerts a page shows (`DELETE /api/deck-alerts`), named by id, so one stored
 * after the page loaded stays. Nothing to authorize: the dismissal only ever reaches alerts of the
 * caller's own decks, so an id of somebody else's dismisses nothing.
 */
class DismissDeckAlertsRequest extends FormRequest
{
    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'uuid'],
        ];
    }

    /**
     * `ids` names the container QR sheet's field too, so these name their own.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'ids' => __('decks.deck_alerts.attributes.ids'),
            'ids.*' => __('decks.deck_alerts.attributes.id'),
        ];
    }
}
