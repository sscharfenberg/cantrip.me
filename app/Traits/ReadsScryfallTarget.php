<?php

namespace App\Traits;

use Symfony\Component\Console\Exception\InvalidOptionException;

/**
 * The `--target=live|shadow` option of the Scryfall sync sub-commands.
 *
 * Anything but `live` or `shadow` is refused before a table is touched: a
 * typo must not fall back to the live tables, which several sub-commands
 * empty before they refill them.
 */
trait ReadsScryfallTarget
{
    /**
     * Whether the command writes to the `__shadow` tables.
     *
     * @throws InvalidOptionException for any other value than live or shadow
     */
    protected function targetsShadow(): bool
    {
        $target = $this->option('target');
        if (! in_array($target, ['live', 'shadow'], true)) {
            throw new InvalidOptionException("--target must be 'live' or 'shadow', not '".(is_string($target) ? $target : '')."'.");
        }

        return $target === 'shadow';
    }
}
