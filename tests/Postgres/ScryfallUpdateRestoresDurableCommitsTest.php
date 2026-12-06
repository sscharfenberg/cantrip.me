<?php

namespace Tests\Postgres;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

/**
 * `scryfall:update` builds with `synchronous_commit = off` and makes its
 * session wait for the disk again when a step fails, so the writes after
 * the failure — the lock's release, the alert's marker — are durable.
 * SQLite has no such setting.
 */
class ScryfallUpdateRestoresDurableCommitsTest extends PostgresTestCase
{
    #[Test]
    public function a_failed_build_step_leaves_the_session_waiting_for_the_disk(): void
    {
        $this->assertSame('on', DB::scalar('SHOW synchronous_commit'), 'the fixture needs a server that waits for the disk by default');
        Notification::fake();
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['object' => 'error'], 500)]);

        $failure = null;
        try {
            $this->artisan('scryfall:update')->run();
        } catch (Throwable $e) {
            $failure = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $failure, 'the bulk step was meant to fail');
        $this->assertSame('on', DB::scalar('SHOW synchronous_commit'));
    }
}
