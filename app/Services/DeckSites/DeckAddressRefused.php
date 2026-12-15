<?php

namespace App\Services\DeckSites;

use App\Enums\DeckSite;
use RuntimeException;

/**
 * A deck address the import cannot load, and why: a site it does not know
 * or that refuses it, a page that is no deck, a deck that is not public,
 * a site that does not answer as expected. {@see message()} says it to the
 * user, in the request's language.
 */
final class DeckAddressRefused extends RuntimeException
{
    public const UNKNOWN_SITE = 'unknown_site';

    public const SITE_REFUSES = 'site_refuses';

    public const NOT_A_DECK = 'not_a_deck';

    public const NOT_PUBLIC = 'not_public';

    public const NO_ANSWER = 'no_answer';

    public const TOO_LARGE = 'too_large';

    public const UNREADABLE = 'unreadable';

    public function __construct(public readonly string $reason, public readonly ?DeckSite $site = null)
    {
        parent::__construct($reason);
    }

    /** What to tell the user: the reason, naming the site and, where it has one, the export to use instead. */
    public function message(): string
    {
        $key = $this->reason === self::SITE_REFUSES && $this->site === DeckSite::Moxfield
            ? 'site_refuses_moxfield'
            : $this->reason;

        return __("decks.import.address.{$key}", [
            'site' => $this->site?->label() ?? '',
            'sites' => implode(', ', DeckSite::readableLabels()),
        ]);
    }
}
