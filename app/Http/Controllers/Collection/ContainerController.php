<?php

namespace App\Http\Controllers\Collection;

use App\Enums\ContainerType;
use App\Enums\ContainerVisibility;
use App\Enums\Locale;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\ContainerQrSvgRequest;
use App\Http\Requests\Collection\DeleteContainerRequest;
use App\Http\Requests\Collection\EditContainerRequest;
use App\Http\Requests\Collection\GenerateContainerQrRequest;
use App\Http\Requests\Collection\GenerateContainerQrSheetRequest;
use App\Http\Requests\Collection\PruneContainerRequest;
use App\Http\Requests\Collection\ShowContainerRequest;
use App\Http\Requests\Collection\UpdateContainerRequest;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\DefaultCard;
use App\Services\CardSearchFilters;
use App\Services\CardSearchParser;
use App\Services\CardStackClaimService;
use App\Services\CardStackFilterService;
use App\Services\ContainerService;
use App\Services\DataTableService;
use App\Services\FoldedSearch;
use App\Services\QrCodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContainerController extends Controller
{
    /**
     * Display the containers list.
     *
     * Renders the "Listcontainers" page
     * with the current request context.
     */
    public function list(Request $request): Response
    {
        $containers = $request->user()->containers()
            ->with('defaultCard.set', 'defaultCard.artist')
            ->withSum('cardStacks', 'amount')
            ->addSelect([
                'total_price' => ContainerService::totalPriceSubquery($request->user()->currency),
            ])
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('Collection/Containers/ContainersPage', [
            'containerTypes' => array_column(ContainerType::cases(), 'value'),
            'containersMax' => Container::MAX_CONTAINERS,
            'containersAmount' => $containers->count(),
            'canCreateNewContainer' => $containers->count() < Container::MAX_CONTAINERS,
            'containers' => $containers->map(fn ($c) => ContainerService::serializeContainer($c)),
        ]);
    }

    /**
     * Display the "new container" page.
     *
     * Renders the "new container" form
     * with the current request context.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('Collection/Container/ContainerFormPage', [
            'containerTypes' => array_column(ContainerType::cases(), 'value'),
            'nameMax' => Container::NAME_MAX,
            'descriptionMax' => Container::DESCRIPTION_MAX,
            'customTypeMax' => Container::CUSTOM_TYPE_MAX,
        ]);
    }

    /**
     * Validate and store a newly created container.
     *
     * Wraps validation in a precognitive block so the frontend can perform
     * real-time field validation without triggering the actual store.
     * `other_type` is only required when `type` is set to "other".
     */
    public function store(Request $request): RedirectResponse
    {
        precognitive(function () use ($request) {
            $request->validate([
                'container_name' => ['required', 'string', 'max:'.Container::NAME_MAX],
                'container_description' => ['max:'.Container::DESCRIPTION_MAX],
                'container_type' => ['required', 'string', Rule::enum(ContainerType::class)],
                'container_type_other' => ['required_if:container_type,other', 'string', 'max:'.Container::CUSTOM_TYPE_MAX],
                'container_image' => ['nullable', 'uuid', Rule::exists(DefaultCard::class, 'id')],
                'container_visibility' => ['nullable', 'string', Rule::enum(ContainerVisibility::class)],
            ]);
        });

        $container = ContainerService::createContainer($request->user(), $request->only([
            'container_name', 'container_description', 'container_type', 'container_type_other', 'container_image', 'container_visibility',
        ]));

        $request->session()->flash('message', __('collection.container_created', ['name' => $container->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('containers'));
    }

    /**
     * Display the "edit container" page.
     *
     * Loads the container with its default card and set so the form can be
     * pre-populated.
     */
    public function edit(EditContainerRequest $request, Container $container): Response
    {
        $container->load('defaultCard.set', 'defaultCard.artist');

        return Inertia::render('Collection/Container/ContainerFormPage', [
            'containerTypes' => array_column(ContainerType::cases(), 'value'),
            'nameMax' => Container::NAME_MAX,
            'descriptionMax' => Container::DESCRIPTION_MAX,
            'customTypeMax' => Container::CUSTOM_TYPE_MAX,
            'container' => ContainerService::serializeContainer($container),
        ]);
    }

    /**
     * Validate and update an existing container.
     *
     * Validation is identical to store and wrapped in a precognitive block
     * for real-time field feedback. Ownership is enforced by
     * {@see UpdateContainerRequest::authorize}.
     */
    public function update(UpdateContainerRequest $request, Container $container): RedirectResponse
    {
        precognitive(function () use ($request) {
            $request->validate([
                'container_name' => ['required', 'string', 'max:'.Container::NAME_MAX],
                'container_description' => ['max:'.Container::DESCRIPTION_MAX],
                'container_type' => ['required', 'string', Rule::enum(ContainerType::class)],
                'container_type_other' => ['required_if:container_type,other', 'string', 'max:'.Container::CUSTOM_TYPE_MAX],
                'container_image' => ['nullable', 'uuid', Rule::exists(DefaultCard::class, 'id')],
                'container_visibility' => ['nullable', 'string', Rule::enum(ContainerVisibility::class)],
            ]);
        });

        ContainerService::updateContainer($request->user(), $container, $request->only([
            'container_name', 'container_description', 'container_type', 'container_type_other', 'container_image', 'container_visibility',
        ]));

        $request->session()->flash('message', __('collection.container_updated', ['name' => $container->name]));
        $request->session()->flash('type', 'success');

        return redirect(route('container.show', $container));
    }

    /**
     * Persist a new sort order for the user's containers.
     *
     * Expects `order`: an array of container UUIDs in the desired order.
     * Only IDs that belong to the authenticated user are accepted —
     * any unknown or foreign IDs are silently ignored.
     */
    public function reorder(Request $request): JsonResponse
    {
        $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['uuid'],
        ]);

        ContainerService::reorder($request->user(), $request->order);

        return response()->json(['ok' => true]);
    }

    /**
     * Delete a container.
     *
     * Ownership is enforced by {@see DeleteContainerRequest::authorize}.
     * Redirects back to the containers list with a success flash message.
     */
    public function destroy(DeleteContainerRequest $request, Container $container): RedirectResponse
    {
        $name = ContainerService::deleteContainer($request->user(), $container);

        $request->session()->flash('message', __('collection.container_deleted', ['name' => $name]));
        $request->session()->flash('type', 'success');

        return redirect(route('containers'));
    }

    /**
     * Delete all card stacks from a container.
     *
     * Ownership is enforced by {@see PruneContainerRequest::authorize}.
     * Redirects back to the container page with a success flash message.
     */
    public function prune(PruneContainerRequest $request, Container $container): RedirectResponse
    {
        $result = ContainerService::pruneContainer($request->user(), $container);

        $request->session()->flash('message', __('collection.container_pruned', [
            'count' => $result['count'],
            'name' => $result['name'],
        ]));
        $request->session()->flash('type', 'success');

        return redirect(route('container.show', $container));
    }

    /**
     * Display a single container's detail page.
     *
     * This route is publicly accessible (outside the auth middleware group).
     * - Owner: full page with management actions.
     * - Non-owner + public visibility: read-only view.
     * - Non-owner + private visibility: 404 (existence-hiding) — see
     *   {@see ShowContainerRequest::failedAuthorization}.
     */
    public function show(ShowContainerRequest $request, Container $container): Response
    {
        $isOwner = $request->user()?->id === $container->user_id;

        $currency = $request->user()?->currency
            ?? Locale::from(app()->getLocale())->defaultCurrency();

        $container->load('defaultCard.set', 'defaultCard.artist');
        $container->loadSum('cardStacks', 'amount');

        $container->total_price = ContainerService::totalPrice($container, $currency);

        $unitPriceSql = ContainerService::unitPriceSql($currency);

        $query = $container->cardStacks()
            ->join('default_cards', 'card_stacks.default_card_id', '=', 'default_cards.id')
            ->leftJoin('sets', 'default_cards.set_id', '=', 'sets.id')
            ->select([
                'card_stacks.*',
                'default_cards.name as card_name',
                'default_cards.flavor_name',
                'default_cards.collector_number',
                'default_cards.art_crop',
                'default_cards.card_image_0',
                'sets.name as set_name',
                'sets.code as set_code',
                'sets.path as set_path',
            ])
            ->selectRaw("COALESCE({$unitPriceSql}, 0) as unit_price")
            ->selectRaw("COALESCE(card_stacks.amount * ({$unitPriceSql}), 0) as stack_price")
            // Phase 2.5: same correlated claim-count subquery as
            // CollectionController::list — drives the new "Claimed"
            // column's sort.
            ->selectRaw('(SELECT COUNT(*) FROM deck_card_card_stack WHERE deck_card_card_stack.card_stack_id = card_stacks.id) as claim_count');

        // The claim filter is owner-only for the same reason the claims
        // payload below is: it would tell a visitor which stacks the
        // owner's (possibly private) decks hold.
        $filters = CardStackFilterService::fromRequest($request, withContainer: false, withClaims: $isOwner);
        CardStackFilterService::apply($query, $filters, $currency);

        $table = DataTableService::buildResponse(
            query: $query,
            request: $request,
            // Sorting by claims would order a visitor's view by what the
            // owner's decks hold, so only the owner gets that column.
            sortable: array_values(array_filter(
                ['name', 'set_name', 'collector_number', 'amount', 'condition', 'language', 'finish', 'price', 'total_price', 'updated_at', 'claims'],
                fn (string $column) => $isOwner || $column !== 'claims',
            )),
            sortColumnMap: [
                'name' => 'default_cards.name',
                'set_name' => 'sets.name',
                'collector_number' => 'default_cards.collector_number',
                'price' => 'unit_price',
                'total_price' => 'stack_price',
                'updated_at' => 'card_stacks.updated_at',
                'claims' => 'claim_count',
            ],
            defaultSort: 'updated_at',
            searchCallback: function ($q, $search) {
                $parsed = CardSearchParser::parse($search);

                if (! $parsed) {
                    return;
                }

                if ($parsed['set_code']) {
                    $q->where('sets.code', $parsed['set_code']);
                }

                if ($parsed['collector_number']) {
                    FoldedSearch::whereEqualsIgnoringCase($q, 'default_cards.collector_number', $parsed['collector_number']);
                }

                CardSearchFilters::apply($q, $parsed['filters'], 'default_cards.oracle_id', 'default_cards');

                foreach ($parsed['name_segments'] as $segment) {
                    $q->where(function ($q) use ($segment) {
                        FoldedSearch::whereContains($q, 'default_cards.name', $segment);
                        FoldedSearch::orWhereContains($q, 'default_cards.flavor_name', $segment);
                        FoldedSearch::orWhereContains($q, 'sets.name', $segment);
                    });
                }
            },
            rowMapper: function ($stack) {
                return [
                    'id' => $stack->id,
                    'name' => $stack->card_name,
                    'flavor_name' => $stack->flavor_name,
                    'set_name' => $stack->set_name,
                    'set_code' => $stack->set_code,
                    'set_path' => $stack->set_path,
                    'collector_number' => $stack->collector_number,
                    'amount' => $stack->amount,
                    'condition' => $stack->condition?->value,
                    'finish' => $stack->finish?->label(),
                    'language' => $stack->language?->value ?? 'en',
                    'art_crop' => $stack->art_crop,
                    'card_image_0' => $stack->card_image_0,
                    'price' => (float) ($stack->unit_price ?? 0),
                    'total_price' => (float) ($stack->stack_price ?? 0),
                    'proxy' => (bool) $stack->proxy,
                    'created_at' => $stack->created_at?->toIso8601String(),
                    'updated_at' => $stack->updated_at?->toIso8601String(),
                ];
            },
            defaultDirection: 'desc',
            filters: $filters,
        );

        // Phase 2.5: hydrate per-row deck claims for the owner only.
        // Non-owners viewing a public container don't see the
        // "Claimed" column on the frontend anyway — and even if they
        // did, the deck names belong to the *owner's* private deck
        // list (some of which may not be public), so we shouldn't
        // ship them to a foreign viewer. Owners get the same
        // one-batched-query treatment as `CollectionController::list`.
        $claimsByStack = $isOwner
            ? CardStackClaimService::bulkClaimsForStacks(array_column($table['rows'], 'id'))
            : [];
        foreach ($table['rows'] as &$row) {
            $row['claims'] = $claimsByStack[$row['id']] ?? [];
        }
        unset($row);

        $props = [
            'container' => ContainerService::serializeContainer($container),
            'table' => $table,
            'filterOptions' => CardStackFilterService::options(
                CardStack::query()->where('card_stacks.container_id', $container->id),
                containersOf: null,
                withClaims: $isOwner,
            ),
            'isOwner' => $isOwner,
        ];

        if ($isOwner) {
            $props['containers'] = Container::query()
                ->where('user_id', $request->user()->id)
                ->where('id', '!=', $container->id)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        $response = Inertia::render('Collection/Container/ContainerPage', $props);

        // Per-page OpenGraph metadata for public containers. Scrapers
        // don't execute JS and can only fetch publicly-reachable URLs,
        // so the static defaults stay in place for private containers.
        // Description is English-only — OG scrapers have no locale
        // context, so one language is more consistent than picking the
        // (unrelated) viewer/server locale.
        if ($container->visibility === ContainerVisibility::Public) {
            $cardCount = (int) $container->card_stacks_sum_amount;
            $type = ucfirst($container->type->value);
            $response->withViewData([
                'ogTitle' => "{$container->name} – cantrip.me",
                'ogDescription' => "{$type} with {$cardCount} cards on cantrip.me.",
            ]);
        }

        return $response;
    }

    /**
     * Display the QR code generation page.
     *
     * When a container is provided via route model binding, it is pre-selected
     * and ownership is verified. Otherwise the user can pick from all their
     * containers.
     *
     * @param  Container|null  $container  Pre-selected container, or null when accessed without an ID.
     */
    public function generateQr(GenerateContainerQrRequest $request, ?Container $container = null): Response
    {
        $containers = Container::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Collection/Container/ContainerQrCode', [
            'container' => $container ? ContainerService::serializeContainer($container) : null,
            'containers' => $containers,
        ]);
    }

    /**
     * Generate a QR code SVG for a container's detail page.
     *
     * Returns the SVG markup as JSON so the frontend can embed it inline.
     */
    public function qrSvg(ContainerQrSvgRequest $request, Container $container): JsonResponse
    {
        $url = route('container.show', $container);
        $svg = QrCodeService::generateSvg($url);

        return response()->json(['svg' => $svg]);
    }

    /**
     * Picker page for the printable QR sticker sheet.
     *
     * Lists every container the user owns so they can tick the ones they
     * want on the sheet, then hits the PDF endpoint with the selected ids
     * in the query string.
     */
    public function qrSheet(Request $request): Response
    {
        $containers = $request->user()->containers()
            ->with('defaultCard.set', 'defaultCard.artist')
            ->withSum('cardStacks', 'amount')
            ->addSelect([
                'total_price' => ContainerService::totalPriceSubquery($request->user()->currency),
            ])
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('Collection/Container/ContainerQrSheet', [
            'containers' => $containers->map(fn ($c) => ContainerService::serializeContainer($c)),
        ]);
    }

    /**
     * Stream a printable A4 PDF with QR stickers for the selected containers.
     *
     * 9-up layout (3×3), 60×60 mm QR + 10 mm label band per sticker,
     * 5 mm gutters, red cut lines, corner crop marks. dompdf renders the
     * blade template at `views/pdf/container-qr-sheet.blade.php`.
     */
    public function qrSheetPdf(GenerateContainerQrSheetRequest $request): HttpResponse
    {
        $containers = Container::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('id', $request->input('ids'))
            ->orderBy('sort_order')
            ->get(['id', 'name', 'type', 'custom_type']);

        // Generate one labelled SVG per container up front so the blade
        // template stays presentational — no service calls inside the
        // view loop. The container's name is baked directly onto the QR
        // via generateSvgWithLabel(), so the cut sticker stays self-
        // identifying once applied to a binder. The QR uses ECC level H
        // (≈30% redundancy) so the white caption rect doesn't break
        // scanning. Names are hard-capped at 26 visible chars (incl.
        // ellipsis) to keep captions legible at the sticker's 60mm
        // width; longer names get ellipsised, slightly-shorter ones may
        // still trigger the font-shrink fallback in generateSvgWithLabel.
        $tiles = $containers->map(function (Container $container) {
            $typeLabel = $container->type === ContainerType::Other && $container->custom_type
                ? $container->custom_type
                : __('enums.container_type.'.$container->type->value);

            $caption = $container->name;
            if (mb_strlen($caption) > 26) {
                $caption = mb_substr($caption, 0, 25).'…';
            }

            return [
                'name' => $container->name,
                'type_label' => $typeLabel,
                'svg' => QrCodeService::generateSvgWithLabel(route('container.show', $container), $caption, 600),
            ];
        });

        $pdf = Pdf::loadView('pdf.container-qr-sheet', [
            'tiles' => $tiles,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('container-qr-sheet.pdf');
    }
}
