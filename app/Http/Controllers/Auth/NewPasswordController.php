<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Services\UserSessions;
use App\Traits\PasswordValidationRules;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class NewPasswordController extends Controller
{
    use PasswordValidationRules;

    /**
     * Display the password reset form.
     *
     * Validates the reset token via Fortify's password broker before rendering.
     * Redirects back to the "forgot" page with an error flash if the token is
     * invalid or expired, so the user isn't left on a dead-end form.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $user = User::where('email', $request->get('email'))->first();

        if (! $user || ! Password::broker(config('fortify.passwords'))->tokenExists($user, $request->get('token', ''))) {
            $request->session()->flash('message', __('passwords.token'));
            $request->session()->flash('type', 'error');

            return redirect()->route('forgot');
        }

        return Inertia::render('Auth/ResetPassword', [
            'email' => $request->get('email'),
            'token' => $request->get('token'),
        ]);
    }

    /**
     * Reset the user's password.
     *
     * Validates the token, email, and new password via precognitive validation,
     * then delegates the reset to Fortify's password broker. On success every
     * session of the user ends and the "remember me" token is rotated, and the
     * user is sent to the login page: signing them in here would skip the
     * two-factor challenge and the email-verified check of the login pipeline.
     */
    public function store(Request $request): RedirectResponse
    {
        precognitive(function () use ($request) {
            $request->validate([
                'token' => 'required',
                'email' => [
                    'required',
                    'string',
                    'email:rfc,dns',
                    'max:255',
                ],
                'password' => $this->passwordRules(),
                'password_confirmation' => ['same:password'],
            ]);
        });

        $status = Password::broker(config('fortify.passwords'))->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                UserSessions::endAllExcept($user);

                event(new PasswordReset($user));

                rescue(fn () => $user->notify(new PasswordChangedNotification));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            $request->session()->flash('message', __('passwords.reset'));
            $request->session()->flash('type', 'success');

            return redirect()->route('login');
        }

        // An unknown address gets the invalid-token answer, so this form
        // cannot tell anyone which addresses have an account.
        return back()->withErrors([
            'email' => __($status === Password::INVALID_USER ? Password::INVALID_TOKEN : $status),
        ]);
    }
}
