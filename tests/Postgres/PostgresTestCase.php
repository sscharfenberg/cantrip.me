<?php

namespace Tests\Postgres;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A test of what only Postgres can show — row locks, NULL ordering, session
 * settings — against the throwaway Postgres of `docker-compose.e2e.yml`.
 * `RefreshDatabase` resets it; {@see TestCase::setUpTraits()} lets it near
 * no other server.
 *
 * Locally: `npm run e2e:db:up`, then `composer test:postgres`. CI runs the
 * same in the "PHP tests on Postgres" job.
 */
abstract class PostgresTestCase extends TestCase
{
    use RefreshDatabase;

    /**
     * Whether setUp() got past the guard. PHPUnit calls tearDown() after a
     * test its setUp() skipped too — run without `--testsuite` against a
     * real server, the guard skips these tests — so a tearDown() that
     * empties tables or drops anything must check this first.
     */
    protected bool $onThrowawayPostgres = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Needs the throwaway Postgres: `npm run e2e:db:up`, then `composer test:postgres`.');
        }
        $this->onThrowawayPostgres = true;
    }
}
