<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\Passkeys\DestroyPasskeyRequest;
use App\Http\Requests\User\Passkeys\RenamePasskeyRequest;
use App\Http\Requests\User\Passkeys\StorePasskeyRequest;
use App\Models\Passkey;
use App\Notifications\PasskeyAddedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\StorePasskey;

/**
 * The dashboard's passkey section: store one the browser has just made, rename one, remove one.
 *
 * The ceremonies are the package's (laravel/passkeys' actions do the WebAuthn checking); what
 * lives here is what this app decides around them — what a new passkey is called, and that
 * somebody else's answers 404 (the requests). Fetching a challenge needs neither and goes to the
 * package's controller directly (routes/web.auth.php).
 *
 * Store and remove answer JSON, because the section reaches them with `fetch`: storing carries a
 * credential only the browser's ceremony can produce, and removing has to be able to answer 423
 * (password confirmation needed) to a caller that can then ask for the password and try again —
 * an Inertia visit would be redirected to a confirmation page this app does not have. Rename is an
 * ordinary form and an Inertia visit.
 */
class PasskeyController extends Controller
{
    /**
     * What a passkey is called when its AAGUID names no known password manager.
     *
     * The same word in both languages, and stored as data rather than as a translation key: a
     * name is the user's to change, and must not re-translate under them.
     */
    private const string FALLBACK_NAME = 'Passkey';

    /**
     * Check and store the credential the browser just created, named after its password manager.
     *
     * Named after storing, from the stored row's AAGUID (`authenticator` — "iCloud Keychain",
     * "Google Password Manager", "Windows Hello"), because the AAGUID only exists once the
     * credential has been checked. The user was never asked for a name; they can rename it.
     *
     * Then the account holder is mailed (PasskeyAddedNotification), under the name the row ends
     * up with, because a passkey survives a password change and must therefore never be added
     * unnoticed. Through `rescue()`: the passkey is stored by then, so a mail server that refuses
     * is reported to the log rather than turned into a 500 for an addition that succeeded.
     *
     * 201 with the row's id and name, which the section uses for its "saved as …" toast before
     * reloading its list.
     */
    public function store(StorePasskeyRequest $request, StorePasskey $store): JsonResponse
    {
        $passkey = $store(
            $request->user(),
            self::FALLBACK_NAME,
            $request->credential(),
            $request->registrationOptions(),
        );

        $label = $passkey->authenticator;
        if (is_string($label) && $label !== '') {
            $passkey->forceFill(['name' => mb_substr($label, 0, 60)])->save();
        }

        rescue(fn () => $request->user()->notify(new PasskeyAddedNotification($passkey->name)));

        return response()->json([
            'id' => $passkey->getKey(),
            'name' => $passkey->name,
        ], 201);
    }

    /**
     * Rename one of the user's passkeys, and say so.
     *
     * `back()`: the user is on the dashboard and expects to see the row under its new name.
     */
    public function update(RenamePasskeyRequest $request, Passkey $passkey): RedirectResponse
    {
        $passkey->forceFill(['name' => $request->validated('name')])->save();

        return back()->with([
            'message' => __('auth.passkey_renamed'),
            'type' => 'success',
        ]);
    }

    /**
     * Remove one of the user's passkeys.
     *
     * Through the package's action, which also fires `PasskeyDeleted`. 204: the section reloads
     * its own list, raises its own toast and tells the browser which passkeys are still accepted
     * (the WebAuthn Signal API), so there is nothing for the response to carry.
     *
     * The password keeps working, whatever was removed — there is no "last sign-in method" to
     * protect, which is why removing the only passkey needs no special case.
     */
    public function destroy(DestroyPasskeyRequest $request, Passkey $passkey, DeletePasskey $delete): Response
    {
        $delete($request->user(), $passkey);

        return response()->noContent();
    }
}
