<?php

namespace App\Http\Requests\Collection;

use App\Models\Set;
use App\Services\SetCompletionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A set's completion page and its list of missing cards. A digital set or
 * memorabilia has no completion: 404, as for a set that does not exist.
 */
class ShowSetCompletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $set = $this->route('set');

        return $set instanceof Set && SetCompletionService::isListed($set);
    }

    protected function failedAuthorization(): never
    {
        abort(404);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'view' => ['sometimes', Rule::in(['set', 'master'])],
        ];
    }
}
