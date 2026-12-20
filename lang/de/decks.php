<?php

return [

    'view' => [
        'flash' => [
            'success' => 'Standard-Deckansicht aktualisiert.',
        ],
    ],

    'sort' => [
        'flash' => [
            'success' => 'Standard-Decksortierung aktualisiert.',
        ],
    ],

    'collection_integration' => [
        'flash' => [
            'success' => 'Sammlungs-Integration aktualisiert.',
        ],
    ],

    'deck_alerts' => [
        'attributes' => [
            'ids' => 'Hinweise',
            'id' => 'Hinweis',
        ],
        'flash' => [
            'saved' => 'Deine Mail-Einstellung für Deck-Hinweise wurde gespeichert.',
        ],
    ],

    'category_created' => 'Neue Gruppe ":group" für das Deck ":deck" erstellt.',

    'deck_created' => 'Deck ":name" wurde erstellt.',
    'deck_duplicated' => 'Deck ":name" wurde als Kopie erstellt.',
    'copy_name' => ':name (Kopie)',
    'deck_updated' => 'Deck ":name" wurde aktualisiert.',
    'freed_copies_need_a_place' => ':count× :name kommt aus dem Deck. Die Karten sind dafür aus :container reserviert — wohin sollen sie jetzt?',
    'deck_deleted' => 'Deck ":name" wurde gelöscht.',
    'deck_hero_changed' => 'Bannerbild des Decks ":name" wurde auf ":card" geändert.',
    'deck_visibility_public' => 'Deck ":name" ist jetzt öffentlich - jeder mit dem Link kann es ansehen.',
    'deck_visibility_private' => 'Deck ":name" ist jetzt privat - nur du kannst es ansehen.',
    'deck_state_planned' => 'Deck ":name" ist jetzt geplant.',
    'deck_state_built' => 'Deck ":name" ist jetzt fertig.',
    'deck_state_archived' => 'Deck ":name" wurde archiviert.',

    'bracket' => [
        'set_flash' => 'Deck ":name" ist jetzt Bracket :bracket (:label).',
        'cleared_flash' => 'Deck ":name" nennt kein Bracket mehr.',
        'names' => [
            1 => 'Exhibition',
            2 => 'Battlecruiser',
            3 => 'Clash',
            4 => 'High-Power',
            5 => 'Unlimited',
        ],
        'errors' => [
            'no_brackets' => 'Das Format dieses Decks hat keine Brackets.',
        ],
    ],

    'bulk_claim' => [
        'flash' => 'Reservierungen für Deck „:name" gespeichert.',
    ],

    'add_all_to_collection' => [
        'flash_success' => 'Alle Karten aus Deck „:name" wurden zur Sammlung hinzugefügt.',
    ],

    'rulebreaker' => [
        'set_flash' => 'Spontanzauber und Hexereien in „:name“ dürfen jetzt auch :color sein.',
        'cleared_flash' => 'Die gewählte Farbe für „:name“ wurde entfernt.',
        'colors' => [
            'W' => 'weiß',
            'U' => 'blau',
            'B' => 'schwarz',
            'R' => 'rot',
            'G' => 'grün',
        ],
        'errors' => [
            'no_choice_to_make' => 'Der Commander dieses Decks lässt dich keine Farbe wählen.',
            'already_in_identity' => 'Diese Farbe ist bereits in der Farbidentität deines Commanders — die Wahl muss eine hinzufügen.',
        ],
    ],
    'collection_mode' => [
        'set_flash' => 'Sammlungs-Tracking für „:name" ist jetzt :mode.',
        'modes' => [
            'A' => 'aus',
            'B' => 'implizit',
            'C' => 'explizit',
        ],
    ],

    'assign_stack' => [
        'errors' => [
            'not_owned' => 'Dieser Stapel gehört nicht dir.',
            'wrong_printing' => 'Dieser Stapel ist ein anderer Druck der Karte.',
            'already_claimed' => 'Dieser Stapel ist bereits einem anderen Deck zugeordnet.',
            'held_by_other_deck' => 'Dieser Stapel liegt in der Deckbox von „:deck“.',
        ],
    ],

    'copies' => [
        'errors' => [
            'not_claimed' => 'Dieser Stapel ist nicht für diese Karte in deiner Sammlung.',
            'count' => 'So viele Exemplare dieser Karte sind nicht außerhalb deiner Sammlung.',
            'finish' => 'Diese Edition gibt es nicht in diesem Finish.',
        ],
    ],

    'companion' => [
        'errors' => [
            'not_allowed_in_format' => 'Gefährten sind in diesem Format nicht erlaubt.',
            'not_a_companion' => 'Diese Karte ist kein Gefährte.',
            'banned_in_format' => 'Dieser Gefährte ist in diesem Format verboten.',
            'already_commander' => 'Diese Karte ist bereits ein Commander dieses Decks.',
            'outside_color_identity' => 'Dieser Gefährte liegt außerhalb der Farbidentität der Commander.',
        ],
    ],

    'import' => [
        'default_deck_name' => 'Importiertes Deck',
        'default_deck_name_with_timestamp' => 'Importiertes Deck :timestamp',
        'address' => [
            'unknown_site' => 'Von dieser Adresse kann cantrip.me keine Decks laden. Öffentliche Decks lädt es von :sites.',
            'site_refuses' => ':site lässt cantrip.me keine Decks laden. Exportiere das Deck dort als Text und lade die Datei hoch oder füge die Liste ein.',
            'site_refuses_moxfield' => 'Moxfield lässt Seiten mit einem Deckbuilder, wie cantrip.me, keine Decks laden. Exportiere das Deck stattdessen auf Moxfield: Wähle „Export“ → „Copy Plain Text“ und füge die Liste ein, oder speichere sie als .txt-Datei und lade diese hoch.',
            'not_a_deck' => 'Diese Adresse ist kein Deck auf :site. Kopiere die Adresse der Seite des Decks selbst.',
            'not_public' => ':site hat unter dieser Adresse kein öffentliches Deck: Es ist privat, gelöscht oder hat nie existiert.',
            'no_answer' => ':site hat nicht wie erwartet geantwortet. Versuch es später noch einmal oder exportiere das Deck dort und lade die Datei hoch.',
            'too_large' => 'Das Deck, das :site geschickt hat, ist zu groß für den Import.',
            'unreadable' => 'Aus dem, was :site geschickt hat, konnte cantrip.me kein Deck lesen. Exportiere das Deck dort und lade die Datei hoch.',
        ],
    ],

    'maybeboard' => [
        'claimed' => 'Eine Karte mit reservierten Exemplaren kommt über ihr Menü ins Maybeboard, das fragt, wohin die freien Exemplare kommen.',
    ],
    'add_refused' => [
        'violates_singleton' => 'Dieses Format erlaubt nur ein Exemplar dieser Karte.',
        'exceeds_max_copies' => 'Das Deck enthält bereits die maximale Anzahl dieser Karte.',
        'not_in_pool' => 'Diese Karte ist in diesem Format nicht legal.',
        'violates_color_identity' => 'Diese Karte liegt außerhalb der Farbidentität des Commanders.',
    ],

    'combos' => [
        'unavailable' => 'Commander Spellbook hat nicht geantwortet. Bitte versuche es später noch einmal.',
    ],
];
