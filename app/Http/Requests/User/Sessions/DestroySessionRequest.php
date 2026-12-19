<?php

namespace App\Http\Requests\User\Sessions;

use App\Services\UserSessions;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing out one device (`DELETE /user/sessions/{device}`).
 *
 * `{device}` is a session's key (UserSessions::keyOf), never its id. It must name one of the
 * caller's own sessions other than this one; anything else answers 404 — the same whether the key
 * never existed, is somebody else's or is this device's (which signs out through the menu). The
 * fresh password confirmation in front of it is the route's `password.confirm` middleware.
 */
class DestroySessionRequest extends FormRequest
{
    /** The session the key names, once authorize() has found it. */
    private ?string $sessionId = null;

    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        $this->sessionId = UserSessions::findOtherByKey(
            $user,
            (string) $this->route('device'),
            $this->hasSession() ? $this->session()->getId() : null,
        );

        return $this->sessionId !== null;
    }

    /**
     * 404, not the FormRequest default of 403 (CLAUDE.md → private resources answer 404).
     */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    /** The id of the session to end. */
    public function sessionId(): string
    {
        return (string) $this->sessionId;
    }
}
