<?php

namespace App\Http\Requests\User\Passkeys;

use App\Http\Requests\User\Passkeys\Concerns\AuthorizesPasskeyOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Renaming a passkey (`PATCH /user/passkeys/{passkey}`).
 *
 * A passkey is named after the password manager that holds it when its AAGUID says which one,
 * and "Passkey" when it does not — so a rename is how a user tells two of the second kind apart,
 * or calls a hardware key by its colour.
 *
 * No uniqueness rule: two passkeys in two different "1Password" vaults are legitimately two rows
 * with one name, and refusing the second would make the user invent a difference.
 */
class RenamePasskeyRequest extends FormRequest
{
    use AuthorizesPasskeyOwnership;

    /**
     * The one field — 60 long, the column's width, which is what fits in a dashboard row.
     *
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
        ];
    }

    /**
     * Its own messages: `name` is the username's field everywhere else, and the shared custom
     * messages would ask for the username.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => __('auth.passkey_name_required'),
            'name.string' => __('auth.passkey_name_required'),
            'name.max' => __('auth.passkey_name_max'),
        ];
    }

    /**
     * Trim before the rules measure it, so "   " is refused as empty and `max` counts what is
     * stored. A non-string is left alone for the `string` rule to refuse.
     */
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }
    }
}
