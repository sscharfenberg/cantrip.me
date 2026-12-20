<?php

use App\Console\Commands\Scryfall\UpdateEverything;
use App\Jobs\CleanupTempUploads;
use App\Models\ApiViolation;
use App\Models\DeckAlert;
use App\Models\User;
use App\Services\Scryfall\ScryfallFailureAlert;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new CleanupTempUploads)->daily()->evenInMaintenanceMode();
// DB backup runs 15 minutes after the temp-upload cleanup so the two
// don't contend for I/O at midnight. Production-only — staging shares
// most assets with prod and we don't want a daily flood of staging
// dumps cluttering the disk. The command itself has no env gating, so
// running `php artisan db:backup` manually on staging still works for
// ad-hoc testing. evenInMaintenanceMode() so a prod deploy that
// catches midnight still gets its daily snapshot.
//
// The pings are a dead-man's switch on healthchecks.io: a dump that
// failed marks the check failed at once, and a night with no ping at all
// alerts when the check's grace time runs out. That second half is the
// one nothing else here can do — it is how a scheduler that stopped
// running (the service down, the box off) is noticed, since a task that
// never starts cannot report anything itself.
$dbBackupPing = config('services.healthchecks.db_backup');
Schedule::command('db:backup')
    ->dailyAt('00:15')
    ->environments(['production'])
    ->evenInMaintenanceMode()
    ->pingOnSuccessIf(filled($dbBackupPing), (string) $dbBackupPing)
    ->pingOnFailureIf(filled($dbBackupPing), rtrim((string) $dbBackupPing, '/').'/fail');

// Explicit nightly sweep of expired session rows. Laravel's lottery
// (config/session.php) already triggers gc() on ~2% of requests, so
// this is belt-and-suspenders rather than load-bearing — but it makes
// the cleanup deterministic instead of traffic-dependent.
Schedule::call(function () {
    $handler = app('session')->driver()->getHandler();
    $handler->gc(config('session.lifetime') * 60);
})->dailyAt('03:00')->name('session-gc');

Schedule::command('model:prune', ['--model' => [User::class, DeckAlert::class, ApiViolation::class]])->dailyAt('03:15');

// Nightly Scryfall sync. This replaces a line in /etc/cron.d/cantrip that
// wrapped the command in `flock -n /tmp/...` and threw its output away with
// `> /dev/null 2>&1`. That combination hid eight consecutive failures
// (2026-08-16..23): the runs bailed out of flock before Laravel booted, so
// there was nothing in any log and no notification — the breakage only
// surfaced when a later run got far enough to report itself.
//
// Both halves of that are fixed here. withoutOverlapping() takes a cache
// lock the app owns instead of a file in world-writable /tmp, where a
// leftover from a different unix user silently blocks every later run and
// systemd's tmpfiles reaper deletes it on its own schedule. And output is
// appended rather than discarded, so a failure that happens before the
// command can log anything still leaves a trace.
//
// The lock TTL matters: withoutOverlapping() defaults to 24 hours, so a
// hard-killed run (SIGKILL never gets to release the lock) would block
// every following night for a full day — the same shape of failure as the
// flock leftover. A full run takes 5 to 25 minutes, so 60 tolerates a
// pathologically slow one and still self-heals before the next attempt.
//
// Production-only, matching the cron line it replaces. 04:00 Europe/Berlin
// is 02:00 UTC in summer, which is when that line fired; the scheduler
// works in the app timezone, so this shifts by an hour across DST. Doesn't
// matter for a data sync, and it stays clear of db:backup and session-gc.
//
// The command alerts by mail on every step that fails. What it
// cannot report is its own death — a fatal error, an out-of-memory kill —
// so onFailure alerts for a non-zero exit the run did not already alert
// about; before() clears the previous run's marker first. A run that found
// another one holding the lock (a manual run past 04:00) has said so and
// exits with its own code, which the hook leaves alone.
//
// Nor can it report a run that never starts. Laravel drops an event in
// maintenance mode silently, so this one stays due then
// (evenInMaintenanceMode) and the skip() filter skips it with an alert —
// it still does not run while a deploy may be migrating.
$scryfallUpdate = Schedule::command('scryfall:update')
    ->dailyAt('04:00')
    ->environments(['production'])
    ->evenInMaintenanceMode()
    ->skip(fn (): bool => app(ScryfallFailureAlert::class)->skipWhileDownForMaintenance())
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/cron-scryfall.log'))
    ->before(fn () => app(ScryfallFailureAlert::class)->forgetSent());
$scryfallUpdate->onFailure(function () use ($scryfallUpdate): void {
    if ($scryfallUpdate->exitCode === UpdateEverything::ALREADY_RUNNING) {
        return;
    }
    Log::channel('scryfall')->error(
        'scheduled scryfall:update exited non-zero — see storage/logs/cron-scryfall.log.'
    );
    app(ScryfallFailureAlert::class)->sendUnlessAlreadySent();
});
