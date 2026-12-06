<?php

namespace App\Http\Requests\Decks;

use App\Models\Container;
use App\Models\Deck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Authorises the "Add all cards to collection" action — owner-only, and
 * only while the collection integration's master switch is on: the action
 * claims the stacks it mints and switches the deck to explicit tracking
 * itself, so the deck's own mode is no gate. The payload carries an
 * optional container_id (must belong to the user) and a boolean flag for
 * the optional planned→built transition.
 */
class AddAllToCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $deck = $this->route('deck');

        return $deck instanceof Deck
            && $deck->user_id === $this->user()?->id
            && $this->user()->collection_integration_enabled;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'container_id' => [
                'nullable',
                'uuid',
                Rule::exists(Container::class, 'id')
                    ->where('user_id', $this->user()?->id),
            ],
            'set_built' => ['nullable', 'boolean'],
        ];
    }
}
