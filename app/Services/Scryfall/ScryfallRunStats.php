<?php

namespace App\Services\Scryfall;

/**
 * Process-local static bag of stats produced by sub-commands during a
 * `scryfall:update` run, surfaced by `UpdateEverything` in its
 * end-of-run summary.
 *
 * Why static: sub-commands are invoked via `$this->call('scryfall:*')`
 * within the same PHP process, so static state is the simplest way to
 * pass a counter from a sub-command's service back to the orchestrator
 * without DI plumbing or cache I/O.
 *
 * `UpdateEverything` calls `reset()` at the top of every run.
 */
class ScryfallRunStats
{
    public static int $relationsRetargeted = 0;

    public static int $relationsSkippedComponent = 0;

    public static int $relationsSkippedOrphan = 0;

    public static int $cardImagesDownloaded = 0;

    public static int $cardImagesSkipped = 0;

    public static int $cardImagesFailed = 0;

    public static int $artCropsDownloaded = 0;

    public static int $artCropsSkipped = 0;

    public static int $artCropsFailed = 0;

    /**
     * Stale cached assets (art crops, card faces, set icons) that could
     * not be deleted — almost always a filesystem permission problem.
     * Non-fatal, see {@see ScryfallService::deleteStaleFile()}.
     */
    public static int $staleFilesUndeletable = 0;

    /**
     * Set icon and symbol SVGs downloaded — only missing ones are, see
     * {@see ScryfallService::downloadSvg()}.
     */
    public static int $svgDownloaded = 0;

    /**
     * Set icon and symbol SVGs that could not be downloaded. Non-fatal,
     * see {@see ScryfallService::downloadSvg()}.
     */
    public static int $svgDownloadsFailed = 0;

    /**
     * Superseded image versions and set icons deleted after the swap,
     * see {@see ImageDownloadService::deleteSuperseded()}.
     */
    public static int $supersededFilesDeleted = 0;

    /**
     * Connections a bulk download needed beyond its first — a resume after
     * a dropped connection, or another try after one that failed to open.
     * Non-zero means Scryfall's CDN stumbled and the run got past it, see
     * {@see ScryfallService::streamJsonl()}.
     */
    public static int $bulkReconnects = 0;

    /**
     * `oracle_cards` columns whose oracle-tag sync failed, found nothing
     * or classified nothing, and so kept the previous run's values, see
     * {@see OracleTagsService::keepPreviousValues()}. Column → reason.
     *
     * @var array<string, string>
     */
    public static array $oracleTagColumnsCarriedOver = [];

    public static function reset(): void
    {
        self::$bulkReconnects = 0;
        self::$oracleTagColumnsCarriedOver = [];
        self::$relationsRetargeted = 0;
        self::$relationsSkippedComponent = 0;
        self::$relationsSkippedOrphan = 0;
        self::$cardImagesDownloaded = 0;
        self::$cardImagesSkipped = 0;
        self::$cardImagesFailed = 0;
        self::$artCropsDownloaded = 0;
        self::$artCropsSkipped = 0;
        self::$artCropsFailed = 0;
        self::$staleFilesUndeletable = 0;
        self::$svgDownloaded = 0;
        self::$svgDownloadsFailed = 0;
        self::$supersededFilesDeleted = 0;
    }
}
