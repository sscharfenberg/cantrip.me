<?php

namespace Tests\Postgres;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The guard in {@see TestCase::setUpTraits()} lets a database reset near
 * one Postgres only: the server must say it is `cantrip_e2e` and that the
 * test runs as a superuser. Each probe here connects to the same server as
 * something that fails one of the two.
 */
class ResetGuardTest extends PostgresTestCase
{
    private const ADMIN = 'pgsql_guard_admin';

    private const PROBE = 'pgsql_guard_probe';

    private const ROLE = 'cantrip_guard_probe';

    protected function tearDown(): void
    {
        if ($this->onThrowawayPostgres) {
            DB::purge(self::PROBE);
            $this->connectionLike(self::ADMIN, [])->statement('DROP ROLE IF EXISTS '.self::ROLE);
            DB::purge(self::ADMIN);
        }

        parent::tearDown();
    }

    #[Test]
    public function the_throwaway_database_passes(): void
    {
        $this->assertTrue($this->guardPasses());
    }

    #[Test]
    public function another_database_on_the_same_server_fails(): void
    {
        $this->connectionLike(self::PROBE, ['database' => 'postgres']);

        $this->assertFalse($this->guardPasses(self::PROBE));
    }

    #[Test]
    public function the_throwaway_database_as_an_application_role_fails(): void
    {
        $this->connectionLike(self::ADMIN, [])->statement('DROP ROLE IF EXISTS '.self::ROLE);
        $this->connectionLike(self::ADMIN, [])->statement('CREATE ROLE '.self::ROLE." LOGIN PASSWORD 'probe' NOSUPERUSER");
        $this->connectionLike(self::PROBE, ['username' => self::ROLE, 'password' => 'probe']);

        $this->assertFalse($this->guardPasses(self::PROBE));
    }

    /**
     * A connection to the same server as the default one, with the given
     * settings changed. Outside the test's transaction: a role must be
     * committed before anyone can log in as it.
     *
     * @param  array<string, string>  $changes
     */
    private function connectionLike(string $name, array $changes): Connection
    {
        config(["database.connections.$name" => [...config('database.connections.'.config('database.default')), ...$changes]]);

        return DB::connection($name);
    }

    private function guardPasses(?string $connection = null): bool
    {
        $default = config('database.default');
        if ($connection !== null) {
            config(['database.default' => $connection]);
        }

        try {
            return (new ReflectionMethod(TestCase::class, 'isThrowawayPostgres'))->invoke($this);
        } finally {
            config(['database.default' => $default]);
        }
    }
}
