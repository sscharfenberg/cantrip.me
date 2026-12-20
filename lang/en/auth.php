<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines are used during authentication for various
    | messages that we need to display to the user. You are free to modify
    | these language lines according to your application's requirements.
    |
    */

    'failed' => 'These credentials do not match our records.',
    'password' => 'The provided password is incorrect.',
    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',
    'registered' => 'Registration successful. Please check your email for a verification link.',
    'email_verified' => 'Your email address has been verified successfully.',
    'email_not_verified' => 'Please verify your email address before logging in.',
    'email_already_verified' => 'This email address has already been verified.',
    'profile_updated' => 'Profile updated successfully.',
    'profile_updated_email' => 'Profile updated successfully. Please check your email for a verification link.',
    'two_factor_code_invalid' => 'The provided two factor authentication code was invalid.',
    'two_factor_recovery_code_invalid' => 'The provided two factor recovery code was invalid.',
    'two_factor_activated' => 'Two-factor authentication has been activated.',
    'two_factor_deactivated' => 'Two-factor authentication has been deactivated.',
    'account_deleted' => 'Your account has been deleted - you\'re welcome back any time.',
    'passkey_unknown' => 'This passkey is no longer registered here. Please sign in with your password.',
    'passkey_renamed' => 'The passkey has been renamed.',
    'passkey_name_required' => 'Please enter a name for the passkey.',
    'passkey_name_max' => 'The name may not be longer than :max characters.',
    // The dashboard's API tokens (StoreApiTokenRequest).
    'api_token_name_required' => 'Please enter a name for the token.',
    'api_token_name_max' => 'The name may not be longer than :max characters.',
    'api_token_name_invisible' => 'The name may not contain invisible or control characters.',
    'api_token_limit' => 'An account may hold :max API tokens. Delete one to make another.',
    'api_token_suspended' => 'Your account’s API access is suspended, so no new token can be made.',
    // After a password sign-in by an account with no passkey (OffersPasskey).
    'passkey_offer' => 'Welcome back, :name! If you like, you can also sign in with a passkey — your fingerprint, face or device PIN. Your password keeps working either way.',
    'passkey_offer_action' => 'Set up a passkey',

];
