<?php

namespace App\Http\Requests\User\Passkeys;

use App\Http\Requests\User\Passkeys\Concerns\AuthorizesPasskeyOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Removing a passkey (`DELETE /user/passkeys/{passkey}`).
 *
 * Ownership only, answering 404 for anyone else's. Nothing is validated: the row named in the URL
 * is the whole request, and the fresh password confirmation in front of it is the route's
 * `password.confirm` middleware, not a field here.
 */
class DestroyPasskeyRequest extends FormRequest
{
    use AuthorizesPasskeyOwnership;

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [];
    }
}
