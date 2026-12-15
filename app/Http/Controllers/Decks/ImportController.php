<?php

namespace App\Http\Controllers\Decks;

use App\Enums\CardFormat;
use App\Enums\DeckImportSource;
use App\Enums\DeckSite;
use App\Http\Controllers\Controller;
use App\Http\Requests\Decks\LoadDeckAddressRequest;
use App\Http\Requests\Decks\ParseDeckListRequest;
use App\Http\Requests\Decks\ShowDeckImportRequest;
use App\Http\Requests\Decks\StoreDeckImportRequest;
use App\Http\Requests\Imports\UploadImportFileRequest;
use App\Models\Deck;
use App\Models\User;
use App\Services\DeckCsvImportService;
use App\Services\DeckList\DeckListParser;
use App\Services\DeckList\DeckTableList;
use App\Services\DeckSites\DeckAddress;
use App\Services\DeckSites\DeckAddressRefused;
use App\Services\DeckSites\DeckSiteReader;
use App\Services\ImportFile;
use App\Services\ImportReports;
use App\Services\TempUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ImportController extends Controller
{
    /**
     * Show the deck CSV import page.
     *
     * The route is deck-agnostic ({@see /decks/import}): every import
     * mints a fresh deck in the format picked on the form.
     */
    public function show(ShowDeckImportRequest $request): Response
    {
        return Inertia::render('Deck/Import/FileImportPage', [
            'maxUploadBytes' => (int) config('cantrip.csv_upload.max_bytes'),
            'allowedTypes' => config('cantrip.csv_upload.allowed_types'),
            'sources' => array_column(DeckImportSource::cases(), 'value'),
            'formats' => array_column(CardFormat::cases(), 'value'),
            'nameMax' => Deck::NAME_MAX,
            'deckSites' => DeckSite::readableLabels(),
        ]);
    }

    /**
     * Import an uploaded deck CSV into a new deck.
     *
     * Both source paths (cantrip + Archidekt) mint a brand-new deck
     * with the chosen format, then hand off to
     * {@see DeckCsvImportService::import} which walks the CSV. The
     * deck's final name is resolved after import so commander-based
     * auto-naming has access to the just-inserted commander rows.
     * Answers with the report page's address rather than the report:
     * the page submits with `fetch()`, shows the import as done, then
     * visits the report, which a reload shows again ({@see ImportReports}).
     *
     * @throws ValidationException When the upload doesn't exist on the
     *                             tmp disk or the CSV is unparseable /
     *                             missing required headers.
     */
    public function store(StoreDeckImportRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $source = DeckImportSource::from($validated['source']);
        $userSuppliedName = isset($validated['deck_name'])
            ? trim($validated['deck_name'])
            : '';

        // Wrap the deck creation, the CSV walk, and the final name update
        // in a single transaction so a header / parser failure can't leave
        // an empty placeholder deck behind. The inner transaction inside
        // DeckCsvImportService::import becomes a savepoint, and any
        // exception bubbling out of import() rolls everything back.
        [$targetDeck, $results] = TempUploads::import($request, $validated['filename'], fn (string $claimed): array => DB::transaction(function () use ($request, $validated, $claimed, $source, $userSuppliedName) {
            $deck = self::createBlankDeck($request->user(), $validated['format']);

            $results = DeckCsvImportService::import(
                $deck,
                $claimed,
                $source,
            );

            $finalName = $userSuppliedName !== ''
                ? $userSuppliedName
                : self::resolveAutoName($deck);
            $deck->update(['name' => $finalName]);

            return [$deck, $results];
        }));

        ImportReports::put($request->user(), ImportReports::DECK, $results + [
            'source' => $source->value,
            'deck' => [
                'id' => $targetDeck->id,
                'name' => $targetDeck->name,
            ],
        ]);

        return response()->json(['redirect' => route('decks.import.report')]);
    }

    /** The report of the user's last deck file import, or the import page when there is none. */
    public function report(Request $request): Response|RedirectResponse
    {
        $report = ImportReports::get($request->user(), ImportReports::DECK);
        if ($report === null) {
            return redirect()->route('decks.import');
        }

        return Inertia::render('Deck/Import/ImportReportPage', ['report' => $report]);
    }

    /**
     * Upload a deck file to temporary storage and recognise what it is.
     *
     * A table whose headers fit a deck source is that source's CSV. A text
     * whose lines mostly start with a quantity is a deck list, even where its
     * card names hold commas. Any other table with a count and a card name
     * column — the card-scanner apps' deck exports — is stored as the deck
     * list it amounts to ({@see DeckTableList}), naming the app and, for a
     * Deckbox export without Scryfall ids, a hint; a table without them is a
     * CSV of unknown source, which the user names. Any other text the list
     * parser reads cards from is a deck list too, as on the paste page. A
     * deck list goes through the list import's review and is held to its
     * limits ({@see ParseDeckListRequest::limitError()}). The answer suggests
     * a format where the file marks one — a commander, a signature spell.
     */
    public function upload(UploadImportFileRequest $request): JsonResponse
    {
        $content = $request->content();
        if ($content === null) {
            return self::refuseUpload(__('validation.custom.file.not_importable'));
        }

        $source = DeckImportSource::detect(ImportFile::headers($content));
        $app = null;
        $hint = null;
        $table = $source === null && ! ImportFile::isDeckList($content) && ImportFile::isTable($content);
        $list = $table ? DeckTableList::convert($content) : null;
        if ($list !== null) {
            ['text' => $content, 'app' => $app, 'hint' => $hint] = $list;
        }

        if ($source !== null) {
            $kind = 'csv';
            $format = DeckCsvImportService::suggestFormat($content, $source);
        } elseif ($table && $list === null) {
            $kind = 'csv';
            $format = null;
        } else {
            $error = ParseDeckListRequest::limitError($content);
            if ($error !== null) {
                return self::refuseUpload($error);
            }
            $parsed = DeckListParser::parse($content);
            if ($parsed['lines'] === []) {
                return self::refuseUpload(__('validation.custom.file.not_importable'));
            }
            $kind = 'list';
            $format = DeckListParser::suggestedFormat($parsed);
        }

        return response()->json([
            'filename' => TempUploads::store($request, $content),
            'kind' => $kind,
            'source' => $source?->value,
            'format' => $format?->value,
            'app' => $app,
            'hint' => $hint,
        ]);
    }

    /**
     * Load a public deck from its address on a deck-building site, in place
     * of an upload: the site's export is read as a deck list
     * ({@see DeckSiteReader}) and stored like an uploaded one, and the
     * answer is the upload's, naming the site and the deck's name. The list
     * goes through the list import's review, held to its limits. An address
     * of a site the import does not read, of a page that is no deck, of a
     * deck that is not public, is refused on `address` with the reason.
     */
    public function address(LoadDeckAddressRequest $request): JsonResponse
    {
        try {
            $address = DeckAddress::recognise((string) $request->validated('address'));
            $deck = DeckSiteReader::read($address);
        } catch (DeckAddressRefused $refused) {
            return self::refuseUpload($refused->message(), 'address');
        }

        $error = ParseDeckListRequest::limitError($deck['text']);
        if ($error !== null) {
            return self::refuseUpload($error, 'address');
        }
        $parsed = DeckListParser::parse($deck['text']);
        if ($parsed['lines'] === []) {
            return self::refuseUpload((new DeckAddressRefused(DeckAddressRefused::UNREADABLE, $address->site))->message(), 'address');
        }

        return response()->json([
            'filename' => TempUploads::store($request, $deck['text']),
            'kind' => 'list',
            'source' => null,
            'format' => ($deck['format'] ?? DeckListParser::suggestedFormat($parsed))?->value,
            'app' => null,
            'hint' => null,
            'site' => $address->site->value,
            'name' => $deck['name'],
        ]);
    }

    /** The upload's 422, shaped like a validation error on `file` (or on `address`, for a deck's address). */
    private static function refuseUpload(string $message, string $field = 'file'): JsonResponse
    {
        return response()->json(['errors' => [$field => [$message]]], 422);
    }

    /**
     * Create a brand-new empty deck to receive the import.
     *
     * Minted directly via Eloquent rather than {@see DeckService::createDeck},
     * because that service enforces "format X requires a commander" —
     * for an import, the commanders (if any) arrive *after* the deck
     * is created, when the import service walks the CSV. The name is
     * a placeholder; {@see store} replaces it once the import is done.
     */
    private static function createBlankDeck(User $user, string $format): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => __('decks.import.default_deck_name'),
            'format' => CardFormat::from($format),
            'colors' => null,
            'bracket' => null,
        ]);
    }

    /**
     * Resolve the deck's auto-name when the user didn't supply one.
     *
     * For commander-like formats: the name of the first non-partner
     * commander on the deck (Atraxa for partners, the planeswalker for
     * Oathbreaker, etc.). Falls back to the timestamped default when
     * the import didn't yield a primary commander.
     *
     * For all other formats: "Imported Deck {locale-formatted now()}".
     */
    private static function resolveAutoName(Deck $deck): string
    {
        if ($deck->format->rules()->requiresCommander()) {
            $primaryCommanderName = DB::table('deck_cards')
                ->join('oracle_cards', 'oracle_cards.id', '=', 'deck_cards.oracle_card_id')
                ->where('deck_cards.deck_id', $deck->id)
                ->where('deck_cards.role', 'commander')
                ->orderBy('deck_cards.created_at')
                ->orderBy('oracle_cards.name')
                ->value('oracle_cards.name');
            if (is_string($primaryCommanderName) && $primaryCommanderName !== '') {
                return mb_substr($primaryCommanderName, 0, Deck::NAME_MAX);
            }
        }

        $timestamp = now()
            ->locale(app()->getLocale())
            ->isoFormat('L LT');

        return mb_substr(
            __('decks.import.default_deck_name_with_timestamp', ['timestamp' => $timestamp]),
            0,
            Deck::NAME_MAX,
        );
    }
}
