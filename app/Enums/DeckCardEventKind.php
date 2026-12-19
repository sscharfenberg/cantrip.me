<?php

namespace App\Enums;

/**
 * What one entry of a deck's history says (DeckHistoryService).
 */
enum DeckCardEventKind: string
{
    /** Copies added (positive quantity) or removed (negative) in one zone (`details.zone`). */
    case Quantity = 'quantity';

    /** Copies moved from one zone to another (`details.from`, `details.to`). */
    case Zone = 'zone';

    /** Copies switched to another printing (`details.from`/`to`: set code and collector number). */
    case Printing = 'printing';

    /** The plan of copies changed (`details.from`/`to`: finish, language, proxy). */
    case Plan = 'plan';

    /** Copies moved to another group within their zone (`details.from`/`to`: the group's name or null). */
    case Group = 'group';

    /** Copies claimed (positive quantity) or freed (negative) from the collection. */
    case Claims = 'claims';

    /** A command-zone slot changed hands (`details.role`, `details.from` — the card that held it). */
    case Role = 'role';

    /** The deck was made — from the form, an import or a copy (`details.source`, `details.from`). */
    case Created = 'created';
}
