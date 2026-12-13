<?php

namespace App\Http\Controllers\Collection;

use App\Enums\ImportSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\ShowImportRequest;
use App\Http\Requests\Imports\UploadImportFileRequest;
use App\Models\Container;
use App\Services\CardStackService;
use App\Services\ContainerService;
use App\Services\CsvImportService;
use App\Services\ImportFile;
use App\Services\ImportReports;
use App\Services\TempUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ImportController extends Controller
{
    /**
     * Show the CSV import page.
     *
     * When a container is provided via route model binding, it is pre-selected
     * as the import target.
     */
    public function show(ShowImportRequest $request, ?Container $container = null): Response
    {
        if ($container) {
            $container->load('defaultCard.set', 'defaultCard.artist');
            $container->loadSum('cardStacks', 'amount');
            $container->total_price = ContainerService::totalPrice($container, $request->user()->currency);
        }

        $containers = Container::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Collection/Import/CsvImportPage', [
            'container' => $container ? ContainerService::serializeContainer($container) : null,
            'containers' => $containers,
            'maxUploadBytes' => (int) config('cantrip.csv_upload.max_bytes'),
            'allowedTypes' => config('cantrip.csv_upload.allowed_types'),
            'sources' => array_column(ImportSource::cases(), 'value'),
        ]);
    }

    /**
     * Import an upload of this session into the collection.
     *
     * Validates source, container ownership, and the upload, then delegates
     * to CsvImportService. Answers with the report page's address rather
     * than the report: the page submits with `fetch()`, shows the import as
     * done, then visits the report, which a reload shows again
     * ({@see ImportReports}).
     *
     * @throws ValidationException When validation fails or the CSV has missing headers.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'source' => ['required', Rule::enum(ImportSource::class)],
            'container' => ['nullable', 'uuid', Rule::exists(Container::class, 'id')],
            'filename' => ['required', 'string', 'regex:/^[a-f0-9\-]{36}\.csv$/'],
        ]);

        $container = $request->container
            ? CardStackService::resolveOwnedContainer($request->user(), $request->container)
            : null;

        $results = TempUploads::import($request, $request->filename, fn (string $claimed): array => CsvImportService::import(
            $request->user(),
            $claimed,
            ImportSource::from($request->source),
            $container?->id,
        ));

        ImportReports::put($request->user(), ImportReports::COLLECTION, $results + [
            'source' => $request->source,
            'container' => $container ? ['id' => $container->id, 'name' => $container->name] : null,
        ]);

        return response()->json(['redirect' => route('collection.import.report')]);
    }

    /** The report of the user's last collection import, or the import page when there is none. */
    public function report(Request $request): Response|RedirectResponse
    {
        $report = ImportReports::get($request->user(), ImportReports::COLLECTION);
        if ($report === null) {
            return redirect()->route('collection.import');
        }

        return Inertia::render('Collection/Import/ImportReportPage', ['report' => $report]);
    }

    /**
     * Upload an import file to temporary storage and recognise its source.
     *
     * The file must be text and read as a table ({@see ImportFile}); it is
     * stored on the `tmp` disk for this session ({@see TempUploads}). The
     * answer names the stored file, which the client sends back with the
     * import, and the source its headers fit — null when none does, and the
     * user picks it.
     */
    public function upload(UploadImportFileRequest $request): JsonResponse
    {
        $content = $request->content();
        if ($content === null || ! ImportFile::isTable($content)) {
            return response()->json([
                'errors' => ['file' => [__('validation.custom.file.csv_not_parseable')]],
            ], 422);
        }

        return response()->json([
            'filename' => TempUploads::store($request, $content),
            'source' => ImportSource::detect(ImportFile::headers($content))?->value,
        ]);
    }
}
