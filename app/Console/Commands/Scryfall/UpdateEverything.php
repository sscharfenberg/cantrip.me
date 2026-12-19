<?php

namespace App\Console\Commands\Scryfall;

use App\Enums\CardFormat;
use App\Enums\DeckAlertKind;
use App\Models\OracleCard;
use App\Services\DeckAlertService;
use App\Services\FormatService;
use App\Services\Scryfall\GameChangerListCheck;
use App\Services\Scryfall\ImageDownloadService;
use App\Services\Scryfall\ImageOrphanScanner;
use App\Services\Scryfall\ScryfallFailureAlert;
use App\Services\Scryfall\ScryfallRunStats;
use App\Services\Scryfall\SetsService;
use App\Services\Scryfall\Shadow\ShadowSwapper;
use App\Services\Scryfall\Shadow\ShadowTableRegistry;
use App\Services\Scryfall\Shadow\ShadowTableService;
use App\Services\Scryfall\Shadow\ShadowValidationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class UpdateEverything extends Command
{
    /** Cache lock every run holds, scheduled or started by hand. */
    private const LOCK = 'scryfall:update';

    /** How long a run's lock outlives a run that never released it. */
    private const LOCK_SECONDS = 6 * 3600;

    /**
     * Exit code of a run that did not start because another one holds the
     * lock. It has alerted already, so the schedule's failure hook leaves
     * it alone (routes/console.php).
     */
    public const ALREADY_RUNNING = 3;

    /**
     * Failed image downloads (card faces, art crops, set icons, symbols) a
     * run tolerates without an alert: up to this many, or up to
     * {@see FAILED_DOWNLOAD_SHARE_TOLERATED} of the attempted downloads
     * when that is more. See {@see alertAboutFailedDownloads()}.
     */
    private const FAILED_DOWNLOADS_TOLERATED = 50;

    private const FAILED_DOWNLOAD_SHARE_TOLERATED = 0.01;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'scryfall:update
        {--allow-shrink : Swap even if a table lost more rows than the pre-swap check allows — for a deliberate change to what is imported}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update every scryfall resource via the shadow-table swap flow.';

    private FormatService $formatService;

    private ShadowTableService $shadow;

    private ShadowValidationService $validation;

    private ImageOrphanScanner $imageOrphanScanner;

    private ImageDownloadService $imageDownloads;

    private SetsService $sets;

    private ShadowSwapper $swapper;

    private ScryfallFailureAlert $alert;

    private GameChangerListCheck $gameChangerList;

    /**
     * Section → list of [label, value] tuples. Built up across the run
     * and emitted as the end-of-run summary block.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private array $summary = [];

    public function __construct()
    {
        parent::__construct();
        $this->formatService = new FormatService;
        $this->shadow = new ShadowTableService;
        $this->validation = new ShadowValidationService;
        $this->imageOrphanScanner = new ImageOrphanScanner;
        $this->imageDownloads = new ImageDownloadService;
        $this->sets = new SetsService;
        $this->swapper = new ShadowSwapper($this->shadow);
        $this->alert = new ScryfallFailureAlert;
        $this->gameChangerList = new GameChangerListCheck;
    }

    /**
     * Push one row into the end-of-run summary, grouped by section header.
     */
    private function pushSummary(string $section, string $label, string $value): void
    {
        $this->summary[$section][] = [$label, $value];
    }

    /**
     * Format an integer with thousands separators.
     */
    private function fmtCount(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /**
     * Emit the accumulated summary as a formatted block. No-op if empty.
     *
     * The same block is written to the console (for terminal runs) and to
     * the scryfall log channel as a single multi-line entry (for cron runs,
     * where console output is discarded) — logging it in one call keeps the
     * dividers intact instead of prefixing every line with a timestamp.
     */
    private function emitSummary(): void
    {
        if ($this->summary === []) {
            return;
        }
        $bar = str_repeat('═', 64);
        $lines = [$bar, ' scryfall:update summary', $bar];
        foreach ($this->summary as $section => $rows) {
            $lines[] = '';
            $lines[] = $section;
            foreach ($rows as [$label, $value]) {
                $lines[] = sprintf('  %-34s %s', $label, $value);
            }
        }
        $lines[] = $bar;

        $this->newLine();
        foreach ($lines as $line) {
            $this->line($line);
        }
        $this->newLine();

        Log::channel('scryfall')->info(implode("\n", $lines));
    }

    /**
     * Sleep for a configured amount of seconds, then return the idled seconds.
     */
    private function sleep(): int
    {
        $duration = 2;
        sleep($duration);

        return $duration;
    }

    /**
     * Run a sub-command and send a failure alert if it throws or exits non-zero.
     *
     * On failure: logs the exception to the scryfall channel, fires the
     * ScryfallUpdateFailedNotification (by mail, see
     * {@see ScryfallFailureAlert}), then re-throws.
     * The orchestrator's outer flow does not bring the site down, so any
     * mid-flight failure leaves the live tables completely untouched —
     * users see the previous-good dataset throughout.
     *
     * @throws Throwable
     */
    private function runStep(string $command, bool $shadow = false): void
    {
        $args = $shadow ? ['--target' => 'shadow'] : [];
        try {
            $exitCode = $this->call($command, $args);
            if ($exitCode !== self::SUCCESS) {
                throw new RuntimeException("artisan command '$command' returned non-zero exit code $exitCode.");
            }
        } catch (Throwable $e) {
            Log::channel('scryfall')->error("artisan command '$command' failed.", [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->alert->send($command, $e);

            throw $e;
        }
    }

    /**
     * Run an in-process orchestrator step (cleanup, createLike, FK
     * handling, swap, dropRetired, validation) with the same alerting
     * contract as {@see runStep()} for sub-commands.
     *
     * @throws Throwable
     */
    private function runOrchestratorStep(string $name, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            Log::channel('scryfall')->error("orchestrator step '$name' failed.", [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->alert->send("orchestrator:$name", $e);

            throw $e;
        }
    }

    /**
     * Run the FK orphan validation. Throws on any violation; the alert
     * payload includes the orphan details so manual recovery can begin
     * with `SELECT * FROM <source> WHERE <fk> NOT IN (SELECT id FROM <target>)`.
     *
     * On abort the *__shadow tables stay on disk for inspection per the
     * agreed orphan-abort policy. Cleanup-on-startup drops them next run.
     */
    private function validateOrAbort(): void
    {
        $orphans = $this->validation->findOrphans();
        if ($orphans === []) {
            Log::channel('scryfall')->info('shadow validation: every FK relation resolves cleanly.');

            return;
        }

        $summary = [];
        foreach ($orphans as $violation) {
            $summary[] = "{$violation['source']}.{$violation['fk']} → {$violation['target']}: {$violation['orphans']} orphan(s)";
        }
        throw new RuntimeException(
            'shadow validation aborted the swap — '.count($orphans).' FK violation(s): '.implode('; ', $summary)
        );
    }

    /**
     * Abort the swap when a live swap table no longer has its shadow's
     * shape, see {@see ShadowValidationService::findSchemaDrift()}.
     */
    private function validateSchemaOrAbort(): void
    {
        $drifted = $this->validation->findSchemaDrift();
        if ($drifted !== []) {
            throw new RuntimeException(
                'shadow validation aborted the swap — the schema of '.implode(', ', $drifted)
                .' changed while this run was building (most likely a deploy migrated it); the swap would undo that. Run `php artisan scryfall:update` again.'
            );
        }
    }

    /**
     * Abort the swap when a shadow table came out empty or implausibly
     * small, see {@see ShadowValidationService::findShrunkTables()}.
     * `--allow-shrink` turns the abort into a warning for a run that
     * shrinks a table on purpose.
     */
    private function validateRowCountsOrAbort(): void
    {
        $shrunk = $this->validation->findShrunkTables();
        if ($shrunk === []) {
            Log::channel('scryfall')->info('shadow validation: every table kept a plausible row count.');

            return;
        }

        $summary = [];
        foreach ($shrunk as $table) {
            $summary[] = "{$table['table']}: {$this->fmtCount($table['shadow'])} rows, live has {$this->fmtCount($table['live'])}";
        }
        $message = count($shrunk).' table(s) shrank: '.implode('; ', $summary);

        if ($this->option('allow-shrink')) {
            Log::channel('scryfall')->warning("shadow validation: $message — swapping anyway (--allow-shrink).");
            $this->warn("shadow validation: $message — swapping anyway (--allow-shrink).");

            return;
        }

        throw new RuntimeException(
            "shadow validation aborted the swap — $message. If that is intended, run `php artisan scryfall:update --allow-shrink`."
        );
    }

    /**
     * Execute the shadow-table update flow.
     *
     * Sequence:
     *   1. Cleanup any leftover *__shadow / *__retired from a crashed prior run.
     *   2. createLike for every truncate-rebuild scryfall table — empty shadows.
     *   3. Run each import step in shadow mode, with `synchronous_commit`
     *      off until step 5 is done. Order:
     *        - bulk first (writes download URIs to bulk_data__shadow)
     *        - sets, symbols (no bulk_data dependency)
     *        - oracle (reads bulk_data__shadow); then the Permanent Fast
     *          Mana list is checked against its Game Changers (warns only)
     *        - oracle-tags (UPDATEs oracle_cards__shadow)
     *        - translations (streams all_cards from Scryfall;
     *          reads oracle_cards__shadow + oracle_card_faces__shadow
     *          for FK validation; writes
     *          oracle_card_translations__shadow +
     *          oracle_card_face_translations__shadow)
     *        - default_cards (reads bulk_data__shadow + oracle_cards__shadow)
     *        - rulings (reads bulk_data__shadow + oracle_cards__shadow)
     *   4. Image download (disk-only, no shadow concern).
     *   5. Resolve URLs → local paths on default_cards__shadow.
     *   6. Validate every FK relation against the shadow build.
     *      Includes user-data FKs (deck_cards, card_stacks) — Scryfall
     *      removing a card any user references aborts here.
     *   7. Validate row counts: no shadow table may come out empty or
     *      implausibly small (`--allow-shrink` overrides). Then read the deck
     *      alerts — bans and Game Changers that change under built decks,
     *      live against shadow ({@see DeckAlertService}; warns only).
     *   8. Swap ({@see ShadowSwapper}), in one transaction: drop every FK
     *      into the swap tables, check that no live table changed shape
     *      since its shadow was created, rename (old → __retired, shadows →
     *      live), drop the __retired tables, re-add the FKs.
     *   9. Delete the image versions and set icons the swap superseded —
     *      kept until now because the old live rows pointed at them — and
     *      scan for orphaned image files (reported, never deleted here).
     *      Then store the deck alerts and mail the owners who asked (warns
     *      only).
     *  10. Refresh welcome-page Scryfall stats cache from the new live data.
     *
     * No maintenance mode. The DB churn is invisible to users — they
     * read the previous-good live tables right up until the swap commits,
     * and immediately after read the new dataset.
     *
     * @throws Throwable
     */
    /**
     * Delete what the swap superseded: older versions of card images and
     * art crops whose card now points at a newer one, superseded set icons,
     * and `.part` leftovers on the SVG disks. They were only kept so the
     * old live rows had something to show until the swap.
     *
     * Production only for the card images and symbols: those folders are
     * shared with staging, whose dataset is refreshed at other times, so a
     * version staging's swap superseded may be the one production's rows
     * still point at. Staging keeps cleaning its own set-icon folder.
     *
     * @param  array<string, array<string, mixed>>  $imageOrphans  {@see ImageOrphanScanner::scan()}
     * @return int Files deleted.
     */
    protected function deleteSupersededFiles(array $imageOrphans): int
    {
        $deleted = $this->sets->deleteSupersededIcons() + $this->sets->deletePartialDownloads('set');
        if (! app()->isProduction()) {
            $this->info('superseded card images kept: production shares the image folders and may still point at them.');

            return $deleted;
        }

        return $deleted
            + $this->imageDownloads->deleteSuperseded($imageOrphans)
            + $this->sets->deletePartialDownloads('symbol');
    }

    /**
     * Run the update unless another one is running.
     *
     * The schedule's `withoutOverlapping()` only keeps scheduled runs apart;
     * a run started by hand would build the same shadow tables and swap
     * them under the other run. Both hold this lock instead. A killed run
     * cannot release it, so it expires after {@see LOCK_SECONDS} — clear it
     * sooner with `Cache::lock('scryfall:update')->forceRelease()`.
     *
     * The run that stops alerts as a warning: marking it as the run's own
     * alert would let the other run — the scheduled one, when this one was
     * started by hand — die later without the schedule alerting about it.
     */
    public function handle(): int
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $message = 'did not start: another scryfall:update is still running (its lock expires at the latest '
                .(self::LOCK_SECONDS / 3600).' hours after it started).';
            $this->error("scryfall:update $message");
            Log::channel('scryfall')->warning("scryfall:update $message");
            $this->alert->warn('scryfall:update', $message);

            return self::ALREADY_RUNNING;
        }

        try {
            $this->update();
        } finally {
            $this->restoreDurableCommits();
            $lock->release();
        }

        return self::SUCCESS;
    }

    /**
     * Make this session's commits wait for the disk again after a run that
     * failed while they did not ({@see ShadowTableService::waitForDiskOnCommit()}),
     * so the writes that follow — the lock's release, the alert's marker —
     * are durable. Never throws: it must not mask the run's own error.
     */
    private function restoreDurableCommits(): void
    {
        try {
            $this->shadow->waitForDiskOnCommit(true);
        } catch (Throwable) {
            // No connection, or not Postgres: nothing to restore.
        }
    }

    /**
     * The update itself: build the shadow tables, validate, swap, tidy up.
     */
    private function update(): void
    {
        $start = now();
        $waitTime = 0;
        $this->summary = [];
        ScryfallRunStats::reset();

        $this->info("artisan command 'scryfall:update' started.");
        Log::channel('scryfall')->info('=======================================================');
        Log::channel('scryfall')->info("artisan command 'scryfall:update' started.");
        Log::channel('scryfall')->info('=======================================================');

        // 1. Drop the tables a failed prior run left behind.
        $this->runOrchestratorStep('cleanup', fn () => $this->shadow->cleanup());
        $this->info('shadow cleanup: dropped any leftover __shadow / __retired tables.');

        // 2. Create empty shadow tables for every registered scryfall table.
        $this->runOrchestratorStep('createLike', function (): void {
            foreach (ShadowTableRegistry::TABLES as $table) {
                $this->shadow->createLike($table);
            }
        });
        $this->info('shadow build: created '.count(ShadowTableRegistry::TABLES).' empty shadow tables.');

        // 3. Run every import step in shadow mode, committing without
        //    waiting for the disk — see ShadowTableService::waitForDiskOnCommit().
        $this->runOrchestratorStep('asyncCommit', fn () => $this->shadow->waitForDiskOnCommit(false));
        // bulk first — its rows are read by oracle/default_cards/rulings.
        $this->runStep('scryfall:bulk', shadow: true);
        $waitTime += $this->sleep();
        $this->runStep('scryfall:sets', shadow: true);
        $waitTime += $this->sleep();
        $this->runStep('scryfall:symbols', shadow: true);
        $waitTime += $this->sleep();
        $this->runStep('scryfall:oracle', shadow: true);
        $this->warnAboutGameChangerList();
        $waitTime += $this->sleep();
        // oracle-tags: hits the Scryfall search endpoint and UPDATEs
        // oracle_cards__shadow (mld, fetch_pattern, land_search_pattern
        // columns). 1s pacing
        // is enforced inside the service.
        $this->runStep('scryfall:oracle-tags', shadow: true);
        $waitTime += $this->sleep();
        // translations: streams the ~372 MB gzipped all_cards bulk
        // straight from Scryfall (no on-disk file). Depends on
        // oracle_cards__shadow + oracle_card_faces__shadow
        // being populated for FK validation, hence ordered after
        // oracle. Independent of default_cards / rulings / images so
        // it can run before or after them; placed here for cleanly
        // grouping all oracle-derived imports before printing-level
        // ones.
        $this->runStep('scryfall:translations', shadow: true);
        $waitTime += $this->sleep();
        $this->runStep('scryfall:default_cards', shadow: true);
        $waitTime += $this->sleep();
        // rulings runs after oracle so its FK lookup against
        // oracle_cards__shadow finds every parent.
        $this->runStep('scryfall:rulings', shadow: true);
        $waitTime += $this->sleep();

        // 4. Image download — queries default_cards__shadow joined to
        //    sets__shadow to discover the newly-inserted rows whose
        //    image columns still hold Scryfall URLs. Targeting live
        //    here would return zero rows (live's already resolved from
        //    a previous swap), leaving the new cards in the next live
        //    swap pointing at the Scryfall CDN with no local cache.
        $this->runStep('scryfall:images', shadow: true);
        $this->alertAboutFailedDownloads();
        $waitTime += $this->sleep();

        // 5. Resolve image URLs → local paths on default_cards__shadow.
        $this->runStep('scryfall:resolve-paths', shadow: true);
        $this->runOrchestratorStep('syncCommit', fn () => $this->shadow->waitForDiskOnCommit(true));

        // 6. Validate FK integrity against the shadow build (LEFT JOINs;
        //    no FK constraints on the shadow tables yet — that's intentional).
        $this->runOrchestratorStep('validateOrphans', fn () => $this->validateOrAbort());
        $this->info('shadow validation: passed (every FK relation resolves cleanly).');

        // 7. No table may come out empty or implausibly small — the orphan
        //    check above only covers tables user data points into.
        $this->runOrchestratorStep('validateRowCounts', fn () => $this->validateRowCountsOrAbort());
        $this->info('shadow validation: passed (no table emptied or implausibly shrunk).');

        // 7b. Read what the build changes under built decks — bans and Game
        //     Changers, live against shadow — while both still exist. Stored
        //     only once the swap committed (9b). Housekeeping.
        $deckAlerts = $this->collectDeckAlerts();

        // 8. Swap the shadow build live, in one transaction. Every FK that
        //    references a swap table (internal scryfall FKs AND user-data
        //    FKs from deck_cards / card_stacks / etc.) is dropped first,
        //    because a Postgres FK follows its parent table through a
        //    rename, and re-added after — see ShadowSwapper. Right before
        //    the renames, no live table may have changed shape since its
        //    shadow was created LIKE it: a deploy migrating it mid-run
        //    would be undone.
        $capturedFks = $this->swapper->swapIntoLive(
            fn (string $name, callable $work) => $this->runOrchestratorStep($name, $work),
            fn () => $this->validateSchemaOrAbort(),
        );
        $this->info('shadow swap: committed (live = previous shadow); '
            .count(ShadowTableRegistry::TABLES).' __retired tables dropped, '
            ."$capturedFks FK constraints dropped around it and re-added.");

        // 9. Scan the image disks against the now-live default_cards and
        //    delete what the swap superseded ({@see deleteSupersededFiles()}).
        //    Orphans are reported only: surface a hint with the prune
        //    command if any are found, never delete them from the auto
        //    flow. Housekeeping: the new data is already live, so a
        //    failure here alerts and the run carries on to the cache.
        $imageOrphans = [
            'art-crops' => ['files' => [], 'orphans' => 0, 'bytes' => 0, 'superseded' => [], 'scanned' => 0],
            'card-images' => ['files' => [], 'orphans' => 0, 'bytes' => 0, 'superseded' => [], 'scanned' => 0],
            'total' => ['orphans' => 0, 'bytes' => 0, 'superseded' => 0, 'scanned' => 0],
        ];
        try {
            $imageOrphans = $this->imageOrphanScanner->scan();
            ScryfallRunStats::$supersededFilesDeleted = $this->deleteSupersededFiles($imageOrphans);
        } catch (Throwable $e) {
            Log::channel('scryfall')->error("post-swap cleanup failed: {$e->getMessage()}", ['exception' => $e::class]);
            $this->error("post-swap cleanup failed: {$e->getMessage()}");
            $this->alert->warn('orchestrator:pruneSuperseded', "the swap succeeded, but deleting superseded files failed: {$e->getMessage()}");
        }

        // 9b. Store the deck alerts and mail the owners who asked for them.
        $this->recordDeckAlerts($deckAlerts);

        // 10. Refresh the welcome-page Scryfall stats cache against the
        //     now-live data so the next visitor doesn't pay the
        //     recursive `find` + `du` cost.
        $this->runStep('scryfall:cache');
        if ($imageOrphans['total']['orphans'] > 0) {
            $this->newLine();
            $this->warn(sprintf(
                'image GC: found %s orphan file(s) totaling %s. %s',
                $this->fmtCount($imageOrphans['total']['orphans']),
                $this->formatService->formatBytes($imageOrphans['total']['bytes']),
                app()->isProduction()
                    ? 'Run `php artisan scryfall:gc-images --prune` to delete.'
                    : 'This environment shares the image folders with production: delete them there, with `php artisan scryfall:gc-images --prune`.',
            ));
        }

        $ms = (int) round($start->diffInMilliseconds(now()));
        Log::channel('scryfall')->info('=======================================================');
        Log::channel('scryfall')->info("artisan command 'scryfall:update' finished in ".$this->formatService->formatMs($ms).", including $waitTime seconds idle time.");
        Log::channel('scryfall')->info('=======================================================');
        $this->info("artisan command 'scryfall:update' finished in ".$this->formatService->formatMs($ms).", including $waitTime seconds idle time.");

        $this->buildAndEmitSummary($ms, $waitTime, $capturedFks, $imageOrphans);
    }

    /**
     * Alert when more downloads failed than CDN hiccups explain. A failed
     * download costs a new card its image (the CSP blocks the Scryfall URL
     * it keeps) until a later run fetches it; an existing card keeps its
     * older one. Single failures fix themselves the next night and stay in
     * the summary; many of them point at a broken download path — a full
     * disk, a permission, a CDN change — that every night would repeat.
     *
     * Runs after the images step: by then the sets and symbols steps have
     * counted their SVGs too. Only downloads that were tried count —
     * cached files are not attempts.
     */
    protected function alertAboutFailedDownloads(): void
    {
        $failed = ScryfallRunStats::$cardImagesFailed + ScryfallRunStats::$artCropsFailed + ScryfallRunStats::$svgDownloadsFailed;
        $attempted = $failed + ScryfallRunStats::$cardImagesDownloaded + ScryfallRunStats::$artCropsDownloaded + ScryfallRunStats::$svgDownloaded;
        if ($failed <= max(self::FAILED_DOWNLOADS_TOLERATED, $attempted * self::FAILED_DOWNLOAD_SHARE_TOLERATED)) {
            return;
        }

        $message = sprintf(
            '%s of %s attempted downloads failed (card faces %s, art crops %s, set icons and symbols %s); new cards show no image until a later run downloads theirs. Details in the scryfall log.',
            $this->fmtCount($failed),
            $this->fmtCount($attempted),
            $this->fmtCount(ScryfallRunStats::$cardImagesFailed),
            $this->fmtCount(ScryfallRunStats::$artCropsFailed),
            $this->fmtCount(ScryfallRunStats::$svgDownloadsFailed),
        );
        Log::channel('scryfall')->warning("scryfall:images $message");
        $this->warn("scryfall:images $message");
        $this->alert->warn('scryfall:images', $message);
    }

    /**
     * The changes this build brings to built decks ({@see DeckAlertService::pendingChanges()}),
     * read before the swap while the live tables and the build sit side by side. Housekeeping:
     * a failure alerts and the run carries on, with no deck alerts tonight.
     *
     * @return list<array{deck_id: string, oracle_card_id: string, kind: DeckAlertKind, format: CardFormat}>
     */
    protected function collectDeckAlerts(): array
    {
        try {
            $changes = DeckAlertService::pendingChanges(
                ShadowTableRegistry::shadow('legalities'),
                ShadowTableRegistry::shadow('oracle_cards'),
            );
        } catch (Throwable $e) {
            $this->warnAboutDeckAlerts("reading the deck alerts failed: {$e->getMessage()}");

            return [];
        }
        $this->pushSummary('Deck alerts', 'changes under built decks', $this->fmtCount(count($changes)));

        return $changes;
    }

    /**
     * Store the deck alerts the build brought and mail the owners who asked for them — after the
     * swap, so nobody hears of data that never went live. Housekeeping, like
     * {@see collectDeckAlerts()}.
     *
     * @param  list<array{deck_id: string, oracle_card_id: string, kind: DeckAlertKind, format: CardFormat}>  $changes
     */
    protected function recordDeckAlerts(array $changes): void
    {
        try {
            $mailed = DeckAlertService::record($changes);
        } catch (Throwable $e) {
            $this->warnAboutDeckAlerts("the swap succeeded, but the deck alerts failed: {$e->getMessage()}");

            return;
        }
        $this->pushSummary('Deck alerts', 'owners mailed', $this->fmtCount($mailed));
    }

    private function warnAboutDeckAlerts(string $message): void
    {
        Log::channel('scryfall')->warning("deck alerts: $message");
        $this->warn("deck alerts: $message");
        $this->alert->warn('orchestrator:deckAlerts', $message);
    }

    /**
     * Warn when the hand-kept Permanent Fast Mana list no longer matches
     * the Game Changers of the new build ({@see GameChangerListCheck}).
     * Housekeeping: the bracket hint is only off until the list is
     * updated, so a failure here alerts and the run carries on.
     */
    protected function warnAboutGameChangerList(): void
    {
        try {
            $problems = $this->gameChangerList->problems();
        } catch (Throwable $e) {
            $problems = ["checking the Permanent Fast Mana list failed: {$e->getMessage()}"];
        }
        foreach ($problems as $message) {
            Log::channel('scryfall')->warning("scryfall:oracle $message");
            $this->warn("scryfall:oracle $message");
            $this->alert->warn('scryfall:oracle', $message);
        }
    }

    /**
     * Build the end-of-run summary by querying the now-live tables and
     * pulling cross-step counters from {@see ScryfallRunStats}.
     *
     * @param  array{art-crops: array{files: list<string>, orphans: int, bytes: int, superseded: list<string>, scanned: int}, card-images: array{files: list<string>, orphans: int, bytes: int, superseded: list<string>, scanned: int}, total: array{orphans: int, bytes: int, superseded: int, scanned: int}}  $imageOrphans
     */
    private function buildAndEmitSummary(int $totalMs, int $waitTime, int $capturedFkCount, array $imageOrphans): void
    {
        // Row counts across the swap tables (now live post-swap).
        foreach (ShadowTableRegistry::TABLES as $table) {
            $count = (int) DB::table($table)->count();
            $this->pushSummary('Live tables (rows after swap)', $table, $this->fmtCount($count));
        }

        // Oracle-tag classifications.
        $mld = (int) DB::table('oracle_cards')->where('mld', true)->count();
        $fetch = (int) DB::table('oracle_cards')->whereNotNull('fetch_pattern')->count();
        $landSearch = (int) DB::table('oracle_cards')->whereNotNull('land_search_pattern')->count();
        $this->pushSummary('Oracle tags', 'mass-land-denial (mld)', $this->fmtCount($mld).' cards');
        $this->pushSummary('Oracle tags', 'fetch_pattern', $this->fmtCount($fetch).' cards');
        $this->pushSummary('Oracle tags', 'land_search_pattern', $this->fmtCount($landSearch).' cards');
        $this->pushSummary(
            'Oracle tags',
            'kept from the previous run',
            ScryfallRunStats::$oracleTagColumnsCarriedOver === [] ? 'none' : implode(', ', array_keys(ScryfallRunStats::$oracleTagColumnsCarriedOver)),
        );

        // Game Changers, and those of them on the Permanent Fast Mana list.
        $gameChangers = DB::table('oracle_cards')->where('game_changer', true)->pluck('name')->all();
        $this->pushSummary('Game Changers', 'marked by Scryfall', $this->fmtCount(count($gameChangers)).' cards');
        $this->pushSummary('Game Changers', 'of them permanent fast mana', $this->fmtCount(count(array_intersect($gameChangers, OracleCard::PERMANENT_FAST_MANA))).' of '.count(OracleCard::PERMANENT_FAST_MANA).' listed');

        // Bulk downloads (cross-step counter from ScryfallService).
        $this->pushSummary('Bulk downloads', 'reconnects (dropped or failed connection)', $this->fmtCount(ScryfallRunStats::$bulkReconnects));

        // Image download (cross-step counters from ImageDownloadService).
        $cardImagesProcessed = ScryfallRunStats::$cardImagesDownloaded + ScryfallRunStats::$cardImagesSkipped + ScryfallRunStats::$cardImagesFailed;
        $artCropsProcessed = ScryfallRunStats::$artCropsDownloaded + ScryfallRunStats::$artCropsSkipped + ScryfallRunStats::$artCropsFailed;
        $this->pushSummary('Images downloaded — card faces', 'processed', $this->fmtCount($cardImagesProcessed));
        $this->pushSummary('Images downloaded — card faces', 'downloaded', $this->fmtCount(ScryfallRunStats::$cardImagesDownloaded));
        $this->pushSummary('Images downloaded — card faces', 'skipped (already cached)', $this->fmtCount(ScryfallRunStats::$cardImagesSkipped));
        $this->pushSummary('Images downloaded — card faces', 'failed', $this->fmtCount(ScryfallRunStats::$cardImagesFailed));
        $this->pushSummary('Images downloaded — art crops', 'processed', $this->fmtCount($artCropsProcessed));
        $this->pushSummary('Images downloaded — art crops', 'downloaded', $this->fmtCount(ScryfallRunStats::$artCropsDownloaded));
        $this->pushSummary('Images downloaded — art crops', 'skipped (already cached)', $this->fmtCount(ScryfallRunStats::$artCropsSkipped));
        $this->pushSummary('Images downloaded — art crops', 'failed', $this->fmtCount(ScryfallRunStats::$artCropsFailed));
        $this->pushSummary('Superseded after the swap', 'old versions + leftovers deleted', $this->fmtCount(ScryfallRunStats::$supersededFilesDeleted));
        $this->pushSummary('Superseded after the swap', 'left in place (could not delete)', $this->fmtCount(ScryfallRunStats::$staleFilesUndeletable));
        $this->pushSummary('Set icons + symbols', 'SVGs downloaded', $this->fmtCount(ScryfallRunStats::$svgDownloaded));
        $this->pushSummary('Set icons + symbols', 'SVG downloads failed', $this->fmtCount(ScryfallRunStats::$svgDownloadsFailed));

        // Image path resolution.
        $artLocal = (int) DB::table('default_cards')->whereNotNull('art_crop')->where('art_crop', 'not like', 'https://%')->count();
        $imgLocal = (int) DB::table('default_cards')->whereNotNull('card_image_0')->where('card_image_0', 'not like', 'https://%')->count();
        $this->pushSummary('Image paths', 'art crops resolved to local', $this->fmtCount($artLocal));
        $this->pushSummary('Image paths', 'card images resolved to local', $this->fmtCount($imgLocal));

        // Default-card-relations re-targeting (cross-step counter from DefaultCardsService).
        $this->pushSummary('Default card relations', 're-targeted (orphan → same-oracle printing)', $this->fmtCount(ScryfallRunStats::$relationsRetargeted));
        $this->pushSummary('Default card relations', 'dropped (no matching oracle)', $this->fmtCount(ScryfallRunStats::$relationsSkippedOrphan));
        $this->pushSummary('Default card relations', 'skipped (unknown component)', $this->fmtCount(ScryfallRunStats::$relationsSkippedComponent));

        // FK preservation around the swap.
        $this->pushSummary('FK preservation', 'captured + re-added', $this->fmtCount($capturedFkCount).' constraints');

        // Image orphan scan.
        $this->pushSummary('Image orphans (disk)', 'art-crops', $this->fmtCount($imageOrphans['art-crops']['orphans']).' files');
        $this->pushSummary('Image orphans (disk)', 'card-images', $this->fmtCount($imageOrphans['card-images']['orphans']).' files');
        $this->pushSummary('Image orphans (disk)', 'total reclaimable', $this->formatService->formatBytes($imageOrphans['total']['bytes']));

        // Runtime.
        $this->pushSummary('Runtime', 'total', $this->formatService->formatMs($totalMs));
        $this->pushSummary('Runtime', 'idle (sleep between steps)', $waitTime.' s');

        $this->emitSummary();
    }
}
