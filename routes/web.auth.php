<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\ForgotController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\ResendVerificationController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\User\ApiTokenController;
use App\Http\Controllers\User\ConfirmPasswordController;
use App\Http\Controllers\User\DeleteAccountController;
use App\Http\Controllers\User\PasskeyController;
use App\Http\Controllers\User\SessionController;
use App\Http\Middleware\HandleControllerPrecognitiveRequest;
use App\Services\UserSessions;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmedTwoFactorAuthenticationController;
use Laravel\Fortify\Http\Controllers\PasswordController;
use Laravel\Fortify\Http\Controllers\ProfileInformationController;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController;
use Laravel\Fortify\Http\Controllers\TwoFactorQrCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorSecretKeyController;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;
use Laravel\Passkeys\Http\Controllers\PasskeyRegistrationController;

/******************************************************************************
 * Auth pages, not logged in
 *****************************************************************************/
Route::middleware(['guest:'.config('fortify.guard')])->group(function () {
    Route::get('/login', [AuthController::class, 'loginView'])
        ->name('login');

    if (Features::enabled(Features::registration())) {
        Route::get('/register', [AuthController::class, 'registerView'])
            ->name('register');
    }

    if (Features::enabled(Features::resetPasswords())) {
        Route::get('/forgot', [ForgotController::class, 'show'])
            ->name('forgot');
        Route::post('/forgot', [ForgotController::class, 'store'])
            ->middleware(['throttle:6,1', HandleControllerPrecognitiveRequest::class])
            ->name('forgot.store');
        Route::get('reset-password', [NewPasswordController::class, 'show'])
            ->name('password.reset');
        Route::post('reset-password', [NewPasswordController::class, 'store'])
            ->middleware(['throttle:30,1', HandleControllerPrecognitiveRequest::class])
            ->name('password.reset.store');
    }

    if (Features::enabled(Features::emailVerification())) {
        Route::get('/verify-email/{id}/{hash}', VerifyEmailController::class)
            ->middleware(['signed', 'throttle:6,1'])
            ->name('verify-email');
        Route::get('resend-verification', [ResendVerificationController::class, 'show'])
            ->name('verification.resend');
        Route::post('resend-verification', [ResendVerificationController::class, 'store'])
            ->middleware(['throttle:6,1', HandleControllerPrecognitiveRequest::class])
            ->name('verification.resend.store');
    }
});

/******************************************************************************
 * Auth actions requiring authentication
 *****************************************************************************/
Route::middleware(['auth'])->group(function () {
    // Password confirmation gate (sets session for Fortify's password.confirm middleware)
    Route::post('/confirm-password', [ConfirmPasswordController::class, 'store'])
        ->middleware(['throttle:6,1'])
        ->name('password.confirm');

    // Signed in with an unverified address: the `verified` middleware redirects here
    if (Features::enabled(Features::emailVerification())) {
        Route::get('/email/verify', [ResendVerificationController::class, 'notice'])
            ->name('verification.notice');
    }

    // Account deletion
    Route::delete('/user/delete', [DeleteAccountController::class, 'destroy'])
        ->middleware(['throttle:6,1'])
        ->name('user.delete');
});

/******************************************************************************
 * Fortify routes — manually registered because Fortify::ignoreRoutes() is
 * called in FortifyServiceProvider. Only routes actively used by this app are
 * included. The following Fortify defaults are intentionally omitted:
 *   POST /forgot-password                  (superseded by POST /forgot)
 *   GET  /email/verify/{id}/{hash}         (superseded by GET /verify-email/{id}/{hash})
 *   POST /email/verification-notification  (superseded by POST /resend-verification)
 *   POST /user/confirm-password            (superseded by POST /confirm-password)
 *   GET  /user/confirmed-password-status   (not used)
 *****************************************************************************/
