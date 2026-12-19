<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\Sessions\DestroySessionRequest;
use App\Services\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The dashboard's "Signed-in devices": sign out one device, or every device but this one.
 *
 * Both end the sessions AND void "remember me" (UserSessions::forgetRememberedDevices) —
 * otherwise a removed device would sign itself straight back in with its cookie. This device
 * stays signed in, and stays remembered if it was — with a new session id and CSRF token, which
 * the section reloads.
 *
 * JSON with 204, because the section reaches them with `fetch`: behind `password.confirm`, a
 * lapsed confirmation must come back as 423 for the section to ask for the password and try again
 * (the passkey section's pattern), where an Inertia visit would be redirected to a confirmation
 * page this app does not have. The section reloads its own list.
 */
class SessionController extends Controller
{
    /**
     * Sign out the device the key names.
     */
    public function destroy(DestroySessionRequest $request): Response
    {
        $user = $request->user();
        UserSessions::forgetRememberedDevices($user, $request, fn () => UserSessions::end($user, $request->sessionId()));

        return response()->noContent();
    }

    /**
     * Sign out every device but this one.
     */
    public function destroyOthers(Request $request): Response
    {
        $user = $request->user();
        $current = $request->session()->getId();
        UserSessions::forgetRememberedDevices($user, $request, fn () => UserSessions::endAllExcept($user, $current));

        return response()->noContent();
    }
}
