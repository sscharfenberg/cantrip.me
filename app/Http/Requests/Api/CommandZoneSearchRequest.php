<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the command-zone card searches (commander, oathbreaker).
 *
 * Public endpoints — Scryfall card data is not sensitive. The search
 * parameters themselves are read leniently by the controller (an unknown
 * format or type yields an empty result); here they only have to be single
 * strings, and `exclude` and `partner_of` uuids, because they reach queries
 * against a uuid column, and Postgres rejects a malformed uuid with an error
 * (a 500) rather than an empty result.
 */
class CommandZoneSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'exclude' => ['nullable', 'uuid'],
            'partner_of' => ['nullable', 'uuid'],
            'format' => ['nullable', 'string', 'max:32'],
            'type' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:255'],
            'ci' => ['nullable', 'string', 'max:16'],
            'partner_type' => ['nullable', 'string', 'max:100'],
        ];
    }
}
