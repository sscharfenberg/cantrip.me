<?php

namespace App\Http\Requests\User\Passkeys\Concerns;

use App\Models\Passkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * "This passkey is the user's own", for every request that names one in the URL.
 *
 * The model arrives already resolved — laravel/passkeys registers an explicit `passkey` binding
 * that resolves through the app's model (FortifyServiceProvider), and binding runs in middleware,
 * before this request is built — so `$this->route('passkey')` is the Passkey itself. The binding
 * is global rather than scoped to the user, which is why this check exists at all.
 */
trait AuthorizesPasskeyOwnership
{
    /** The routed passkey must belong to the caller — it is a key to their account. */
    public function authorize(): bool
    {
        $passkey = $this->route('passkey');

        return $passkey instanceof Passkey && $passkey->user_id === $this->user()?->id;
    }

    /**
     * 404, not the FormRequest default of 403 — and not the package's own 403 either: "you may
     * not remove that" confirms the passkey exists, and a 404 answers the same whether it never
     * existed or is somebody else's (CLAUDE.md → private resources answer 404).
     */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }
}
