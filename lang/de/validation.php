<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The default message of every rule Laravel ships, so that a rule without
    | a custom message below never reaches a German user in English.
    |
    */

    'accepted' => ':Attribute muss akzeptiert werden.',
    'accepted_if' => ':Attribute muss akzeptiert werden, wenn :other :value ist.',
    'active_url' => ':Attribute muss eine gültige URL sein.',
    'after' => ':Attribute muss ein Datum nach dem :date sein.',
    'after_or_equal' => ':Attribute muss ein Datum am oder nach dem :date sein.',
    'alpha' => ':Attribute darf nur Buchstaben enthalten.',
    'alpha_dash' => ':Attribute darf nur Buchstaben, Ziffern, Binde- und Unterstriche enthalten.',
    'alpha_num' => ':Attribute darf nur Buchstaben und Ziffern enthalten.',
    'any_of' => ':Attribute ist ungültig.',
    'array' => ':Attribute muss eine Liste sein.',
    'array_keys' => ':Attribute darf nur diese Schlüssel enthalten: :values.',
    'ascii' => ':Attribute darf nur einfache Buchstaben, Ziffern und Zeichen enthalten.',
    'base64' => ':Attribute muss gültiges Base64 sein.',
    'before' => ':Attribute muss ein Datum vor dem :date sein.',
    'before_or_equal' => ':Attribute muss ein Datum am oder vor dem :date sein.',
    'between' => [
        'array' => ':Attribute muss zwischen :min und :max Einträge haben.',
        'file' => ':Attribute muss zwischen :min und :max Kilobyte groß sein.',
        'numeric' => ':Attribute muss zwischen :min und :max liegen.',
        'string' => ':Attribute muss zwischen :min und :max Zeichen lang sein.',
    ],
    'boolean' => ':Attribute muss wahr oder falsch sein.',
    'can' => ':Attribute enthält einen nicht erlaubten Wert.',
    'confirmed' => 'Die Bestätigung von :attribute stimmt nicht überein.',
    'contains' => 'In :attribute fehlt ein erforderlicher Wert.',
    'current_password' => 'Das Passwort ist falsch.',
    'date' => ':Attribute muss ein gültiges Datum sein.',
    'date_equals' => ':Attribute muss ein Datum gleich dem :date sein.',
    'date_format' => ':Attribute muss dem Format :format entsprechen.',
    'decimal' => ':Attribute muss :decimal Nachkommastellen haben.',
    'declined' => ':Attribute muss abgelehnt werden.',
    'declined_if' => ':Attribute muss abgelehnt werden, wenn :other :value ist.',
    'different' => ':Attribute und :other müssen sich unterscheiden.',
    'digits' => ':Attribute muss :digits Ziffern haben.',
    'digits_between' => ':Attribute muss zwischen :min und :max Ziffern haben.',
    'dimensions' => ':Attribute hat ungültige Bildabmessungen.',
    'distinct' => ':Attribute enthält einen Wert doppelt.',
    'doesnt_contain' => ':Attribute darf keinen dieser Werte enthalten: :values.',
    'doesnt_end_with' => ':Attribute darf nicht auf einen dieser Werte enden: :values.',
    'doesnt_start_with' => ':Attribute darf nicht mit einem dieser Werte beginnen: :values.',
    'email' => ':Attribute muss eine gültige E-Mail-Adresse sein.',
    'encoding' => ':Attribute muss in :encoding kodiert sein.',
    'ends_with' => ':Attribute muss auf einen dieser Werte enden: :values.',
    'enum' => 'Die Auswahl für :attribute ist ungültig.',
    'exists' => 'Die Auswahl für :attribute ist ungültig.',
    'extensions' => ':Attribute muss eine dieser Dateiendungen haben: :values.',
    'file' => ':Attribute muss eine Datei sein.',
    'filled' => ':Attribute muss einen Wert haben.',
    'gt' => [
        'array' => ':Attribute muss mehr als :value Einträge haben.',
        'file' => ':Attribute muss größer als :value Kilobyte sein.',
        'numeric' => ':Attribute muss größer als :value sein.',
        'string' => ':Attribute muss länger als :value Zeichen sein.',
    ],
    'gte' => [
        'array' => ':Attribute muss mindestens :value Einträge haben.',
        'file' => ':Attribute muss mindestens :value Kilobyte groß sein.',
        'numeric' => ':Attribute muss mindestens :value sein.',
        'string' => ':Attribute muss mindestens :value Zeichen lang sein.',
    ],
    'hex_color' => ':Attribute muss eine gültige Hex-Farbe sein.',
    'image' => ':Attribute muss ein Bild sein.',
    'in' => 'Die Auswahl für :attribute ist ungültig.',
    'in_array' => ':Attribute muss in :other vorkommen.',
    'in_array_keys' => ':Attribute muss mindestens einen dieser Schlüssel enthalten: :values.',
    'integer' => ':Attribute muss eine ganze Zahl sein.',
    'ip' => ':Attribute muss eine gültige IP-Adresse sein.',
    'ipv4' => ':Attribute muss eine gültige IPv4-Adresse sein.',
    'ipv6' => ':Attribute muss eine gültige IPv6-Adresse sein.',
    'json' => ':Attribute muss gültiges JSON sein.',
    'list' => ':Attribute muss eine Liste sein.',
    'lowercase' => ':Attribute darf nur Kleinbuchstaben enthalten.',
    'lt' => [
        'array' => ':Attribute muss weniger als :value Einträge haben.',
        'file' => ':Attribute muss kleiner als :value Kilobyte sein.',
        'numeric' => ':Attribute muss kleiner als :value sein.',
        'string' => ':Attribute muss kürzer als :value Zeichen sein.',
    ],
    'lte' => [
        'array' => ':Attribute darf höchstens :value Einträge haben.',
        'file' => ':Attribute darf höchstens :value Kilobyte groß sein.',
        'numeric' => ':Attribute darf höchstens :value sein.',
        'string' => ':Attribute darf höchstens :value Zeichen lang sein.',
    ],
    'mac_address' => ':Attribute muss eine gültige MAC-Adresse sein.',
    'max' => [
        'array' => ':Attribute darf höchstens :max Einträge haben.',
        'file' => ':Attribute darf höchstens :max Kilobyte groß sein.',
        'numeric' => ':Attribute darf höchstens :max sein.',
        'string' => ':Attribute darf höchstens :max Zeichen lang sein.',
    ],
    'max_digits' => ':Attribute darf höchstens :max Ziffern haben.',
    'mimes' => ':Attribute muss eine Datei dieses Typs sein: :values.',
    'mimetypes' => ':Attribute muss eine Datei dieses Typs sein: :values.',
    'min' => [
        'array' => ':Attribute muss mindestens :min Einträge haben.',
        'file' => ':Attribute muss mindestens :min Kilobyte groß sein.',
        'numeric' => ':Attribute muss mindestens :min sein.',
        'string' => ':Attribute muss mindestens :min Zeichen lang sein.',
    ],
    'min_digits' => ':Attribute muss mindestens :min Ziffern haben.',
    'missing' => ':Attribute darf nicht angegeben werden.',
    'missing_if' => ':Attribute darf nicht angegeben werden, wenn :other :value ist.',
    'missing_unless' => ':Attribute darf nur angegeben werden, wenn :other :value ist.',
    'missing_with' => ':Attribute darf nicht angegeben werden, wenn :values angegeben ist.',
    'missing_with_all' => ':Attribute darf nicht angegeben werden, wenn :values angegeben sind.',
    'multiple_of' => ':Attribute muss ein Vielfaches von :value sein.',
    'not_in' => 'Die Auswahl für :attribute ist ungültig.',
    'not_regex' => 'Das Format von :attribute ist ungültig.',
    'numeric' => ':Attribute muss eine Zahl sein.',
    'password' => [
        'letters' => ':Attribute muss mindestens einen Buchstaben enthalten.',
        'mixed' => ':Attribute muss mindestens einen Groß- und einen Kleinbuchstaben enthalten.',
        'numbers' => ':Attribute muss mindestens eine Ziffer enthalten.',
        'symbols' => ':Attribute muss mindestens ein Sonderzeichen enthalten.',
        'uncompromised' => ':Attribute ist in einem Datenleck aufgetaucht. Bitte wähle ein anderes.',
    ],
    'present' => ':Attribute muss vorhanden sein.',
    'present_if' => ':Attribute muss vorhanden sein, wenn :other :value ist.',
    'present_unless' => ':Attribute muss vorhanden sein, außer :other ist :value.',
    'present_with' => ':Attribute muss vorhanden sein, wenn :values vorhanden ist.',
    'present_with_all' => ':Attribute muss vorhanden sein, wenn :values vorhanden sind.',
    'prohibited' => ':Attribute ist nicht erlaubt.',
    'prohibited_if' => ':Attribute ist nicht erlaubt, wenn :other :value ist.',
    'prohibited_if_accepted' => ':Attribute ist nicht erlaubt, wenn :other akzeptiert ist.',
    'prohibited_if_declined' => ':Attribute ist nicht erlaubt, wenn :other abgelehnt ist.',
    'prohibited_unless' => ':Attribute ist nur erlaubt, wenn :other einer dieser Werte ist: :values.',
    'prohibits' => ':Attribute verbietet die Angabe von :other.',
    'regex' => 'Das Format von :attribute ist ungültig.',
    'required' => ':Attribute muss angegeben werden.',
    'required_array_keys' => ':Attribute muss Einträge für diese Werte enthalten: :values.',
    'required_if' => ':Attribute muss angegeben werden, wenn :other :value ist.',
    'required_if_accepted' => ':Attribute muss angegeben werden, wenn :other akzeptiert ist.',
    'required_if_declined' => ':Attribute muss angegeben werden, wenn :other abgelehnt ist.',
    'required_unless' => ':Attribute muss angegeben werden, außer :other ist einer dieser Werte: :values.',
    'required_with' => ':Attribute muss angegeben werden, wenn :values angegeben ist.',
    'required_with_all' => ':Attribute muss angegeben werden, wenn :values angegeben sind.',
    'required_without' => ':Attribute muss angegeben werden, wenn :values nicht angegeben ist.',
    'required_without_all' => ':Attribute muss angegeben werden, wenn keiner der Werte :values angegeben ist.',
    'same' => ':Attribute muss mit :other übereinstimmen.',
    'size' => [
        'array' => ':Attribute muss genau :size Einträge haben.',
        'file' => ':Attribute muss :size Kilobyte groß sein.',
        'numeric' => ':Attribute muss :size sein.',
        'string' => ':Attribute muss :size Zeichen lang sein.',
    ],
    'starts_with' => ':Attribute muss mit einem dieser Werte beginnen: :values.',
    'string' => ':Attribute muss ein Text sein.',
    'timezone' => ':Attribute muss eine gültige Zeitzone sein.',
    'unique' => ':Attribute ist bereits vergeben.',
    'uploaded' => ':Attribute konnte nicht hochgeladen werden.',
    'uppercase' => ':Attribute darf nur Großbuchstaben enthalten.',
    'url' => ':Attribute muss eine gültige URL sein.',
    'ulid' => ':Attribute muss eine gültige ULID sein.',
    'uuid' => ':Attribute muss eine gültige UUID sein.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom' => [
        'companion_id' => [
            'different' => 'Der Partner muss eine andere Karte sein.',
        ],
        'partner_signature_spell_id' => [
            'different' => 'Die beiden Signaturzauber müssen verschiedene Karten sein.',
        ],
        'name' => [
            'required' => 'Bitte gib den Benutzernamen an.',
            'required_if' => 'Bitte gib den Benutzernamen an.',
            'unique' => 'Dieser Benutzername ist bereits vergeben.',
            'min' => 'Der Benutzername muss mindestens :min Zeichen enthalten.',
            'not_regex' => 'Der Benutzername darf keine unsichtbaren oder Steuerzeichen enthalten.',
        ],
        'email' => [
            'required' => 'Bitte gib die E-Mail-Adresse an.',
            'email' => 'Dies scheint keine gültige E-Mail-Adresse zu sein.',
            'unique' => 'Diese E-Mail-Adresse wird bereits verwendet.',
            'exists' => 'Diese E-Mail-Adresse existiert nicht.',
        ],
        'password' => [
            'required' => 'Bitte gib das Passwort an.',
            'min' => 'Das Passwort muss mindestens :min Zeichen enthalten.',
            'max' => 'Das Passwort darf höchstens :max Zeichen lang sein.',
            'entropy' => 'Das Passwort ist nicht sicher genug.',
            'current_password' => 'Dieses Passwort entspricht nicht unseren Aufzeichnungen.',
        ],
        'password_confirmation' => [
            'required' => 'Bitte bestätige das Passwort.',
            'same' => 'Die Passwort Bestätigung entspricht nicht dem eigentlichen Passwort.',
        ],
        'current_password' => [
            'required' => 'Bitte gib das aktuelle Passwort an.',
            'current_password' => 'Dieses Passwort entspricht nicht unseren Aufzeichnungen.',
        ],
        'container_name' => [
            'required' => 'Bitte gib den Namen des Containers an.',
        ],
        'container_type' => [
            'required' => 'Bitte wähle den Typ des Containers.',
        ],
        'container_type_other' => [
            'required' => 'Bitte gib den Sonstigen Typ des Containers an.',
        ],
        'default_card_id' => [
            'required' => 'Bitte wähle eine Karte aus.',
        ],
        'amount' => [
            'required' => 'Bitte gib die Anzahl der Karten an.',
            'integer' => 'Die Anzahl muss eine ganze Zahl sein.',
            'min' => 'Die Anzahl muss mindestens :min betragen.',
            'max' => 'Die Anzahl darf :max nicht überschreiten.',
        ],
        'language' => [
            'required' => 'Bitte wähle eine Sprache aus.',
        ],
        'format' => [
            'required' => 'Bitte wähle ein Format aus.',
            'enum' => 'Bitte wähle ein gültiges Format aus.',
        ],
        'deck_list' => [
            'too_long' => 'Die Deckliste darf höchstens :max Zeichen haben.',
            'too_many_lines' => 'Die Deckliste darf nicht mehr als :max Zeilen haben.',
            'printing_mismatch' => 'Diese Druckversion gehört nicht zur gewählten Karte.',
        ],
        'command_zone' => [
            'does_not_pair' => 'Diese Karte kann nicht zusammen mit diesem Kommandeur in der Kommandozone stehen.',
            'not_a_planeswalker' => 'Ein Oathbreaker muss ein Planeswalker sein.',
            'not_a_signature_spell' => 'Der Signaturzauber muss ein Spontanzauber oder eine Hexerei innerhalb der Farbidentität des Oathbreakers sein.',
            'no_partner' => 'Ein zweiter Signaturzauber braucht einen Partner-Oathbreaker.',
        ],
        'file' => [
            'max' => 'Die Datei darf nicht größer als :max MB sein.',
            'csv_not_parseable' => 'Die Datei scheint keine gültige CSV-Datei zu sein.',
            'missing_headers' => 'Der CSV-Datei fehlen erforderliche Spalten: :headers',
            'wrong_source_format' => 'Die hochgeladene Datei passt nicht zum gewählten Quellformat. Bitte prüfe, ob die Datei dem ausgewählten Quellformat entspricht.',
            'not_found' => 'Die hochgeladene Datei wurde nicht gefunden. Bitte erneut hochladen.',
            'not_importable' => 'Die Datei ist weder eine CSV-Datei noch eine Deckliste.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap our attribute placeholder
    | with something more reader friendly such as "E-Mail Address" instead
    | of "email". This simply helps us make our message more expressive.
    |
    */

    'attributes' => [
        'text' => 'Deckliste',
        'commander_id' => 'Commander',
        'signature_spell_id' => 'Signaturzauber',
        'partner_signature_spell_id' => 'Signaturzauber des Partners',
        'companion_id' => 'Partner',
        'deck_name' => 'Deckname',
        'deck_description' => 'Deckbeschreibung',
        'deck_visibility' => 'Sichtbarkeit',
        'bracket' => 'Bracket',
        'name' => 'Name',
        'email' => 'E-Mail-Adresse',
        'password' => 'Passwort',
        'current_password' => 'aktuelles Passwort',
        'password_confirmation' => 'Passwortbestätigung',
        'locale' => 'Sprache',
        'currency' => 'Währung',
        'deck_view_default' => 'Standardansicht',
        'deck_sort_default' => 'Standardsortierung',
        'collection_integration_enabled' => 'Sammlungsintegration',
        'deck_alert_mails' => 'Mails über Änderungen an deinen Decks',
        'container' => 'Container',
        'container_id' => 'Container',
        'container_name' => 'Containername',
        'container_description' => 'Containerbeschreibung',
        'container_type' => 'Containertyp',
        'container_type_other' => 'sonstiger Typ',
        'container_image' => 'Containerbild',
        'container_visibility' => 'Sichtbarkeit',
        'visibility' => 'Sichtbarkeit',
        'move_to' => 'Ziel',
        'amount' => 'Anzahl',
        'quantity' => 'Anzahl',
        'condition' => 'Zustand',
        'language' => 'Sprache',
        'finish' => 'Finish',
        'proxy' => 'Proxy',
        'format' => 'Format',
        'state' => 'Status',
        'zone' => 'Zone',
        'category_id' => 'Gruppe',
        'group_name' => 'Gruppenname',
        'file' => 'Datei',
        'filename' => 'Datei',
        'address' => 'Adresse',
        'source' => 'Quellformat',
        'q' => 'Suche',
        'type' => 'Typ',
        'mode' => 'Modus',
        'color' => 'Farbe',
        'delta' => 'Änderung',
        'count' => 'Anzahl',
        'card_stack_id' => 'Stapel',
        'stack_id' => 'Stapel',
        'oracle_card_id' => 'Karte',
        'default_card_id' => 'Druck',
        'rows.*.quantity' => 'Anzahl',
        'rows.*.zone' => 'Zone',
        'rows.*.category' => 'Gruppe',
        'rows.*.finish' => 'Finish',
        'rows.*.oracle_card_id' => 'Karte',
        'rows.*.default_card_id' => 'Druck',
        'splits.*.quantity' => 'Anzahl',
        'splits.*.default_card_id' => 'Druck',
    ],

];
