<?php

use App\Http\Controllers\Api\CardStackPreviewController;
use App\Http\Controllers\Api\CommanderController;
use App\Http\Controllers\Api\DefaultCardPreviewController;
use App\Http\Controllers\Api\DefaultCardsController;
use App\Http\Controllers\Api\OracleCardLookupController;
use App\Http\Controllers\BannedRestrictedController;
use App\Http\Controllers\Collection\CardStackController;
use App\Http\Controllers\Collection\CollectionController;
use App\Http\Controllers\Collection\ContainerController;
use App\Http\Controllers\Collection\ExportController;
use App\Http\Controllers\Collection\ImportController;
use App\Http\Controllers\Collection\SetCompletionController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\Decks\DeckAlertController;
use App\Http\Controllers\Decks\DeckCardController;
use App\Http\Controllers\Decks\DeckCardSearchController;
use App\Http\Controllers\Decks\DeckCategoryController;
use App\Http\Controllers\Decks\DeckCombosController;
use App\Http\Controllers\Decks\DeckCommanderController;
use App\Http\Controllers\Decks\DeckCompanionController;
use App\Http\Controllers\Decks\DeckHistoryController;
use App\Http\Controllers\Decks\DeckListImportController;
use App\Http\Controllers\Decks\DecksController;
use App\Http\Controllers\Decks\ExportController as DeckExportController;
use App\Http\Controllers\Decks\ImportController as DeckImportController;
use App\Http\Controllers\GuestController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\User\CollectionIntegrationController;
use App\Http\Controllers\User\DashboardController;
use App\Http\Controllers\User\DeckAlertMailsController;
use App\Http\Controllers\User\DeckSortController;
use App\Http\Controllers\User\DeckViewController;
use App\Http\Controllers\WelcomeController;
use App\Http\Middleware\HandleControllerPrecognitiveRequest;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Features;

/******************************************************************************
 * Guest pages
 *****************************************************************************/
Route::get('/', [WelcomeController::class, 'show'])
    ->name('welcome');
Route::post('/lang/{locale}', [LocaleController::class, 'update'])
    ->name('locale');
Route::get('/about', [GuestController::class, 'about'])
    ->name('about');
Route::get('/privacy', [GuestController::class, 'privacy'])
    ->name('privacy');
Route::get('/imprint', [GuestController::class, 'imprint'])
    ->name('imprint');
Route::get('/b+r', [BannedRestrictedController::class, 'show'])
    ->name('banned_restricted');
Route::get('/help/api', [HelpController::class, 'api'])
    ->name('help.api');
Route::get('/help/api/decks', [HelpController::class, 'apiDecks'])
    ->name('help.api.decks');
Route::get('/help/api/containers', [HelpController::class, 'apiContainers'])
    ->name('help.api.containers');
Route::get('/help/api/stats', [HelpController::class, 'apiStats'])
    ->name('help.api.stats');
Route::get('/help/import', [HelpController::class, 'import'])
    ->name('help.import');
Route::get('/help/brackets', [HelpController::class, 'brackets'])
    ->name('help.brackets');

/******************************************************************************
 * Authed pages
 *****************************************************************************/
