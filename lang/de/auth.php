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

    'failed' => 'Diese Zugangsdaten entsprechen nicht unseren Aufzeichnungen.',
    'password' => 'Das angegebene Passwort ist falsch.',
    'throttle' => 'Zu viele Anmeldeversuche. Bitte probieren Sie es in :seconds Sekunden erneut.',
    'registered' => 'Registrierung erfolgreich. Wir haben dir eine E-Mail mit einem Link zur Bestätigung der E-Mail-Adresse geschickt.',
    'email_verified' => 'Deine E-Mail-Adresse wurde erfolgreich bestätigt.',
    'email_not_verified' => 'Bitte bestätige deine E-Mail-Adresse, bevor du dich anmeldest.',
    'email_already_verified' => 'Diese E-Mail-Adresse wurde bereits bestätigt.',
    'profile_updated' => 'Profil erfolgreich aktualisiert.',
    'profile_updated_email' => 'Profil erfolgreich aktualisiert. Wir haben dir eine E-Mail mit einem Link zur Bestätigung der E-Mail-Adresse geschickt.',
    'two_factor_code_invalid' => 'Der angegebene Zwei-Faktor-Authentifizierungscode ist ungültig.',
    'two_factor_recovery_code_invalid' => 'Der angegebene Zwei-Faktor-Wiederherstellungscode ist ungültig.',
    'two_factor_activated' => 'Die Zwei-Faktor-Authentifizierung wurde aktiviert.',
    'two_factor_deactivated' => 'Die Zwei-Faktor-Authentifizierung wurde deaktiviert.',
    'account_deleted' => 'Dein Benutzerkonto wurde gelöscht - du bist jederzeit willkommen zurückzukehren.',
    'passkey_unknown' => 'Dieser Passkey ist hier nicht mehr hinterlegt. Bitte melde dich mit deinem Passwort an.',
    'passkey_renamed' => 'Der Passkey wurde umbenannt.',
    'passkey_name_required' => 'Bitte gib einen Namen für den Passkey an.',
    'passkey_name_max' => 'Der Name darf höchstens :max Zeichen lang sein.',
    // Die API-Tokens im Dashboard (StoreApiTokenRequest).
    'api_token_name_required' => 'Bitte gib einen Namen für den Token ein.',
    'api_token_name_max' => 'Der Name darf nicht länger als :max Zeichen sein.',
    'api_token_name_invisible' => 'Der Name darf keine unsichtbaren Zeichen oder Steuerzeichen enthalten.',
    'api_token_limit' => 'Ein Konto kann :max API-Tokens haben. Lösche einen, um einen neuen zu erstellen.',
    'api_token_suspended' => 'Der API-Zugang deines Kontos ist gesperrt, darum kann kein neuer Token erstellt werden.',
    // Nach einer Anmeldung mit Passwort, solange das Konto keinen Passkey hat (OffersPasskey).
    'passkey_offer' => 'Willkommen zurück, :name! Wenn du möchtest, kannst du dich auch mit einem Passkey anmelden — per Fingerabdruck, Gesicht oder Geräte-PIN. Dein Passwort funktioniert weiterhin.',
    'passkey_offer_action' => 'Passkey einrichten',

];
