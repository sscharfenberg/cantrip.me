<?php

namespace App\Http\Controllers\Collection;

use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\ShowSetCompletionRequest;
use App\Models\Set;
use App\Services\SetCompletionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Set completion: how many of each set's cards the user owns, and which are
 * missing ({@see SetCompletionService}).
 */
class SetCompletionController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Collection/Sets/SetsPage', [
            'sets' => SetCompletionService::setsOf($request->user()),
        ]);
    }

    public function show(ShowSetCompletionRequest $request, Set $set): Response
    {
        return Inertia::render('Collection/Sets/SetPage', SetCompletionService::forSet($request->user(), $set));
    }

    /**
     * The missing cards as a text file, one card per line.
     */
    public function missing(ShowSetCompletionRequest $request, Set $set): HttpResponse
    {
        $view = $request->validated('view', 'set');

        return response(SetCompletionService::missingList($request->user(), $set, $view), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$set->code.'-missing-'.$view.'.txt"',
        ]);
    }
}
