# Artisan commands

Project-specific commands for Scryfall data sync and image management. Standard Laravel commands (`migrate`, `tinker`, etc.) are not documented here.

## Scryfall sync

### `php artisan scryfall:update`

Orchestrates the full Scryfall sync via the **shadow-table swap flow**: builds every truncate-rebuild table in `*__shadow` siblings, validates FK integrity and row counts, then swaps the shadows in within one transaction that drops the FKs into them, renames the tables and re-adds the FKs. The site stays fully usable throughout — DB churn is invisible to users, the swap itself is sub-second, and a mid-flight failure leaves the live tables byte-for-byte untouched. **No maintenance mode** (`down`/`up`).

Warning: streams ~475 MB of gzipped bulk data from Scryfall per run (~23 MB `oracle_cards` + ~73 MB `default_cards` + ~5 MB `rulings` + ~372 MB `all_cards`). Every run re-fetches from Scryfall — no on-disk caching of bulk data in any environment. Scryfall serves the bulks as gzipped JSON Lines (`.jsonl.gz`); `ScryfallService::streamJsonl()` inflates and decodes them one line at a time, so peak memory stays in the tens of MB regardless of bulk size. A download that ends early (a dropped connection on Scryfall's CDN) is resumed from the byte it reached, and a connection that fails to open or answers 429/5xx is tried again — five attempts in a row without data, then the step fails; the end-of-run summary counts the extra connections under "Bulk downloads".

Execution order:

```
cleanup                 → (drop any leftover __shadow / __retired from a failed prior run)
createLike              → create all 12 shadow tables (empty)
scryfall:bulk           → bulk_data__shadow (writes download URIs)
scryfall:sets           → sets__shadow (HTTP fetch + set icon SVGs)
scryfall:symbols        → symbols__shadow (HTTP fetch + symbol SVGs)
scryfall:oracle         → oracle_cards__shadow + oracle_card_faces__shadow + legalities__shadow
scryfall:oracle-tags    → UPDATEs oracle_cards__shadow with otag-derived columns
scryfall:translations   → oracle_card_translations__shadow + oracle_card_face_translations__shadow (streams ~2.5 GB all_cards from Scryfall)
scryfall:default_cards  → default_cards__shadow + default_card_relations__shadow + artists__shadow
scryfall:rulings        → rulings__shadow
scryfall:images         → downloads art crops + card images to disk (no DB writes)
scryfall:resolve-paths  → UPDATEs default_cards__shadow.image columns to local paths
validate orphans        → LEFT JOINs every FK relation against the shadow build
validate row counts     → no shadow table empty while live has rows, none lost >10% of ≥1 000 rows
captureForeignKeys      → snapshot every FK referencing the 12 swap tables (pg_constraint)
analyzeShadows          → planner statistics for the shadow tables
── one transaction ──────────────────────────────────────────────────────────────────────────────
dropForeignKeys         → drop them, since an FK follows its parent table through a rename
validateSchema          → no live swap table changed columns or indexes since its shadow was created (a deploy migrating it
                          mid-run would be undone by the swap) — rerun the sync if this aborts
swap                    → 12 lives → __retired, 12 shadows → live, drop the __retired tables, give the new tables the
                          live index names back
addForeignKeys          → re-add the captured FKs, validating every row against the new tables
── commit; any failure above rolls all of it back ───────────────────────────────────────────────
pruneSuperseded         → delete the image versions and set icons the swap superseded and .part leftovers on the SVG disks
                          (card images and symbols on production only — staging shares those folders); scan for orphans
                          and warn with the --prune command if any (orphans are never deleted from this flow); a failure
                          here alerts but does not fail the run — the new data is already live
scryfall:cache          → refresh welcome-page Scryfall stats cache + banned & restricted lists
end-of-run summary      → row counts per table, oracle-tag classifications, FK preservation, superseded files, image-orphan totals, runtime
```

**Pre-swap checks.** The swap only happens when both checks pass; otherwise the run fails with an alert and live stays as it was. The orphan check covers every FK, including user data pointing at Scryfall cards. The row-count check catches a step that wrote nothing or far too little: a shadow table may not be empty while its live table has rows, and a table with at least 1 000 live rows may not lose more than 10% of them. When a change to what is imported shrinks a table on purpose, run `php artisan scryfall:update --allow-shrink` once; it logs the shrink and swaps anyway.

**FK constraints around the swap.** Postgres DDL is transactional, so the drop, the renames and the re-add commit together or not at all: a failure anywhere — a schema change, a re-added constraint the new data violates, a killed process — leaves live and its constraints exactly as they were. Every statement in the swap waits at most 10 s for a lock (`lock_timeout`), so a long-running query cannot hold the site behind the swap's locks; the run fails with an alert instead and can be rerun. The failure alert is sent after the rollback, under the name of the step that failed.

**Failure alerts.** Every step that fails sends `ScryfallUpdateFailedNotification` by mail and to Discord, each on its own, so a mail server that is down cannot swallow the Discord message. A scheduled run that exits non-zero without having alerted (a fatal error, a killed process) is alerted by the schedule's `onFailure` hook instead, and a 04:00 run that falls into maintenance mode (a deploy, a manual `php artisan down`) is skipped with an alert naming the command to run by hand once the site is up — Laravel would otherwise drop it without a trace. A step that cannot complete — a bulk type missing from Scryfall's catalog, for example — fails rather than logging and carrying on. One problem the run survives alerts too, without failing it: an oracle-tag column kept from the previous run.

The summary block is emitted at the very end of the run as a single formatted block (dividers + grouped sections) so the totals are visible at a glance without scrolling back through 232k+ image-resolution log lines. It's written **both** to the console and to the `scryfall` daily logfile as one multi-line entry; the scheduled run appends its console output to `storage/logs/cron-scryfall.log` as well. The **Images** sections break down card faces and art crops separately into processed / downloaded / skipped / failed (sourced from `ScryfallRunStats`, populated by `ImageDownloadService`).

**Scheduling.** Runs **daily at 04:00** (app timezone, Europe/Berlin) in production, through the Laravel scheduler in `routes/console.php` (see [Scheduled tasks](#scheduled-tasks)):

```php
Schedule::command('scryfall:update')
    ->dailyAt('04:00')
    ->environments(['production'])
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/cron-scryfall.log'))
    ->onFailure(/* logs an error to the scryfall channel */);
```

Daily is the useful maximum: Scryfall regenerates its bulk files (and card prices) roughly every 24 h, so a faster cadence has nothing new to fetch. Bandwidth is a non-issue — ~3 GB/day ingress ≈ 90 GB/month, and image downloads are incremental (only genuinely new printings are fetched; anything already cached is skipped). A full run takes about 5 minutes, longer when a new set brings many images to download, with zero user-facing downtime thanks to the shadow swap.

`withoutOverlapping(60)` is the overlap guard. The run *starts* by dropping any leftover `*__shadow` / `*__retired` tables (crash recovery), so a second run starting while one is still building would drop its shadow tables out from under it. The guard is a cache lock the app owns; its 60-minute TTL lets a hard-killed run, which never releases the lock, block nothing beyond that hour. A manual run does not take the lock, so don't start one shortly before 04:00. Console output is appended to `storage/logs/cron-scryfall.log`, so a failure before the command can log anything still leaves a trace.

Manual runs on production use the scheduler's user, `cantrip`: `ct artisan scryfall:update --prod` from the workstation (it runs `sudo -u cantrip php …/artisan` on the server; keep the session open for the ~5 minutes). Staging does not run this job on a schedule — it shares most Scryfall assets with prod — and is synced by a manual run when needed: `ct artisan scryfall:update`.

### `php artisan scryfall:sets`

Fetches all sets from `/sets` and inserts into `sets`. Downloads set icon SVGs to the `set` storage disk if not already cached. A set's icon file carries Scryfall's timestamp (`{code}--{timestamp}.svg`); a new one is downloaded next to the old one, which `scryfall:update` deletes after its swap. An icon that cannot be downloaded (timeout, error status) is logged and counted ("SVG downloads failed" in the run summary) and the set keeps its older icon; the step carries on. Shadow target only: `--target=live` (the default) is refused before Scryfall is contacted, because Postgres will not truncate a table user data references — run it through `scryfall:update`.

### `php artisan scryfall:symbols`

Fetches all mana and ability symbols from `/symbology` and inserts into `symbols`. Downloads symbol SVGs to the `symbol` storage disk if not already cached. A symbol that cannot be downloaded is logged and counted, and the next run tries again; the step carries on. Supports `--target=live|shadow`.

### `php artisan scryfall:bulk`

Fetches bulk-data metadata from Scryfall (download URLs, expected filesizes) and stores in `bulk_data`. Required by `scryfall:oracle` / `scryfall:default_cards` / `scryfall:rulings` to find the correct download URLs. Supports `--target=live|shadow`.

### `php artisan scryfall:oracle`

Streams the gzipped `oracle_cards` bulk (~23 MB) directly from Scryfall — no on-disk file. Writes `oracle_cards__shadow` / `oracle_card_faces__shadow` / `legalities__shadow`, which the orchestrator created empty, and stream-parses every card. Card-level fields including `produced_mana` live on `oracle_cards`; per-face data on `oracle_card_faces`. Image columns are stored as Scryfall URLs; local path resolution happens later via `scryfall:resolve-paths`. Shadow target only: `--target=live` (the default) is refused before Scryfall is contacted, because Postgres will not truncate a table user data references — run it through `scryfall:update`.

### `php artisan scryfall:oracle-tags`

Syncs every Scryfall oracle-tag → `oracle_cards` column mapping in one pass. Each mapping is a strategy under `App\Services\Scryfall\OracleTagSyncs\` — the orchestrator (`OracleTagsService`) handles the API call, pagination, ≥1s pacing, and transactional apply once; strategies just describe the tag (and optionally a narrower search `query()`), target column, clear value, and per-card value derivation.

Three strategies ship today:

- **`BooleanOracleTagSync`** — boolean column, presence in the search means `true`. Used for `mass-land-denial` → `oracle_cards.mld` (drives the bracket auto-suggest hint on the deck-edit page). Add a new boolean tag by registering one more `BooleanOracleTagSync(tag: '…', column: '…')` in the orchestrator's constructor.
- **`FetchPatternOracleTagSync`** — string column, value derived by parsing each card's oracle text. Powers `otag:fetchland` → `oracle_cards.fetch_pattern`. Pattern format (always WUBRG-sorted):
  - `basic` — any basic land (Fabled Passage, Evolving Wilds, Field of Ruin, …)
  - `basic:<colors>` — basic of one or more specific land types (Bant Panorama → `basic:WUG`)
  - `typed:<colors>` — typed land (basic OR non-basic) with one of the listed land subtypes (Polluted Delta → `typed:UB`); "a land card with a basic land type" is `typed:WUBRG` (Potential Horizon), and a non-basic type in the list adds no colour (The Cave of Two Lovers' "a Mountain or Cave card" → `typed:R`)
  - `any` — any land card, no type filter (Urza's Cave)
- **`LandSearchPatternOracleTagSync`** — the same parse and grammar for non-land cards that search their own library for a land. Powers `otag:tutor-land -type:land o:"search your library"` → `oracle_cards.land_search_pattern` (Three Visits → `typed:G`, Farseek → `typed:WUBR`, Rampant Growth / Cultivate → `basic`). Lands stay on the curated `fetchland` tag because the wider `tutor-land` tag also holds Ghost Quarter and Flagstones of Trokair. `o:` skips reminder text, so landcyclers and opponent-search removal (Path to Exile) drop out of the query; reminder text is also stripped before parsing. Searches of several zones ("your library and/or graveyard for…") count like library searches. Only searches that end onto the battlefield or in hand are parsed — a land that is exiled (Strata Scythe), put on top (Treefolk Harbinger) or milled supplies no colour. The ~40 cards the parser cannot classify are logged at info rather than warning (`expectsUnclassified()`), so the fetchland sync's warnings stay meaningful. Feeds the deck page's Karsten source weighting (two-mana ramp ¾ of a source from MV 3, three-mana ramp ¼ at MV 4 and ½ from MV 5).

Tags are not in Scryfall's bulk data — only reachable via `/cards/search?q=otag:<slug>`. The orchestrator paginates with ≥1s delay between every Scryfall call (across pages AND across syncs in the same run) and applies in a single transaction per sync (clear column → bulk-update grouped values in 1 000-id chunks). A sync that fails, finds no cards (taxonomy probably renamed) or cannot classify a single one of them (cards reworded) **keeps the previous values** rather than zeroing the column: run standalone, the live column is left untouched; inside `scryfall:update`, whose freshly imported shadow table starts out cleared, the values are copied over from the live table and an alert names the column and the reason, since a renamed tag would otherwise go stale unnoticed. The end-of-run summary lists those columns under "Oracle tags — kept from the previous run".

Runs in `scryfall:update` immediately after `scryfall:oracle` so the freshly inserted `oracle_cards` rows can be flagged in place. Supports `--target=live|shadow`.

### `php artisan scryfall:translations`

Imports foreign-language card-name translations from Scryfall's `all_cards` bulk (~372 MB gzipped) into `oracle_card_translations` (one row per `(oracle_card_id, lang)`) and `oracle_card_face_translations` (one row per `(oracle_card_id, face_index, lang)`). Drives the deck card-add / collection-add / commander search services so a German user can find "Blitzschlag" → Lightning Bolt.

Streams the gzipped `all_cards` bulk (~372 MB, ~2.5 GB inflated) directly from Scryfall — same pattern as the other three bulk imports, just with a much larger payload that makes streaming non-negotiable rather than merely preferable.

Reversible cards (no top-level `oracle_id`) are read through their faces: each side is its own single-faced card and gets that card's name translation and face-0 translation. Skips English printings (already in `oracle_cards.name`), printings whose `oracle_id` is unknown (defensive — tokens, etc.), and reprints with a duplicate `(oracle, lang)` or `(oracle, face_index, lang)` key (first occurrence wins). Bulk-inserts deduped rows in 1 000-row chunks at end of walk.

Peak RAM ≈ ~65 MB (both buffers kept in scope across the full walk so dedupe can't be partial). End-of-run log line summarizes skip counts and dedupe hits.

Supports `--target=live|shadow`. The orchestrator invokes this with `--target=shadow` so FK lookups resolve against `oracle_cards__shadow` / `oracle_card_faces__shadow`.

### `php artisan scryfall:default_cards`

Streams the gzipped `default_cards` bulk (~73 MB) directly from Scryfall — no on-disk file. Writes `default_cards__shadow` / `default_card_relations__shadow` / `artists__shadow`, which the orchestrator created empty, and stream-parses every card. Image columns are stored as Scryfall URLs; resolution happens later via `scryfall:resolve-paths`.

`all_parts` (Scryfall's printing-level edges to related cards — tokens, meld parts, meld results, combo pieces) is captured during the same file walk into `default_card_relations`. Edges are buffered in memory and bulk-inserted (in 5 000-row chunks to stay under the 65 535-placeholder per-statement cap) once at end-of-walk.

**Orphan re-targeting.** Scryfall emits ~1 979 edges per bulk where `all_parts.id` references a printing not in `default_cards` (foreign-language UUID, excluded layout, printing variant Scryfall didn't pick for the bulk, etc.). `flushRelationsBuffer` rewrites these orphan edges to point at a valid printing of the same card: one whose name and type line match the `all_parts` entry, or — where several cards share them, as tokens do — one printed in the source card's set or its token set. An edge with no single right target is dropped (3 of ~2 100 orphans on the 2026-11-12 bulk) rather than pointed at a token with the wrong power or colour. A re-targeted edge points at the card's printing in the source card's set or token set when there is one, so the deck view shows the matching token art. Surfaced in console output as `re-targeted N orphan default_card_relations edges to default printings of the same oracle.`

Shadow target only: `--target=live` (the default) is refused before Scryfall is contacted, because Postgres will not truncate a table user data references — run it through `scryfall:update`.

### `php artisan scryfall:rulings`

Streams the gzipped `rulings` bulk (~5 MB) directly from Scryfall — no on-disk file. Truncates `rulings` and stream-parses every ruling. Pre-loads existing `oracle_cards.id` values into an in-memory hash so rulings whose `oracle_id` doesn't reference a card we have (tokens, etc.) are silently skipped without per-row FK lookups. Inserts in 500-row batches. Supports `--target=live|shadow`.

### `php artisan scryfall:images`

Walks the `default_cards` table looking for rows that still have Scryfall URLs (i.e. images not yet cached locally). Downloads art crops to the `art-crops` disk and card images to the `card-images` disk. Does not modify the database — that is the job of `scryfall:resolve-paths`.

Long-running:

* ~8 hours on a cold cache (initial download of all images)
* ~20 seconds on a hot cache (no images need downloading)

Total image cache currently ~28 GB.

**New versions.** When Scryfall re-dates an image, the new version is downloaded next to the old one, never in its place: during a shadow build the live rows still point at the old file, and if the download fails it is still the best image there is. `scryfall:update` deletes the superseded version after its swap — on production only, because staging shares the image folders and production's rows may still point at the version a staging run superseded. Every download is written to a hidden `.<name>.part` file and renamed into place, so a full disk or a killed process cannot leave a cut-short image that would count as cached forever; an empty response counts as a failure.

**WebP.** Scryfall serves WebP since 2026-10 and drops most JPEG keys on 2027-01-01. New images are downloaded in whatever format their URL names (WebP for current data). A cached image counts as current when card, timestamp and face match, whatever its format — a JPEG cached before the switch carries the same timestamp as the WebP in the bulk, so it is not fetched again.

Supports `--target=live|shadow`. The orchestrator invokes this with `--target=shadow` so newly-imported cards (sitting in `default_cards__shadow` with `https://…` URLs) are discoverable — querying live during a shadow build would return zero rows (every live row has already been resolved to a local path by the previous swap), and the new cards would survive the upcoming swap pointing at the Scryfall CDN with no local cache. The shadow query joins `sets__shadow` on `set_id` so brand-new sets are resolvable too.

### `php artisan scryfall:resolve-paths`

Walks `default_cards` looking for rows that still have Scryfall URLs in their image columns. For each row, checks if the corresponding local file exists on disk and, if so, updates the database column to the local path (e.g. `/art-crops/lea/uuid--1709234567.webp`, or `.jpg` for an image cached before the WebP switch). When a card has several versions on disk, the one its URL names wins (in any format); an older one is taken only when the new download failed, so the card keeps its previous image instead of linking Scryfall's CDN. Uses `chunkById()` (NOT `chunk()`) — OFFSET pagination silently skips rows once the WHERE result-set shrinks under updates. Supports `--target=live|shadow`.

### `php artisan scryfall:cache`

Refreshes the welcome-page Scryfall stats cache (full-table COUNTs of `oracle_cards` / `default_cards` / `sets` / `artists`, plus recursive `find` + `du` over the on-disk art-crop and card-image directories). The result is keyed under `welcome.scryfallStats` and stored with `Cache::forever`, so it stays valid until the next sync explicitly replaces it.

It also rebuilds the banned & restricted lists behind the public `/b+r` page (`BannedRestrictedService::CACHE_KEY`, a day-long TTL as a backstop). That key is versioned (`bannedRestricted.lists.v2`) because no deploy clears the cache — bump it whenever the cached shape changes.

`scryfall:update` runs this as its final step. Run manually if you've wiped the cache table or otherwise need to repopulate the entry without doing a full sync — takes a few seconds at most.

## Maintenance commands

### `php artisan scryfall:gc-images`

Garbage-collects art crop and card image files that no live card points at (`ImageOrphanScanner`):

- **Cards entirely removed from `default_cards`** (Scryfall data corrections, foreign-language reshuffles, etc.).
- **Cards moved to another set.** Images live under `{set code}/`, so the next run downloads the image into the new set's folder and the copy in the old folder is left behind.
- **Images the card no longer has** — a back face after a printing lost it, an art crop Scryfall dropped.
- **`.part` files** a killed download left.
- **Superseded versions** — an image older (by the timestamp in its filename) than the one the card's row names, while that one is on disk. `scryfall:update` deletes these itself after its swap; they only pile up when a run aborted after its image step. A newer version that is not live yet, a card's last remaining image, and every version of an image whose row still holds a Scryfall URL are kept.

Run it on production: the image folders are shared with staging, whose dataset lags behind, so a prune there would delete images that production's newer data points at.

Defaults to **dry-run** (reports counts, deletes nothing). Pass `--prune` to actually delete. `--art-crops-only` / `--card-images-only` to limit scope. Run periodically — monthly cron is plenty.

### `php artisan notifications:test-failure-alert`

Dispatches a synthetic `ScryfallUpdateFailedNotification` (mail + Discord embed) to verify the alert pipeline in isolation. Options:

* `--channel=mail|discord|both` (default `both`)
* `--command=<name>` (default `scryfall:oracle`) — embedded in the alert as the failing command

Used to verify mail+Discord wiring without breaking a real `scryfall:update` run.

## Database backups

Self-managed Postgres backup pair, restorable in place via `db:restore` so the round-trip is actually testable.

Both commands work in every environment, but the daily schedule only fires in `production` so staging doesn't accumulate dumps from a DB it mostly mirrors anyway. Test on staging by running `php artisan db:backup` / `db:restore` manually.

Backups land in `config('cantrip.db_backup.path')` (default `storage/app/db-backups`). Retention is `config('cantrip.db_backup.retention_days')` (default 7), overridable per-env via the `DB_BACKUP_RETENTION_DAYS` env var.

On production a nightly restic run copies these dumps to the server's USB disk and to Backblaze B2, and every scheduled run pings a healthchecks.io check (`HEALTHCHECKS_DB_BACKUP_URL`; `/fail` when the dump failed) — see [docs/deployment.md](deployment.md#backups).

Credentials reach the client tools through a 0600 temp password file named in `PGPASSFILE` (`App\Services\PostgresCredentials`), so the DB password never appears in `ps` or `/proc/<pid>/cmdline`; the file is deleted when the tool exits.

### `php artisan db:backup`

Dumps the configured Postgres database via `pg_dump --format=custom` — compressed, and restorable table by table — then prunes anything beyond the retention window.

Directory layout after a few days:

```
db-backup-2026-05-17.dump   ← today's dump (mode 0640)
db-backup-2026-05-16.dump
…
db-backup-2026-05-11.dump   ← oldest still inside the 7-day window
```

Anything dated more than `retention_days` before today is unlinked on every run.

Options:

* `--retention-days=<n>` — override the retention window for this run (does not change the persisted config).

Scheduled daily at 00:15 in production via `routes/console.php`. Logs to the `schedule` channel (`storage/logs/schedule.log`, 14-day rotation): info on start/finish + bytes written, error + non-zero exit on failure.

### `php artisan db:restore`

Restore from a `db:backup` dump. **Strictly manual** — no schedule, no automation. Listed via Laravel Prompts with newest-first ordering; pick one, confirm at the destructive-operation prompt, and `pg_restore` replaces every table in the dump.

Picker labels show filename + age + size:

```
db-backup-2026-05-17.dump (today) — 12.41MB
db-backup-2026-05-16.dump (1 day ago) — 12.34MB
```

`pg_restore --clean --if-exists --single-transaction --exit-on-error --no-owner --no-acl`: each object in the dump is dropped and recreated, the whole restore is one transaction (an error rolls it back and the database stays as it was), and ownership goes to the role running it, so a production dump restores into the staging database too.

Options:

* `--file=<path>` — restore a specific file directly, skipping the picker. Useful for scripting or restoring from a path outside the backup directory.
* `--force` — skip the destructive-operation confirmation prompt. Picker still applies unless `--file` is also passed.

Logs to the `schedule` channel: info on start/done, error + non-zero exit on failure.

**Verifying a backup is actually restorable** — pick today's dump, hit "yes" at the prompt, and check the app still works. Tables only in the current DB but not the dump are left untouched (rare in practice).

## Scheduled tasks

Laravel's task scheduler handles recurring jobs. On the server, `cantrip-prod-schedule.service` runs `schedule:work` as `cantrip`, which starts `schedule:run` every minute, for production only — staging runs no scheduler, so the tasks marked "all" below run on production alone (see [docs/deployment.md](deployment.md#scheduler)).

Laravel determines internally which scheduled tasks are due. Scheduled tasks are defined in `routes/console.php`; times are in the app timezone (Europe/Berlin):

| Schedule | When | Environments |
|---|---|---|
| `CleanupTempUploads` job | daily at 00:00 | all |
| `db:backup` command | daily at 00:15 | production only |
| `session-gc` (expired session rows) | daily at 03:00 | all |
| `model:prune` for `User` (accounts unverified for 30 days that own nothing) | daily at 03:15 | all |
| `scryfall:update` command | daily at 04:00 | production only |
