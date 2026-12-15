<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContainerVisibility;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicApi\PublicDeckResource;
use App\Models\Deck;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * `GET /api/v1/decks/{id}`: a public deck as JSON, for other sites.
 *
 * Stateless and the same for every caller: only a public deck answers,
 * whoever asks, its owner included — a private deck, a deleted one, an
 * unknown id and a malformed one all answer 404, as the web routes answer
 * for a deck the requester may not see. The deck is looked up here rather
 * than through the `{deck}` route binding, which lets an owner see their
 * private decks. Documented in docs/api.md and on /help/api.
 */
class PublicDeckController extends Controller
{
    /** Why a deck id answers 404: the same for every case, so none tells a private deck from a missing one. */
    public const NOT_FOUND = 'No public deck with this id.';

    public function __invoke(string $id): JsonResponse
    {
        abort_unless(Str::isUuid($id), 404, self::NOT_FOUND);

        $deck = Deck::query()
            ->whereKey($id)
            ->where('visibility', ContainerVisibility::Public->value)
            ->with([
                'deckCards' => fn ($query) => $query->select(
                    'id', 'deck_id', 'oracle_card_id', 'default_card_id', 'category_id', 'zone', 'role', 'quantity', 'finish', 'proxy', 'updated_at'
                ),
                'deckCards.oracleCard:id,name',
                'deckCards.defaultCard:id,set_id,collector_number',
                'deckCards.defaultCard.set:id,code',
                'categories:id,deck_id,name',
            ])
            ->first();
        abort_if($deck === null, 404, self::NOT_FOUND);

        return (new PublicDeckResource($deck))
            ->response()
            ->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
