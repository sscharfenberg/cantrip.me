<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The dashboard setting that mails the deck alerts (`POST /deck-alert-mails`).
 */
class UpdateDeckAlertMailsRequest extends FormRequest
{
    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'deck_alert_mails' => ['required', 'boolean'],
        ];
    }
}
