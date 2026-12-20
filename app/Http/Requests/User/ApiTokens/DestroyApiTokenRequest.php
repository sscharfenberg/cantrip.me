<?php

namespace App\Http\Requests\User\ApiTokens;

use App\Models\ApiToken;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deleting an API token (`DELETE /user/api-tokens/{apiToken}`): the user's own only, answering
 * 404 for anyone else's (CLAUDE.md → private resources answer 404). No password confirmation —
 * deleting a token only takes access away.
 */
class DestroyApiTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        $token = $this->route('apiToken');

        return $token instanceof ApiToken && $token->user_id === $this->user()?->id;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }
}
