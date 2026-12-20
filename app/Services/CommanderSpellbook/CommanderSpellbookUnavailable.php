<?php

namespace App\Services\CommanderSpellbook;

use RuntimeException;

/**
 * Commander Spellbook did not answer the combo lookup as expected: no
 * connection, an error status (a 429 among them), or an answer that is not
 * the shape its API documents. The deck page says so and lets the user try
 * again; nothing is cached.
 */
final class CommanderSpellbookUnavailable extends RuntimeException {}
