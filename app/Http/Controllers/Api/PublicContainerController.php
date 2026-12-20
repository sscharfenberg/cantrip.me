<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContainerVisibility;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicApi\PublicContainerResource;
use App\Models\CardStack;
use App\Models\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * `GET /api/v1/containers/{id}`: a public container and its cards as JSON, a page at a time.
 *
 * The same for every token: only a public container answers — a private one, a deleted one, an
 * unknown id and a malformed one all answer 404, the owner's own token included. The container
 * is looked up here rather than through the `{container}` route binding, which lets an owner see
 * their private ones. Its cards come in pages of `per_page` card stacks (at most
 * {@see MAX_PER_PAGE}), ordered by name, set, collector number and id, so a page holds the same
 * cards while the container does. Documented in docs/api.md and on /help/api/containers.
 */
class PublicContainerController extends Controller
{
    /** Why a container id answers 404: the same for every case, so none tells a private container from a missing one. */
    public const string NOT_FOUND = 'No public container with this id.';

    /** Card stacks a page holds when the request names no `per_page`. */
    public const int PER_PAGE = 100;

    /** The most card stacks a page may hold. */
    public const int MAX_PER_PAGE = 500;

    public const string BAD_PAGE = 'page must be a whole number from 1.';

    public const string BAD_PER_PAGE = 'per_page must be a whole number from 1 to 500.';

    public function __invoke(Request $request, string $id): JsonResponse
    {
        abort_unless(Str::isUuid($id), 404, self::NOT_FOUND);
        $page = self::wholeNumber($request->query('page'), 1);
        abort_if($page === null, 422, self::BAD_PAGE);
        $perPage = self::wholeNumber($request->query('per_page'), self::PER_PAGE);
        abort_if($perPage === null || $perPage > self::MAX_PER_PAGE, 422, self::BAD_PER_PAGE);

        $container = Container::query()
            ->whereKey($id)
            ->where('visibility', ContainerVisibility::Public->value)
            ->withCount('cardStacks')
            ->withSum('cardStacks', 'amount')
            ->withMax('cardStacks', 'updated_at')
            ->first();
        abort_if($container === null, 404, self::NOT_FOUND);

        /** @var Collection<int, CardStack> $stacks */
        $stacks = $container->cardStacks()
            ->join('default_cards', 'card_stacks.default_card_id', '=', 'default_cards.id')
            ->leftJoin('sets', 'default_cards.set_id', '=', 'sets.id')
            ->select([
                'card_stacks.id',
                'card_stacks.default_card_id',
                'card_stacks.amount',
                'card_stacks.condition',
                'card_stacks.finish',
                'card_stacks.language',
                'card_stacks.proxy',
                'default_cards.name as card_name',
                'default_cards.oracle_id as card_oracle_id',
                'default_cards.collector_number as card_collector_number',
                'sets.code as card_set_code',
            ])
            ->orderBy('default_cards.name')
            ->orderBy('sets.code')
            ->orderBy('default_cards.collector_number')
            ->orderBy('card_stacks.id')
            ->forPage($page, $perPage)
            ->get();

        return (new PublicContainerResource($container, $stacks))
            ->additional(['meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => (int) $container->card_stacks_count,
                'last_page' => max(1, (int) ceil((int) $container->card_stacks_count / $perPage)),
            ]])
            ->response()
            ->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A query value as a whole number from 1, the default where it is missing; null where it is
     * anything else — a decimal, a sign, an array, a number too long to be meant.
     */
    private static function wholeNumber(mixed $value, int $default): ?int
    {
        if ($value === null) {
            return $default;
        }
        if (! is_string($value) || preg_match('/^[1-9][0-9]{0,5}$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }
}
