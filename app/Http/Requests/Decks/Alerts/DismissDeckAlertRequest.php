<?php

namespace App\Http\Requests\Decks\Alerts;

use App\Models\DeckAlert;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Dismissing one deck alert (`DELETE /api/deck-alerts/{deckAlert}`): only the deck's owner, and
 * 404 for anyone else — the same answer as for an alert that never existed (CLAUDE.md → private
 * resources answer 404).
 */
class DismissDeckAlertRequest extends FormRequest
{
    public function authorize(): bool
    {
        $alert = $this->route('deckAlert');

        return $alert instanceof DeckAlert
            && $this->user() !== null
            && $alert->deck()->where('user_id', $this->user()->id)->exists();
    }

    /** The answer an alert that does not exist gets, word for word. */
    protected function failedAuthorization(): never
    {
        $alert = $this->route('deckAlert');

        throw (new ModelNotFoundException)->setModel(DeckAlert::class, [$alert instanceof DeckAlert ? $alert->id : '']);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [];
    }
}
