<?php

namespace App\Http\Requests\Decks;

use App\Models\Deck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Authorises and validates the bracket picker in the deck header: the owner
 * sets the deck's Commander Bracket (1 to 5) or clears it with null.
 *
 * Only a format that uses the Game Changer list has brackets, as on the edit
 * form ({@see DeckCreationRules}). Clearing is allowed in any format, so a
 * bracket left behind by a format change can still be removed.
 */
class SetDeckBracketRequest extends FormRequest
{
    public function authorize(): bool
    {
        $deck = $this->route('deck');

        return $deck instanceof Deck && $deck->user_id === $this->user()?->id;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'bracket' => ['present', 'nullable', 'integer', 'between:1,5'],
        ];
    }

    /**
     * Refuse a bracket for a deck whose format has none.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $deck = $this->route('deck');
            if (! $deck instanceof Deck || $this->input('bracket') === null) {
                return;
            }

            if (! $deck->format->rules()->usesGameChangerList()) {
                $validator->errors()->add('bracket', __('decks.bracket.errors.no_brackets'));
            }
        });
    }
}
