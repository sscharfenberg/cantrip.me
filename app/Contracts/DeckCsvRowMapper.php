<?php

namespace App\Contracts;

use App\Http\Controllers\HelpController;

/**
 * Contract for source-specific deck CSV row mappers.
 *
 * Each implementation handles one deck-export source format
 * (cantrip.me, Archidekt) and normalises raw CSV values to the canonical
 * shape the deck importer consumes. The card-scanner apps' deck exports
 * are read as deck lists instead (`DeckTableList`).
 *
 * Distinct from {@see CsvRowMapper} (collection-side): collection rows
 * map to card-stack columns (amount/condition/finish/language); deck
 * rows map to deck_cards columns (quantity/zone/category) plus the
 * command-zone role: commander, partner, the signature spells or companion.
 */
interface DeckCsvRowMapper
{
    /**
     * Column headers required by this mapper (lowercase). Headers in
     * the file that aren't required are tolerated; missing required
     * headers cause the import to abort with a validation error.
     *
     * @return array<string>
     */
    public function requiredHeaders(): array;

    /**
     * Every column this mapper reads, the required ones included, and what
     * each becomes: lower case header => field. The fields are `quantity`,
     * `name`, `set_code`, `set_name`, `number`, `scryfall_id`, `language`,
     * `condition`, `finish`, `finish_note`, `proxy`, `container`, `role`,
     * `zone`, `category`, `category_zone`, `partner` and `claims`; the
     * import help page names each ({@see HelpController::import()}), and
     * `ImportColumnsTest` holds the list to what {@see mapRow()} reads.
     *
     * @return array<string, string>
     */
    public function readColumns(): array;

    /**
     * Map a raw CSV row to a normalised deck-import shape, or null to
     * skip a row that should not contribute to the deck (zero quantity,
     * unparseable, etc.).
     *
     * `finish` (a label), `language` and `proxy` are the deck card's plan
     * for its copies; null or absent leaves the deck's default. `set_name`
     * names the set where the app writes no code.
     *
     * @param  array<string, string>  $row  Keyed by lowercase header name.
     * @return array{
     *     role: 'card'|'commander'|'partner'|'signature_spell'|'partner_signature_spell'|'companion',
     *     scryfall_id: ?string,
     *     set_code: string,
     *     set_name?: string,
     *     collector_number: string,
     *     name: string,
     *     quantity: int,
     *     zone: 'main'|'side',
     *     category: ?string,
     *     is_partner: bool,
     *     card_stack_ids: array<int, string>,
     *     finish?: ?string,
     *     language?: ?string,
     *     proxy?: ?bool,
     * }|null
     */
    public function mapRow(array $row): ?array;
}
