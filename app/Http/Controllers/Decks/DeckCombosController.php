<?php

namespace App\Http\Controllers\Decks;

use App\Http\Controllers\Controller;
use App\Models\Deck;
use App\Services\CommanderSpellbook\CommanderSpellbookUnavailable;
use App\Services\CommanderSpellbook\DeckCombosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * The deck page's combo section (`GET /api/decks/{deck}/combos`), loaded when
 * it opens: for anyone who may see the deck — its route binding answers 404
 * to everyone else — whatever its format.
 */
class DeckCombosController extends Controller
{
    public function index(Request $request, Deck $deck, DeckCombosService $combos): JsonResponse
    {
        try {
            return response()->json($combos->combosFor($deck, $request->user()));
        } catch (CommanderSpellbookUnavailable $unavailable) {
            Log::warning('Combo lookup failed: '.$unavailable->getMessage(), ['deck' => $deck->id]);

            return response()->json(['message' => __('decks.combos.unavailable')], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }
}
