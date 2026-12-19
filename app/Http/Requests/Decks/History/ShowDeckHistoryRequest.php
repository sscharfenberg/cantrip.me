<?php

namespace App\Http\Requests\Decks\History;

use App\Models\Deck;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page of a deck's history (`GET /api/decks/{deck}/history?before=<entry id>`): the owner's
 * alone. Anyone else gets the 404 a deck they cannot see answers too, even on a public deck.
 */
class ShowDeckHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $deck = $this->route('deck');

        return $deck instanceof Deck && $this->user() !== null && $deck->user_id === $this->user()->id;
    }

    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'before' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
