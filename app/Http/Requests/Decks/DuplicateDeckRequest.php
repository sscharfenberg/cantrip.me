<?php

namespace App\Http\Requests\Decks;

use App\Enums\ContainerVisibility;
use App\Models\Deck;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Authorises copying a deck: the owner may copy their own deck, any signed-in
 * user a public one. Sibling of {@see ExportDeckRequest}, whose visibility
 * rule it shares, and like it answers 404 rather than 403 so a private deck's
 * existence is not confirmed.
 */
class DuplicateDeckRequest extends FormRequest
{
    public function authorize(): bool
    {
        $deck = $this->route('deck');
        if (! $deck instanceof Deck) {
            return false;
        }

        return $deck->visibility === ContainerVisibility::Public
            || $deck->user_id === $this->user()?->id;
    }

    protected function failedAuthorization(): never
    {
        abort(404);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [];
    }
}
