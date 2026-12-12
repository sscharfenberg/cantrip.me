<?php

namespace Tests;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use PDOException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->ignoreDevServer();
        $this->withoutVite();
        $this->ignoreDevServer();
    }

    /**
     * Points Vite at a hot file that never exists, so an `npm run dev` running
     * on the workstation (its `public/hot`) cannot switch tests to the dev
     * server and the Content-Security-Policy off. Called for the real instance,
     * which `withVite()` restores, and for the fake `withoutVite()` installs,
     * whose `useHotFile()` does nothing — hence the bound closure.
     */
    private function ignoreDevServer(): void
    {
        $path = storage_path('framework/no-dev-server-in-tests.hot');
        \Closure::bind(fn () => $this->hotFile = $path, app(Vite::class), Vite::class)();
    }

    /**
     * The one Postgres database a test may reset: the throwaway container of
     * `docker-compose.e2e.yml`, which CI starts too.
     */
    private const THROWAWAY_POSTGRES = 'cantrip_e2e';

    /**
     * Refuse to let a database-resetting trait near anything but in-memory
     * SQLite or the throwaway Postgres.
     *
     * `RefreshDatabase` runs `migrate:fresh` on any connection that is not in
     * memory, which drops every table — the Scryfall dataset and every user's
     * collection and decks alike. This runs before the traits do, so a test
     * run pointed at a real database by mistake (PHPUnit without
     * `--testsuite`, or with the wrong one) skips these tests instead of
     * wiping it. A skip inside a test's own `setUp()` comes too late: by then
     * `parent::setUp()` has already reset the database.
     */
    protected function setUpTraits()
    {
        $uses = $this->traitsUsedByTest ?? class_uses_recursive(static::class);
        $resets = isset($uses[RefreshDatabase::class])
            || isset($uses[DatabaseMigrations::class])
            || isset($uses[DatabaseTruncation::class]);

        if ($resets && ! $this->isInMemorySqlite() && ! $this->isThrowawayPostgres()) {
            $this->markTestSkipped('Resets the database, so it runs only against in-memory SQLite (`composer test`) or the throwaway Postgres (`composer test:postgres`).');
        }

        return parent::setUpTraits();
    }

    private function isInMemorySqlite(): bool
    {
        $connection = DB::connection();

        return $connection->getDriverName() === 'sqlite'
            && $connection->getConfig('database') === ':memory:';
    }

    /**
     * Whether the server itself says it is the throwaway test database: its
     * name, and a superuser role — the image makes `POSTGRES_USER` one, a
     * real server's application role never is. Asked of the server rather
     * than read from the config, so a tunnel or a cached config answering
     * on the expected port with another database fails both.
     */
    private function isThrowawayPostgres(): bool
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }

        try {
            $server = $connection->selectOne('select current_database() as name, (select rolsuper from pg_roles where rolname = current_user) as superuser');
        } catch (QueryException|PDOException) {
            return false;
        }

        return $server->name === self::THROWAWAY_POSTGRES && $server->superuser === true;
    }
}
