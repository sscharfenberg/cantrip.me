<?php

namespace App\Http\Responses\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;

/**
 * After a password sign-in by a user with no passkey yet, the toast that offers one.
 *
 * The one place passkeys are advertised (docs/passkeys.md). It is made after a password sign-in
 * only — both paths, with and without a two-factor code — and only while the account holds no
 * passkey: a user who already has one has heard the news, and a passkey sign-in obviously needs no
 * advert. It rides in a toast rather than a banner, so it costs a user who is not interested one
 * glance, and it links to the dashboard's passkey section.
 *
 * The toast stays longer than the default and holds still while the user is on it (ToastContainer
 * pauses it under the pointer and while focus is inside), because it carries a link: a few
 * seconds are enough to read a sentence, not to decide to follow it.
 */
trait OffersPasskey
{
    /** How long the offer stays, in milliseconds. */
    private const int OFFER_DURATION = 12000;

    /**
     * Flash the offer for the user who has just signed in with their password, if they have no
     * passkey.
     *
     * Decided on the account, never on the browser: whether this device can make a passkey is a
     * question only the page can answer, and the dashboard section the link leads to says so
     * where it cannot.
     */
    private function offerPasskey(Request $request): void
    {
        $user = $request->user();
        if (! $user instanceof User || ! $this->shouldOfferPasskey($user)) {
            return;
        }

        $session = $request->session();
        $session->flash('message', __('auth.passkey_offer', ['name' => $user->name]));
        $session->flash('type', 'info');
        $session->flash('duration', self::OFFER_DURATION);
        $session->flash('action', [
            'label' => __('auth.passkey_offer_action'),
            'href' => route('dashboard', absolute: false).'#passkeysSection',
        ]);
    }

    /**
     * Whether to offer a passkey to this user: the feature is on and they hold none yet.
     *
     * `exists()` stops at the first row of the indexed `user_id`, so the question costs one index
     * probe on a sign-in.
     */
    private function shouldOfferPasskey(User $user): bool
    {
        return Features::enabled(Features::passkeys()) && ! $user->passkeys()->exists();
    }
}