Route::middleware([HandleControllerPrecognitiveRequest::class])->group(function () {
    // Login / Logout
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware(['guest:web', 'throttle:login'])
        ->name('login.store');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware(['auth:web'])
        ->name('logout');

    // Registration
    if (Features::enabled(Features::registration())) {
        Route::post('/register', [RegisteredUserController::class, 'store'])
            ->middleware(['guest:web', 'throttle:30,1'])
            ->name('register.store');
    }

    // Two-Factor challenge (guest — completes login started in /login)
    if (Features::enabled(Features::twoFactorAuthentication())) {
        Route::post('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
            ->middleware(['guest:web', 'throttle:two-factor'])
            ->name('two-factor.login.store');
    }

    // Profile information & password update (authenticated)
    if (Features::enabled(Features::updateProfileInformation())) {
        Route::put('/user/profile-information', [ProfileInformationController::class, 'update'])
            ->middleware(['auth:web'])
            ->name('user-profile-information.update');
    }
    if (Features::enabled(Features::updatePasswords())) {
        Route::put('/user/password', [PasswordController::class, 'update'])
            ->middleware(['auth:web'])
            ->name('user-password.update');
    }

    // Two-Factor Authentication management (authenticated; password.confirm when enabled)
    if (Features::enabled(Features::twoFactorAuthentication())) {
        $twoFactorMiddleware = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword')
            ? ['auth:web', 'password.confirm']
            : ['auth:web'];

        Route::post('/user/two-factor-authentication', [TwoFactorAuthenticationController::class, 'store'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.enable');
        Route::post('/user/confirmed-two-factor-authentication', [ConfirmedTwoFactorAuthenticationController::class, 'store'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.confirm');
        Route::delete('/user/two-factor-authentication', [TwoFactorAuthenticationController::class, 'destroy'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.disable');
        Route::get('/user/two-factor-qr-code', [TwoFactorQrCodeController::class, 'show'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.qr-code');
        Route::get('/user/two-factor-secret-key', [TwoFactorSecretKeyController::class, 'show'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.secret-key');
        Route::get('/user/two-factor-recovery-codes', [RecoveryCodeController::class, 'index'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.recovery-codes');
        Route::post('/user/two-factor-recovery-codes', [RecoveryCodeController::class, 'store'])
            ->middleware($twoFactorMiddleware)
            ->name('two-factor.regenerate-recovery-codes');
    }
});

/******************************************************************************
 * Signed-in devices — the dashboard's list of the user's sessions
 *
 * Signing out one device or every other one ends the sessions and voids
 * "remember me" (UserSessions). Both sit behind `password.confirm`: a JSON
 * request answers 423 until the password is confirmed (POST /confirm-password
 * above), which the section turns into a password prompt, as for passkeys — a
 * session left open on a shared computer must not be able to sign its owner
 * out everywhere else. `{device}` is a session's key, never its id. Named
 * throttle buckets, counted apart from every other throttle.
 *****************************************************************************/
Route::middleware(array_filter(['auth:web', Features::enabled(Features::emailVerification()) ? 'verified' : null, 'password.confirm']))->group(function () {
    Route::delete('/user/sessions/{device}', [SessionController::class, 'destroy'])
        ->where('device', '[0-9a-f]{'.UserSessions::KEY_LENGTH.'}')
        ->middleware('throttle:30,1,session-destroy')
        ->name('user-sessions.destroy');
    Route::delete('/user/sessions', [SessionController::class, 'destroyOthers'])
        ->middleware('throttle:10,1,session-destroy-others')
        ->name('user-sessions.destroy-others');
});

/******************************************************************************
 * API tokens — the dashboard's tokens for the public API (/api/v1, ApiTokens)
 *
 * Making one sits behind `password.confirm`, like adding a passkey: a token
 * reads the account's statistics without the password, so a session left open
 * must not be able to mint one. A JSON request answers 423 until the password
 * is confirmed, which the section turns into a password prompt. Deleting one
 * only takes access away and asks for nothing. Named throttle buckets.
 *****************************************************************************/
Route::middleware(array_filter(['auth:web', Features::enabled(Features::emailVerification()) ? 'verified' : null]))->group(function () {
    Route::post('/user/api-tokens', [ApiTokenController::class, 'store'])
        ->middleware(['password.confirm', 'throttle:10,1,api-token-create'])
        ->name('api-tokens.store');
    Route::delete('/user/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])
        ->whereUuid('apiToken')
        ->middleware('throttle:30,1,api-token-delete')
        ->name('api-tokens.destroy');
});

/******************************************************************************
 * Passkeys — an additional way in, never a replacement (docs/passkeys.md)
 *
 * Fortify::ignoreRoutes() also switches off laravel/passkeys' own routes, so
 * they are declared here like every other auth route. The two ceremony halves
 * that need no app logic — fetching a challenge, and checking a sign-in
 * assertion — go to the package's controllers; storing, renaming and removing
 * a passkey are the app's (User\PasskeyController), because each needs a
 * FormRequest the package does not have: naming the passkey after its password
 * manager, and answering 404 rather than the package's 403 for somebody else's.
 *
 * Every throttle names its bucket (the third parameter), so these ceilings are
 * counted on their own and not together with every other unnamed throttle of
 * the same caller. The sign-in pair is per address and is not the `login`
 * limiter: there is no secret to guess here — an assertion is a signature only
 * the device holding the key can make — so the ceiling protects the server's
 * work. The options route is the loose one: the login page fetches it on every
 * load, and everybody behind one address shares the bucket, so its ceiling is
 * there to stop a runaway loop, not to ration a person.
 *
 * Adding and removing sit behind `password.confirm` while the feature's
 * confirmPassword option is on; a JSON request answers 423 until the password
 * is confirmed (POST /confirm-password above), which the dashboard turns into a
 * password prompt. Renaming does not — a name changes nothing about who can
 * sign in.
 *****************************************************************************/
if (Features::enabled(Features::passkeys())) {
    Route::middleware(['guest:'.config('fortify.guard')])->group(function () {
        Route::get('/passkeys/login/options', [PasskeyLoginController::class, 'index'])
            ->middleware('throttle:60,1,passkey-login-options')
            ->name('passkey.login-options');
        Route::post('/passkeys/login', [PasskeyLoginController::class, 'store'])
            ->middleware('throttle:10,1,passkey-login')
            ->name('passkey.login');
    });

    // Signed in with a verified address, like the dashboard the section lives on.
    $passkeyAccount = array_filter(['auth:web', Features::enabled(Features::emailVerification()) ? 'verified' : null]);
    $passkeyManagement = Features::optionEnabled(Features::passkeys(), 'confirmPassword')
        ? [...$passkeyAccount, 'password.confirm']
        : $passkeyAccount;

    Route::get('/user/passkeys/options', [PasskeyRegistrationController::class, 'index'])
        ->middleware([...$passkeyManagement, 'throttle:20,1,passkey-options'])
        ->name('passkey.registration-options');
    Route::post('/user/passkeys', [PasskeyController::class, 'store'])
        ->middleware([...$passkeyManagement, 'throttle:10,1,passkey-create'])
        ->name('passkey.store');
    Route::patch('/user/passkeys/{passkey}', [PasskeyController::class, 'update'])
        ->whereUuid('passkey')
        ->middleware([...$passkeyAccount, 'throttle:30,1,passkey-rename'])
        ->name('passkey.update');
    Route::delete('/user/passkeys/{passkey}', [PasskeyController::class, 'destroy'])
        ->whereUuid('passkey')
        ->middleware([...$passkeyManagement, 'throttle:30,1,passkey-delete'])
        ->name('passkey.destroy');
}
