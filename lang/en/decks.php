<?php

return [

    'view' => [
        'flash' => [
            'success' => 'Default deck view updated.',
        ],
    ],

    'sort' => [
        'flash' => [
            'success' => 'Default deck sort updated.',
        ],
    ],

    'collection_integration' => [
        'flash' => [
            'success' => 'Collection integration preference updated.',
        ],
    ],

    'deck_alerts' => [
        'attributes' => [
            'ids' => 'notes',
            'id' => 'note',
        ],
        'flash' => [
            'saved' => 'Your mail setting for deck alerts was saved.',
        ],
    ],

    'category_created' => 'Created new group ":group" for the deck ":deck".',

    'deck_created' => 'Deck ":name" has been created.',
    'deck_duplicated' => 'Deck ":name" has been created as a copy.',
    'copy_name' => ':name (copy)',
    'deck_updated' => 'Deck ":name" has been updated.',
    'freed_copies_need_a_place' => ':count× :name will leave the deck. They are reserved for it from :container — where should they go now?',
    'deck_deleted' => 'Deck ":name" has been deleted.',
    'deck_hero_changed' => 'Changed hero image of deck ":name" to ":card".',
    'deck_visibility_public' => 'Deck ":name" is now public - anyone with the link can view it.',
    'deck_visibility_private' => 'Deck ":name" is now private - only you can view it.',
    'deck_state_planned' => 'Deck ":name" is now planned.',
    'deck_state_built' => 'Deck ":name" is now finished.',
    'deck_state_archived' => 'Deck ":name" has been archived.',

    'bracket' => [
        'set_flash' => 'Deck ":name" is now bracket :bracket (:label).',
        'cleared_flash' => 'Deck ":name" no longer names a bracket.',
        'names' => [
            1 => 'Exhibition',
            2 => 'Battlecruiser',
            3 => 'Clash',
            4 => 'High-Power',
            5 => 'Unlimited',
        ],
        'errors' => [
            'no_brackets' => 'This deck\'s format has no brackets.',
        ],
    ],

    'bulk_claim' => [
        'flash' => 'Claims persisted for deck ":name".',
    ],

    'add_all_to_collection' => [
        'flash_success' => 'All cards from deck ":name" have been added to your collection.',
    ],

    'rulebreaker' => [
        'set_flash' => 'Instants and sorceries in ":name" may now also be :color.',
        'cleared_flash' => 'The nominated colour for ":name" has been cleared.',
        'colors' => [
            'W' => 'white',
            'U' => 'blue',
            'B' => 'black',
            'R' => 'red',
            'G' => 'green',
        ],
        'errors' => [
            'no_choice_to_make' => "This deck's commander does not let you nominate a colour.",
            'already_in_identity' => "That colour is already in your commander's color identity — the choice has to add one.",
        ],
    ],
    'collection_mode' => [
        'set_flash' => 'Collection tracking for ":name" is now set to ":mode".',
        'modes' => [
            'A' => 'off',
            'B' => 'implicit',
            'C' => 'explicit',
        ],
    ],

    'assign_stack' => [
        'errors' => [
            'not_owned' => 'This stack does not belong to you.',
            'wrong_printing' => 'This stack is a different printing of the card.',
            'already_claimed' => 'This stack is already claimed by another deck.',
            'held_by_other_deck' => 'This stack is in the deckbox of ":deck".',
        ],
    ],

    'copies' => [
        'errors' => [
            'not_claimed' => "That stack isn't in your collection for this card.",
            'count' => "There aren't that many copies of this card outside your collection.",
            'finish' => "This printing doesn't exist in that finish.",
        ],
    ],

    'companion' => [
        'errors' => [
            'not_allowed_in_format' => 'Companions are not allowed in this format.',
            'not_a_companion' => 'This card is not a companion.',
            'banned_in_format' => 'This companion is banned in this format.',
            'already_commander' => 'This card is already a commander on this deck.',
            'outside_color_identity' => "This companion is outside the commanders' color identity.",
        ],
    ],

    'import' => [
        'default_deck_name' => 'Imported deck',
        'default_deck_name_with_timestamp' => 'Imported deck :timestamp',
        'address' => [
            'unknown_site' => 'cantrip.me cannot load decks from this address. It loads public decks from :sites.',
            'site_refuses' => ':site does not let cantrip.me load its decks. Export the deck there as text, then upload the file or paste the list.',
            'site_refuses_moxfield' => 'Moxfield does not let sites with a deck builder, such as cantrip.me, load its decks. Export the deck on Moxfield instead: choose "Export" → "Copy Plain Text", then paste the list, or save it as a .txt file and upload that.',
            'not_a_deck' => 'This address is not a deck on :site. Copy the address of the deck\'s own page.',
            'not_public' => ':site has no public deck at this address: it is private, deleted or never existed.',
            'no_answer' => ':site did not answer as expected. Try again later, or export the deck there and upload the file.',
            'too_large' => 'The deck :site sent is too large to import.',
            'unreadable' => 'cantrip.me could not read a deck from what :site sent. Export the deck there and upload the file.',
        ],
    ],

    'maybeboard' => [
        'claimed' => 'A card with claimed copies moves to the maybeboard through its menu, which asks where the freed copies go.',
    ],
    'add_refused' => [
        'violates_singleton' => 'This format allows only one copy of this card.',
        'exceeds_max_copies' => 'The deck already has the maximum number of copies of this card.',
        'not_in_pool' => 'This card is not legal in this format.',
        'violates_color_identity' => 'This card is outside the commander\'s color identity.',
    ],

    'combos' => [
        'unavailable' => 'Commander Spellbook did not answer. Please try again later.',
    ],
];
