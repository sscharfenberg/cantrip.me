<?php

namespace App\Http\Controllers\Api;

use App\Enums\CardFormat;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CommandZoneSearchRequest;
use App\Services\CardSearchParser;
use App\Services\CommandZoneService;
use Illuminate\Http\JsonResponse;

class CommanderController extends Controller
{
    /**
     * Search for cards that can be a commander.
     *
     * A card qualifies when at least one of its faces is either:
     *  - a legendary creature (type_line contains "Legendary" and has power + toughness), or
     *  - has "can be your commander" in its oracle text.
     *
     * Supports "set:xxx" and "number:xxx" tokens via CardSearchParser.
     *
     * Required query parameters:
     *  - `format=<key>` — CardFormat enum value; filters to cards legal/restricted in this format.
     *
     * Optional query parameters:
     *  - `rule0=1`              — skip commander-legality filters (any oracle card matches).
     *  - `partner=1`            — restrict to cards with the Partner keyword.
     *  - `friends_forever=1`    — restrict to cards with "Friends forever".
     *  - `doctors_companion=1`  — restrict to cards with "Doctor's companion".
     *  - `time_lord_doctor=1`   — restrict to Time Lord Doctors (a Doctor's companion's partner).
     *  - `background=1`         — restrict to cards with the Background subtype.
     *  - `partner_type=<type>`  — restrict to cards with "Partner—<type>" (e.g. "Survivors").
     *  - `exclude=<uuid>`       — exclude a specific oracle card (e.g. the already-selected commander).
     *
     * When a companion filter is active (`friends_forever`, `doctors_companion`,
     * `time_lord_doctor` or `partner_type`), the `q` parameter may be omitted to list all matching
     * cards — these pools are small enough to display without a search query.
     */
    public function search(CommandZoneSearchRequest $request): JsonResponse
    {
        $format = CardFormat::tryFrom($request->query('format', ''));

        if (! $format) {
            return response()->json([]);
        }

        $filters = [
            'rule0' => $request->boolean('rule0'),
            'partner' => $request->boolean('partner'),
            'friends_forever' => $request->boolean('friends_forever'),
            'doctors_companion' => $request->boolean('doctors_companion'),
            'time_lord_doctor' => $request->boolean('time_lord_doctor'),
            'background' => $request->boolean('background'),
            'partner_type' => $request->query('partner_type'),
            'exclude' => $request->query('exclude'),
        ];

        $hasCompanionFilter = $filters['friends_forever']
            || $filters['doctors_companion']
            || $filters['time_lord_doctor']
            || $filters['partner_type'];

        $parsed = CardSearchParser::parseQuery($request->query('q'));

        // Allow empty query when a small-pool companion filter narrows the results.
        if (! $parsed && ! $hasCompanionFilter) {
            return response()->json([]);
        }

        $parsed ??= [
            'name_segments' => [],
            'normalized_name_segments' => [],
            'set_code' => null,
            'collector_number' => null,
            'filters' => [],
        ];

        return response()->json(CommandZoneService::searchCommanders($format, $parsed, $filters));
    }

    /**
     * Search for Oathbreaker command-zone cards (planeswalker or signature spell).
     *
     * Required query parameters:
     *  - `format=<key>` — CardFormat enum value.
     *  - `type=planeswalker|spell` — which slot to search for.
     *
     * Optional query parameters:
     *  - `q=<query>`      — search query (supports "set:xxx" and "number:xxx" tokens).
     *  - `ci=<letters>`   — planeswalker's color identity for spell filtering (e.g. "WUB").
     *  - `rule0=1`        — skip legality filters.
     *  - `exclude=<uuid>` — exclude a specific oracle card.
     *  - `partner_of=<uuid>` — with `type=planeswalker`: the partner step —
     *    only planeswalkers that may share the command zone with this
     *    Oathbreaker, never with Rule 0. `q` may be omitted to list them all.
     */
    public function searchOathbreaker(CommandZoneSearchRequest $request): JsonResponse
    {
        $format = CardFormat::tryFrom($request->query('format', ''));

        if (! $format) {
            return response()->json([]);
        }

        $type = $request->query('type', '');

        if (! in_array($type, ['planeswalker', 'spell'], true)) {
            return response()->json([]);
        }

        $parsed = CardSearchParser::parseQuery($request->query('q'));
        $partnerOf = $request->query('partner_of');
        $partnerOf = is_string($partnerOf) && $partnerOf !== '' ? $partnerOf : null;

        if (! $parsed && $partnerOf === null) {
            return response()->json([]);
        }

        // The oathbreaker's colour identity. Sent empty for a colourless one,
        // which the empty-string middleware turns into null — still a filter
        // (colourless spells only), unlike a request without `ci` at all.
        $colorIdentity = $request->has('ci')
            ? preg_replace('/[^WUBRG]/', '', strtoupper(is_string($request->query('ci')) ? $request->query('ci') : ''))
            : null;

        return response()->json(
            CommandZoneService::searchOathbreaker(
                $format,
                $parsed,
                $type,
                $colorIdentity,
                $request->boolean('rule0'),
                $request->query('exclude'),
                $partnerOf,
            )
        );
    }
}
