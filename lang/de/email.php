<?php

return [

    'greeting' => 'Hallo!',
    'regards' => 'Mit freundlichen Grüßen,',
    'team' => 'Das Team von cantrip.me',
    'footer' => 'Alle Rechte vorbehalten.',
    'subcopy' => 'Wenn du Probleme beim Klicken der Schaltfläche ":actionText" hast, kopiere die folgende URL in deinen Webbrowser:',

    'verification' => [
        'subject' => 'E-Mail-Adresse bestätigen',
        'line1' => 'Bitte klicke auf die Schaltfläche, um deine E-Mail-Adresse zu bestätigen.',
        'action' => 'E-Mail-Adresse bestätigen',
        'line2' => 'Wenn du kein Benutzerkonto erstellt hast, ist keine weitere Aktion erforderlich.',
    ],

    'reset' => [
        'subject' => 'Passwort zurücksetzen',
        'line1' => 'Du erhältst diese E-Mail, weil wir eine Anfrage zum Zurücksetzen des Passwortes für dein Konto erhalten haben.',
        'action' => 'Passwort zurücksetzen',
        'line2' => 'Dieser Link zum Zurücksetzen des Passwortes läuft in :count Minuten ab.',
        'line3' => 'Wenn du kein Zurücksetzen des Passwortes angefordert hast, ist keine weitere Aktion erforderlich.',
    ],

    'username' => [
        'subject' => 'Ihr Benutzername',
        'line1' => 'Du erhältst diese E-Mail, weil wir eine Anfrage zur Erinnerung an deinen Benutzernamen erhalten haben.',
        'line2' => 'Dein Benutzername lautet: :name',
        'line3' => 'Wenn du diese Anfrage nicht gestellt hast, ist keine weitere Aktion erforderlich.',
    ],

    'email_changed' => [
        'subject' => 'Deine E-Mail-Adresse wurde geändert',
        'line1' => 'Die E-Mail-Adresse deines Kontos „:name“ bei cantrip.me wurde gerade auf :email geändert.',
        'line2' => 'Wenn du das warst, ist keine weitere Aktion erforderlich.',
        'line3' => 'Wenn nicht, hat jemand anderes Zugriff auf dein Konto — bitte wende dich umgehend an :contact.',
    ],

    'passkey_added' => [
        'subject' => 'Ein Passkey wurde zu deinem Konto hinzugefügt',
        'line1' => 'Zu deinem Konto bei cantrip.me wurde gerade ein Passkey mit dem Namen „:name“ hinzugefügt. Mit ihm kann man sich ohne dein Passwort bei deinem Konto anmelden.',
        'line2' => 'Wenn du ihn hinzugefügt hast, ist nichts weiter zu tun.',
        'line3' => 'Wenn nicht, kennt jemand dein Passwort: Entferne den Passkey in deinem Dashboard und ändere dort dein Passwort.',
        'action' => 'Meine Passkeys anzeigen',
    ],

    'api_token_created' => [
        'subject' => 'Für dein Konto wurde ein API-Token erstellt',
        'line1' => 'Für dein Konto bei cantrip.me wurde gerade ein API-Token mit dem Namen „:name“ erstellt. Ein Server, der ihn hat, kann öffentliche Decks und Container sowie die Statistiken deines Kontos lesen.',
        'line2' => 'Wenn du ihn erstellt hast, ist nichts weiter zu tun.',
        'line3' => 'Wenn nicht, kennt jemand dein Passwort: Lösche den Token in deinem Dashboard und ändere dort dein Passwort.',
        'action' => 'Meine API-Tokens anzeigen',
    ],

    'api_suspended' => [
        'subject' => 'Dein Konto ist für die API gesperrt',
        'line1' => 'Anfragen mit den API-Tokens deines Kontos haben die Grenzen der API an :days Tagen innerhalb einer Woche überschritten. Darum ist dein Konto für die API gesperrt: Jede Anfrage wird ab jetzt mit 403 beantwortet, bis wir die Sperre aufheben.',
        'line2' => 'Die Grenzen sind :per_minute Anfragen pro Minute und :per_day pro Tag, für alle Tokens eines Kontos zusammen.',
        'line3' => 'Damit die Sperre aufgehoben wird, schreib an :contact und erkläre, wofür die Anfragen waren.',
        'action' => 'Mehr über die Grenzen',
    ],

    'password_changed' => [
        'subject' => 'Dein Passwort wurde geändert',
        'line1' => 'Das Passwort deines Kontos bei cantrip.me wurde gerade geändert, und alle anderen Geräte, auf denen du angemeldet warst, wurden abgemeldet.',
        'line2' => 'Wenn du es geändert hast, ist nichts weiter zu tun.',
        'line3' => 'Wenn nicht, hat jemand anderes Zugang zu deinem Konto: Vergib über „Passwort vergessen“ ein neues Passwort und prüfe danach die Passkeys und angemeldeten Geräte in deinem Dashboard.',
        'action' => 'Neues Passwort vergeben',
    ],

    'deck_alerts' => [
        'subject' => 'Änderungen an Karten in deinen Decks',
        'intro' => 'Das nächtliche Update der Kartendaten hat Karten in deinen Decks geändert:',
        'deck' => 'In deinem Deck „:deck“:',
        'kinds' => [
            'banned' => ':card ist jetzt in :format gebannt.',
            'unbanned' => ':card ist in :format nicht mehr gebannt.',
            'game_changer' => ':card ist jetzt ein Game Changer.',
            'no_longer_game_changer' => ':card ist kein Game Changer mehr.',
        ],
        'action' => 'Meine Decks anzeigen',
        'opt_out' => 'Du bekommst diese Mail, weil du sie in deinem Dashboard eingeschaltet hast. Dort kannst du sie auch wieder ausschalten.',
    ],

    'scryfall_failure' => [
        'subject' => '[:site] Scryfall-Update fehlgeschlagen: :command',
        'intro' => 'Ein Scryfall-Update-Schritt ist auf :site (Server :host) fehlgeschlagen.',
        'command_label' => 'Fehlgeschlagener Befehl:',
        'exception_label' => 'Exception:',
        'message_label' => 'Nachricht:',
        'location_label' => 'Datei:',
        'time_label' => 'Zeitpunkt:',
        'closing' => 'Den vollständigen Stack-Trace siehst du im Scryfall-Log-Channel.',
    ],

];
