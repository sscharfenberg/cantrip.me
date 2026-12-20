<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ThrottlePublicApi;
use App\Models\ApiToken;
use App\Models\Passkey;
use App\Models\User;
use App\Services\PublicApi\ApiTokens;
use App\Services\PublicApi\ApiViolations;
use App\Services\UserSessions;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkeys;

class DashboardController extends Controller
{
    /**
     * Display the user dashboard.
     *
     * Entry point for authenticated users after login. Renders the main
     * dashboard view with the current request context.
     *
     * The passkey section (Dashboard/Passkeys) gets the user's passkeys and the
     * account facts the WebAuthn Signal API needs — both only while the feature
     * is on, see passkeyProps().
     *
     * The devices section (Dashboard/Sessions) gets the user's live sessions,
     * each named by an opaque key rather than its id (UserSessions::listFor),
     * and with its address and browser string — the user's own, shown back to
     * them so they recognise each device.
     *
     * The API section (Dashboard/ApiTokens) gets the user's tokens — names, last characters and
     * dates, never a token — and `apiAccess`: whether the account's API access is suspended, and
     * the limits the section names.
     *
     * `passwordConfirmSeconds` — how long one password confirmation lets the
     * guarded actions of both sections through: the value `password.confirm`
     * reads (`auth.password_timeout`), so the prompt can say "for the next 3
     * hours" rather than a vague "for a while" a changed setting would leave
     * untrue.
     */
    public function show(Request $request): Response
    {
        return Inertia::render('Dashboard/Dashboard', [
            ...$this->passkeyProps($request->user()),
            'request' => $request,
            'sessions' => UserSessions::listFor($request->user(), $request->session()->getId()),
            'apiTokens' => $request->user()->apiTokens()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (ApiToken $token): array => ApiTokenController::row($token))
                ->all(),
            'apiAccess' => [
                'suspendedAt' => $request->user()->api_suspended_at?->toIso8601String(),
                'perMinute' => ThrottlePublicApi::PER_MINUTE,
                'perDay' => ThrottlePublicApi::PER_DAY,
                'maxTokens' => ApiTokens::MAX_PER_USER,
                'suspendAfterDays' => ApiViolations::SUSPEND_AFTER_DAYS,
                'withinDays' => ApiViolations::WITHIN_DAYS,
            ],
            'passwordConfirmSeconds' => (int) config('auth.password_timeout', 10800),
            'twoFactorEnabled' => $request->user()->hasEnabledTwoFactorAuthentication(),
            'requiresConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm'),
            'requiresPasswordConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword'),
        ]);
    }

    /**
     * The passkey section's two props, or none while the feature is off.
     *
     * `passkeys` — the user's own, oldest first, raw (ISO-8601 instants, formatted in the user's
     * locale on the client). `credentialId` travels too: it is not a secret (a sign-in names it in
     * the clear) and the section hands the full list to the browser.
     *
     * `passkeyAccount` — what the WebAuthn Signal API calls this account: the relying party, the
     * user handle exactly as registration sent it (base64url of the handle's bytes — the encoding
     * the registration options carry, which PasskeyManagementTest pins), and the name shown in a
     * password manager. The section sends these to the browser, so a passkey removed here, or a
     * renamed account, is corrected in the password manager too (docs/passkeys.md). The handle is
     * opaque by design (an HMAC of the user's key), so showing it to its own owner reveals
     * nothing.
     *
     * @return array<string, mixed>
     */
    private function passkeyProps(User $user): array
    {
        if (! Features::enabled(Features::passkeys())) {
            return [];
        }

        return [
            'passkeys' => $user->passkeys()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (Passkey $passkey): array => [
                    'id' => $passkey->id,
                    'name' => $passkey->name,
                    'credentialId' => $passkey->credential_id,
                    'createdAt' => $passkey->created_at?->toIso8601String(),
                    'lastUsedAt' => $passkey->last_used_at?->toIso8601String(),
                ])
                ->all(),
            'passkeyAccount' => [
                'rpId' => Passkeys::relyingPartyId(),
                'userId' => rtrim(strtr(base64_encode($user->getPasskeyUserHandle()), '+/', '-_'), '='),
                'name' => $user->getPasskeyUsername(),
                'displayName' => $user->getPasskeyDisplayName(),
            ],
        ];
    }
}
