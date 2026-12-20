<?php

namespace App\Http\Requests\User\ApiTokens;

use App\Models\User;
use App\Services\PublicApi\ApiTokens;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Making an API token (`POST /user/api-tokens`), behind `password.confirm`.
 *
 * A name to tell the token apart — which server holds it — without the control and invisible
 * characters a user's name may not hold either, and room for it: at most
 * {@see ApiTokens::MAX_PER_USER} per account. An account whose API access is suspended makes
 * none: every request with it would answer 403.
 */
class StoreApiTokenRequest extends FormRequest
{
    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', 'not_regex:'.User::NAME_INVISIBLE_CHARACTERS],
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
            'name.required' => __('auth.api_token_name_required'),
            'name.string' => __('auth.api_token_name_required'),
            'name.max' => __('auth.api_token_name_max'),
            'name.not_regex' => __('auth.api_token_name_invisible'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $user = $this->user();
                if ($user === null) {
                    return;
                }
                if ($user->api_suspended_at !== null) {
                    $validator->errors()->add('name', __('auth.api_token_suspended'));
                } elseif ($user->apiTokens()->count() >= ApiTokens::MAX_PER_USER) {
                    $validator->errors()->add('name', __('auth.api_token_limit', ['max' => ApiTokens::MAX_PER_USER]));
                }
            },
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
