<?php

namespace App\Http\Requests\Decks;

use App\Services\DeckSites\DeckAddress;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A public deck's address on a deck-building site, loaded by the deck
 * import in place of a file. Whether the address names a deck the import
 * reads is {@see DeckAddress::recognise()}'s check.
 */
class LoadDeckAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'address' => ['required', 'string', 'max:2048'],
        ];
    }
}
