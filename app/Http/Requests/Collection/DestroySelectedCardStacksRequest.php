<?php

namespace App\Http\Requests\Collection;

use App\Models\CardStack;
use App\Traits\ReturnsToPage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * Authorises the bulk delete endpoint: every requested card-stack ID
 * must belong to the current user.
 *
 * The "ID does not exist" case is intentionally left for the service's
 * 404 check ({@see CardStackService::deleteSelected}) — that's an
 * existence concern, not an authorisation one.
 *
 * Postgres rejects a malformed uuid with an error rather than an empty
 * result, so `authorize()` — which runs before the rules — looks at the
 * well-formed ids only, and a malformed one then fails `card_stack_ids.*`.
 */
class DestroySelectedCardStacksRequest extends FormRequest
{
    use ReturnsToPage;

    public function authorize(): bool
    {
        $userId = $this->user()?->id;
        if ($userId === null) {
            return false;
        }

        $rows = CardStack::query()
            ->whereIn('id', $this->wellFormedIds())
            ->get(['id', 'user_id']);

        return $rows->every(fn (CardStack $s): bool => $s->user_id === $userId);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'card_stack_ids' => ['required', 'array', 'min:1'],
            'card_stack_ids.*' => ['required', 'uuid'],
        ];
    }

    /**
     * The requested ids that are uuids — the only ones a query may see.
     *
     * @return list<string>
     */
    private function wellFormedIds(): array
    {
        return array_values(array_filter(
            (array) $this->input('card_stack_ids', []),
            fn (mixed $id): bool => is_string($id) && Str::isUuid($id),
        ));
    }
}
