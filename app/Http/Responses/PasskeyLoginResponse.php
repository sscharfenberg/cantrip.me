<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

class PasskeyLoginResponse implements PasskeyLoginResponseContract
{
    /**
     * Create the response for a sign-in with a passkey — the same landing as a password.
     *
     * The package's default would send the user to `config('passkeys.redirect')`. A passkey is
     * another way through the same door, so it lands exactly where the other two do: the link the
     * user was bounced from if there is one, otherwise Fortify's login redirect. Two ways of
     * signing in landing in different places would be a difference nobody chose.
     *
     * Nothing is flashed: the passkey offer the password sign-ins carry (OffersPasskey) is
     * pointless to a user who has just used one.
     *
     * The login page posts the assertion with `fetch` and navigates itself, so the JSON branch is
     * the one that runs; the redirect branch keeps a non-JSON caller working.
     *
     * @param  mixed  $request
     * @return Response
     */
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return new JsonResponse([
                'redirect' => redirect()->intended(Fortify::redirects('login'))->getTargetUrl(),
            ]);
        }

        return redirect()->intended(Fortify::redirects('login'));
    }
}