Route::middleware(array_filter(['auth', Features::enabled(Features::emailVerification()) ? 'verified' : null]))->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'show'])
        ->name('dashboard');
    Route::post('/currency/{currency}', [CurrencyController::class, 'update'])
        ->name('currency');
    Route::post('/deck-view-default', [DeckViewController::class, 'update'])
        ->name('deck_view_default.update');
    Route::post('/deck-sort-default', [DeckSortController::class, 'update'])
        ->name('deck_sort_default.update');
    Route::post('/collection-integration', [CollectionIntegrationController::class, 'update'])
        ->name('collection_integration.update');
    Route::post('/deck-alert-mails', [DeckAlertMailsController::class, 'update'])
        ->name('deck_alert_mails.update');

    // collection
    Route::get('/collection', [CollectionController::class, 'list'])
        ->name('collection');
    Route::delete('/collection', [CollectionController::class, 'destroy'])
        ->name('collection.destroy');
    Route::get('collection/export', [ExportController::class, 'collection'])
        ->name('collection.export');
    Route::get('collection/sets', [SetCompletionController::class, 'index'])
        ->name('collection.sets');
    Route::get('collection/sets/{set:code}', [SetCompletionController::class, 'show'])
        ->name('collection.sets.show');
    Route::get('collection/sets/{set:code}/missing', [SetCompletionController::class, 'missing'])
        ->name('collection.sets.missing');
    Route::get('collection/import', [ImportController::class, 'show'])
        ->name('collection.import');
    Route::post('collection/import/upload', [ImportController::class, 'upload'])
        ->middleware('throttle:20,1')
        ->name('collection.import.upload');
    Route::post('collection/import', [ImportController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('collection.import.store');
    Route::get('collection/import/report', [ImportController::class, 'report'])
        ->name('collection.import.report');

    // Containers
    Route::get('containers', [ContainerController::class, 'list'])
        ->name('containers');
    Route::get('containers/new', [ContainerController::class, 'create'])
        ->name('container.new');
    Route::post('containers/new', [ContainerController::class, 'store'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('container.store');
    Route::patch('containers/sort', [ContainerController::class, 'reorder'])
        ->name('container.reorder');
    Route::get('containers/qr', [ContainerController::class, 'generateQr'])
        ->name('containers.qr');
    Route::get('containers/qr-sheet', [ContainerController::class, 'qrSheet'])
        ->name('containers.qr-sheet');
    Route::get('containers/qr-sheet/pdf', [ContainerController::class, 'qrSheetPdf'])
        ->name('containers.qr-sheet.pdf');
    Route::get('containers/{container}/export', [ExportController::class, 'container'])
        ->name('container.export');
    Route::get('containers/{container}/import', [ImportController::class, 'show'])
        ->name('container.import');
    Route::get('containers/{container}/edit', [ContainerController::class, 'edit'])
        ->name('container.edit');
    Route::patch('containers/{container}', [ContainerController::class, 'update'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('container.update');
    Route::delete('containers/{container}', [ContainerController::class, 'destroy'])
        ->name('container.destroy');
    Route::delete('containers/{container}/prune', [ContainerController::class, 'prune'])
        ->name('container.prune');
    Route::get('containers/{container}/qr', [ContainerController::class, 'generateQr'])
        ->name('container.qr');
    Route::post('containers/{container}/qr', [ContainerController::class, 'qrSvg'])
        ->name('container.qr.svg');

    // cardstacks
    Route::get('collection/add', [CardStackController::class, 'add'])
        ->name('cards.add');
    Route::get('containers/{container}/add', [CardStackController::class, 'add'])
        ->name('container.cards.add');
    Route::post('collection/add', [CardStackController::class, 'store'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('cards.store');
    Route::patch('collection/cardstack/move', [CardStackController::class, 'moveSelected'])
        ->name('cardstack.moveSelected');
    Route::patch('containers/{container}/move-all', [CardStackController::class, 'massMove'])
        ->name('cardstack.massMove');
    Route::delete('collection/cardstack/delete-selected', [CardStackController::class, 'destroySelected'])
        ->name('cardstack.destroySelected');
    Route::get('collection/cardstack/{cardStack}/edit', [CardStackController::class, 'edit'])
        ->name('cardstack.edit');
    Route::patch('collection/cardstack/{cardStack}', [CardStackController::class, 'update'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('cardstack.update');
    Route::delete('collection/cardstack/{cardStack}', [CardStackController::class, 'destroy'])
        ->name('cardstack.destroy');
    Route::delete('collection/cardstack/{cardStack}/claims', [CardStackController::class, 'unclaim'])
        ->name('cardstack.unclaim');
    Route::patch('/api/collection/cardstack/{cardStack}/amount', [CardStackController::class, 'updateAmount'])
        ->name('api.cardstack.update-amount');

    // decks
    Route::get('/decks', [DecksController::class, 'list'])
        ->name('decks');
    Route::delete('/api/deck-alerts', [DeckAlertController::class, 'destroyAll'])
        ->name('api.deck-alerts.destroy-all');
    Route::delete('/api/deck-alerts/{deckAlert}', [DeckAlertController::class, 'destroy'])
        ->whereUuid('deckAlert')
        ->name('api.deck-alerts.destroy');
    Route::get('/decks/archived', [DecksController::class, 'archived'])
        ->name('decks.archived');
    Route::get('/decks/add', [DecksController::class, 'create'])
        ->name('decks.create');
    Route::post('/decks/add', [DecksController::class, 'store'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('decks.store');
    Route::get('/decks/qr', [DecksController::class, 'generateQr'])
        ->name('decks.qr');
    Route::get('/decks/import', [DeckImportController::class, 'show'])
        ->name('decks.import');
    Route::post('/decks/import/upload', [DeckImportController::class, 'upload'])
        ->middleware('throttle:20,1')
        ->name('decks.import.upload');
    Route::post('/decks/import/address', [DeckImportController::class, 'address'])
        ->middleware('throttle:10,1')
        ->name('decks.import.address');
    Route::post('/decks/import', [DeckImportController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('decks.import.store');
    Route::get('/decks/import/report', [DeckImportController::class, 'report'])
        ->name('decks.import.report');
    Route::get('/decks/import-list', [DeckListImportController::class, 'show'])
        ->name('decks.import-list');
    Route::post('/decks/import-list', [DeckListImportController::class, 'store'])
        ->name('decks.import-list.store');
    Route::post('/api/decks/import-list/parse', [DeckListImportController::class, 'parse'])
        ->middleware('throttle:30,1')
        ->name('api.decks.import-list.parse');
    Route::get('/api/decks/import-list/search', [DeckListImportController::class, 'search'])
        ->middleware('throttle:60,1')
        ->name('api.decks.import-list.search');
    Route::get('/decks/{deck}/qr', [DecksController::class, 'generateQr'])
        ->name('deck.qr');
    Route::post('/decks/{deck}/qr', [DecksController::class, 'qrSvg'])
        ->name('deck.qr.svg');
    Route::get('/decks/{deck}/edit', [DecksController::class, 'edit'])
        ->name('decks.edit');
    Route::patch('/decks/{deck}/visibility', [DecksController::class, 'setVisibility'])
        ->name('decks.set-visibility');
    Route::patch('/decks/{deck}/state', [DecksController::class, 'setState'])
        ->name('decks.set-state');
    Route::patch('/decks/{deck}/collection-mode', [DecksController::class, 'setCollectionMode'])
        ->name('decks.collection-mode.set');
    Route::patch('/decks/{deck}/bracket', [DecksController::class, 'setBracket'])
        ->name('decks.bracket.set');

    Route::patch('/decks/{deck}/rulebreaker-color', [DecksController::class, 'setRulebreakerColor'])
        ->name('decks.rulebreaker-color.set');
    Route::post('/decks/{deck}/add-all-to-collection', [DecksController::class, 'addAllToCollection'])
        ->name('decks.add-all-to-collection');
    Route::get('/decks/{deck}/bulk-claim', [DecksController::class, 'bulkClaim'])
        ->name('decks.bulk-claim');
    Route::post('/decks/{deck}/bulk-claim', [DecksController::class, 'storeBulkClaim'])
        ->name('decks.bulk-claim.store');
    Route::get('/decks/{deck}/unclaimed', [DecksController::class, 'unclaimed'])
        ->name('decks.unclaimed');
    Route::post('/decks/{deck}/unclaimed/buy', [DecksController::class, 'buyUnclaimed'])
        ->name('decks.unclaimed.buy');
    Route::get('/decks/{deck}/unclaimed/export', [DecksController::class, 'exportUnclaimed'])
        ->name('decks.unclaimed.export');
    Route::patch('/decks/{deck}', [DecksController::class, 'update'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('decks.update');
    Route::patch('/decks/{deck}/cards/{deckCard}/use-as-hero', [DecksController::class, 'setHeroImage'])
        ->name('decks.set-hero-image');
    Route::delete('/decks/{deck}', [DecksController::class, 'destroy'])
        ->name('decks.destroy');
    Route::post('/decks/{deck}/duplicate', [DecksController::class, 'duplicate'])
        ->middleware('throttle:10,1')
        ->name('decks.duplicate');
    Route::get('/api/decks/{deck}/history', [DeckHistoryController::class, 'index'])
        ->name('api.decks.history');
    Route::get('/api/decks/{deck}/card-search/oracle', [DeckCardSearchController::class, 'oracle'])
        ->name('api.decks.card-search.oracle');
    Route::get('/api/decks/{deck}/oracle-cards', [DeckCardSearchController::class, 'oracleCards'])
        ->name('api.decks.oracle-cards');
    Route::get('/api/decks/{deck}/card-search/printings', [DeckCardSearchController::class, 'printings'])
        ->name('api.decks.card-search.printings');
    Route::post('/api/decks/{deck}/cards', [DeckCardController::class, 'store'])
        ->name('api.decks.cards.store');
    Route::post('/decks/{deck}/categories', [DeckCategoryController::class, 'store'])
        ->middleware([HandleControllerPrecognitiveRequest::class])
        ->name('decks.categories.store');
    Route::get('/api/decks/{deck}/cards/{deckCard}/printings', [DeckCardController::class, 'printings'])
        ->name('api.decks.cards.printings');
    Route::get('/api/decks/{deck}/cards/{deckCard}/assignable-stacks', [DeckCardController::class, 'assignableStacks'])
        ->name('api.decks.cards.assignable-stacks');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/assigned-stacks', [DeckCardController::class, 'updateAssignedStacks'])
        ->name('api.decks.cards.update-assigned-stacks');
    Route::delete('/api/decks/{deck}/cards/{deckCard}/claims', [DeckCardController::class, 'unclaim'])
        ->name('api.decks.cards.unclaim');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/category', [DeckCardController::class, 'updateCategory'])
        ->name('api.decks.cards.update-category');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/printing', [DeckCardController::class, 'updatePrinting'])
        ->name('api.decks.cards.update-printing');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/split', [DeckCardController::class, 'split'])
        ->name('api.decks.cards.split');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/quantity', [DeckCardController::class, 'updateQuantity'])
        ->name('api.decks.cards.update-quantity');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/move-zone', [DeckCardController::class, 'moveZone'])
        ->name('api.decks.cards.move-zone');
    Route::get('/api/decks/{deck}/cards/{deckCard}/copies', [DeckCardController::class, 'copies'])
        ->name('api.decks.cards.copies');
    Route::patch('/api/decks/{deck}/cards/{deckCard}/copies', [DeckCardController::class, 'updateCopies'])
        ->name('api.decks.cards.update-copies');
    Route::delete('/api/decks/{deck}/cards/{deckCard}', [DeckCardController::class, 'destroy'])
        ->name('api.decks.cards.destroy');
    Route::patch('/api/decks/{deck}/categories/{deckCategory}', [DeckCategoryController::class, 'update'])
        ->name('api.decks.categories.update');
    Route::delete('/api/decks/{deck}/categories/{deckCategory}', [DeckCategoryController::class, 'destroy'])
        ->name('api.decks.categories.destroy');
    Route::patch('/api/decks/{deck}/companion', [DeckCompanionController::class, 'store'])
        ->name('api.decks.companion.store');
    Route::delete('/api/decks/{deck}/companion', [DeckCompanionController::class, 'destroy'])
        ->name('api.decks.companion.destroy');
    Route::get('/api/decks/{deck}/companion/printings', [DeckCompanionController::class, 'printings'])
        ->name('api.decks.companion.printings');
    Route::get('/api/decks/{deck}/commander/{oracleCard}/printings', [DeckCommanderController::class, 'printings'])
        ->name('api.decks.commander.printings');
    Route::patch('/api/decks/{deck}/commander/{oracleCard}/printing', [DeckCommanderController::class, 'updatePrinting'])
        ->name('api.decks.commander.update-printing');
    Route::patch('/api/decks/{deck}/commander', [DeckCommanderController::class, 'change'])
        ->name('api.decks.commander.change');
    Route::patch('/api/decks/{deck}/companion/printing', [DeckCompanionController::class, 'updatePrinting'])
        ->name('api.decks.companion.update-printing');

});

/******************************************************************************
 * Public deck/container pages (visibility check handled in controller).
 * Must be registered after the auth group so that specific routes like
 * containers/new, containers/qr, containers/qr-sheet, containers/sort,
 * decks/add are matched first.
 *****************************************************************************/
Route::get('/decks/{deck}', [DecksController::class, 'show'])
    ->name('decks.show');
Route::get('/decks/{deck}/export', [DeckExportController::class, 'deck'])
    ->name('deck.export');
Route::get('/decks/{deck}/print', [DecksController::class, 'print'])
    ->name('deck.print');
// The combo section asks Commander Spellbook, so it is throttled by a limiter
// of its own (AppServiceProvider); answers are cached per deck list.
Route::get('/api/decks/{deck}/combos', [DeckCombosController::class, 'index'])
    ->middleware('throttle:deck-combos')
    ->name('api.decks.combos');
Route::get('containers/{container}', [ContainerController::class, 'show'])
    ->name('container.show');
Route::get('collection/cardstack/{cardStack}/preview', [CardStackPreviewController::class, 'show'])
    ->name('cardstack.preview');
Route::get('cards/{defaultCard}/preview', [DefaultCardPreviewController::class, 'show'])
    ->name('card.preview');
Route::get('/api/cards/lookup', [OracleCardLookupController::class, 'search'])
    ->middleware('throttle:60,1')
    ->name('api.cards.lookup');
// Card searches read the signed-in user (owned badges, the deck owner's
// collection) and their locale, so they run with the session.
Route::get('/api/art-crop', [DefaultCardsController::class, 'artCropSearch'])
    ->middleware('throttle:60,1');
Route::get('/api/card-image', [DefaultCardsController::class, 'searchCardImage'])
    ->middleware('throttle:60,1')
    ->name('cards.search');
Route::get('/api/commander', [CommanderController::class, 'search'])
    ->middleware('throttle:60,1');
Route::get('/api/oathbreaker', [CommanderController::class, 'searchOathbreaker'])
    ->middleware('throttle:60,1');

/******************************************************************************
 * Dev pages (no auth, not linked from anywhere)
 *****************************************************************************/
Route::get('/icons', fn () => Inertia::render('Dev/Icons'))
    ->name('dev.icons');
