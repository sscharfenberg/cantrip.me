<?php

namespace App\Http\Controllers\Decks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Decks\History\ShowDeckHistoryRequest;
use App\Models\Deck;
use App\Services\DeckHistory\DeckHistoryService;
use Illuminate\Http\JsonResponse;

/**
 * The deck history panel's pages, loaded when it opens and as it scrolls.
 */
class DeckHistoryController extends Controller
{
    public function index(ShowDeckHistoryRequest $request, Deck $deck): JsonResponse
    {
        return response()->json(DeckHistoryService::page(
            $deck,
            $request->integer('before') ?: null,
            (bool) $request->user()?->collection_integration_enabled,
        ));
    }
}
