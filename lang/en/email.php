<?php

return [

    'greeting' => 'Hello!',
    'regards' => 'Regards,',
    'team' => 'the cantrip.me team.',
    'footer' => 'All rights reserved.',
    'subcopy' => 'If you\'re having trouble clicking the ":actionText" button, copy and paste the URL below into your web browser:',

    'verification' => [
        'subject' => 'Verify Email Address',
        'line1' => 'Please click the button below to verify your email address.',
        'action' => 'Verify Email Address',
        'line2' => 'If you did not create an account, no further action is required.',
    ],

    'reset' => [
        'subject' => 'Reset Password',
        'line1' => 'You are receiving this email because we received a password reset request for your account.',
        'action' => 'Reset Password',
        'line2' => 'This password reset link will expire in :count minutes.',
        'line3' => 'If you did not request a password reset, no further action is required.',
    ],

    'username' => [
        'subject' => 'Your Username',
        'line1' => 'You are receiving this email because we received a username reminder request for your account.',
        'line2' => 'Your username is: :name',
        'line3' => 'If you did not request this, no further action is required.',
    ],

    'email_changed' => [
        'subject' => 'Your email address was changed',
        'line1' => 'The email address of your cantrip.me account ":name" was just changed to :email.',
        'line2' => 'If this was you, no further action is required.',
        'line3' => 'If it was not, someone else has access to your account — please contact :contact right away.',
    ],

    'passkey_added' => [
        'subject' => 'A passkey was added to your account',
        'line1' => 'A passkey called “:name” was just added to your cantrip.me account. It can sign in to your account without your password.',
        'line2' => 'If you added it, there is nothing more to do.',
        'line3' => 'If you did not, somebody knows your password: remove the passkey from your dashboard and change your password there.',
        'action' => 'Show my passkeys',
    ],

    'api_token_created' => [
        'subject' => 'An API token was made for your account',
        'line1' => 'An API token called “:name” was just made for your cantrip.me account. A server holding it can read public decks and containers and your account’s statistics.',
        'line2' => 'If you made it, there is nothing more to do.',
        'line3' => 'If you did not, somebody knows your password: delete the token on your dashboard and change your password there.',
        'action' => 'Show my API tokens',
    ],

    'api_suspended' => [
        'subject' => 'Your account is blocked from the API',
        'line1' => 'Requests made with your account’s API tokens went over the API’s limits on :days days within a week, so your account is blocked from the API: every request answers 403 from now on, until we lift the block.',
        'line2' => 'The limits are :per_minute requests a minute and :per_day a day, for all of an account’s tokens together.',
        'line3' => 'To have the block lifted, write to :contact and say what the requests were for.',
        'action' => 'Read about the limits',
    ],

    'password_changed' => [
        'subject' => 'Your password was changed',
        'line1' => 'The password of your cantrip.me account was just changed, and every other device signed in to your account was signed out.',
        'line2' => 'If you changed it, there is nothing more to do.',
        'line3' => 'If you did not, somebody else has access to your account: choose a new password through “Forgot password”, then check the passkeys and signed-in devices on your dashboard.',
        'action' => 'Choose a new password',
    ],

    'deck_alerts' => [
        'subject' => 'Changes to cards in your decks',
        'intro' => 'Last night’s card data update changed cards in your decks:',
        'deck' => 'In your deck “:deck”:',
        'kinds' => [
            'banned' => ':card is now banned in :format.',
            'unbanned' => ':card is no longer banned in :format.',
            'game_changer' => ':card is now a Game Changer.',
            'no_longer_game_changer' => ':card is no longer a Game Changer.',
        ],
        'action' => 'Show my decks',
        'opt_out' => 'You get this mail because you turned it on in your dashboard, where you can turn it off again.',
    ],

    'scryfall_failure' => [
        'subject' => '[:site] Scryfall update failed: :command',
        'intro' => 'A scryfall update step failed on :site (server :host).',
        'command_label' => 'Failing command:',
        'exception_label' => 'Exception:',
        'message_label' => 'Message:',
        'location_label' => 'Location:',
        'time_label' => 'Time:',
        'closing' => 'See the scryfall log channel for the full stack trace.',
    ],

];
