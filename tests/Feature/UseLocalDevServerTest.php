<?php

namespace Tests\Feature;

use App\Http\Middleware\UseLocalDevServer;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging's switch to the Vite dev server on the developer's machine: which
 * requests get it, where the URL comes from, and that the Content-Security-
 * Policy, which would block the dev server's scripts, steps aside for it.
 */
class UseLocalDevServerTest extends TestCase
{
    private const URL = 'http://localhost:5173';

    private const CSP = 'Content-Security-Policy';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withVite();
        Route::get('/dev-server-probe', fn () => Vite::isRunningHot() ? 'hot' : 'built');
        Route::get('/dev-server-probe/tags', fn () => Blade::render("@vite('resources/app/main.ts')"));
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('framework/dev-server.hot'));

        parent::tearDown();
    }

    #[Test]
    public function opting_in_loads_the_frontend_from_the_configured_dev_server(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);

        $response = $this->get('/dev-server-probe/tags?dev-server=on');

        $response->assertSee(self::URL.'/@vite/client', escape: false)
            ->assertSee(self::URL.'/resources/app/main.ts', escape: false)
            ->assertCookie(UseLocalDevServer::NAME, '1', encrypted: false)
            ->assertHeaderMissing(self::CSP);
    }

    /** Opting in survives a browser restart: a session cookie would not. */
    #[Test]
    public function the_cookie_lasts_thirty_days(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);
        $this->freezeTime();

        $cookie = $this->get('/dev-server-probe?dev-server=on')
            ->getCookie(UseLocalDevServer::NAME, decrypt: false);

        $this->assertSame(now()->addDays(30)->getTimestamp(), $cookie?->getExpiresTime());
    }

    #[Test]
    public function the_cookie_keeps_the_dev_server_on(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe')
            ->assertSeeText('hot')
            ->assertHeaderMissing(self::CSP);
    }

    #[Test]
    public function opting_out_serves_the_built_bundle_and_drops_the_cookie(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe?dev-server=off')
            ->assertSeeText('built')
            ->assertCookieExpired(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    #[Test]
    public function without_the_cookie_the_built_bundle_is_served(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);

        $this->get('/dev-server-probe')
            ->assertSeeText('built')
            ->assertCookieMissing(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    #[Test]
    public function nothing_changes_while_no_dev_server_is_configured(): void
    {
        config(['cantrip.dev_server.url' => null]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe?dev-server=on')
            ->assertSeeText('built')
            ->assertCookieMissing(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    #[Test]
    public function production_never_uses_a_dev_server(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, '1')
            ->get('/dev-server-probe?dev-server=on')
            ->assertSeeText('built')
            ->assertCookieMissing(UseLocalDevServer::NAME)
            ->assertHeader(self::CSP);
    }

    /**
     * The cookie only switches the dev server on; a value naming another host
     * must not decide where the page's scripts come from.
     */
    #[Test]
    public function the_url_comes_from_the_configuration_not_the_request(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);

        $this->withUnencryptedCookie(UseLocalDevServer::NAME, 'https://attacker.example')
            ->get('/dev-server-probe/tags')
            ->assertSee(self::URL.'/@vite/client', escape: false)
            ->assertDontSee('attacker.example');
    }

    #[Test]
    public function a_changed_url_rewrites_the_hot_file(): void
    {
        config(['cantrip.dev_server.url' => self::URL]);
        $this->get('/dev-server-probe?dev-server=on');

        config(['cantrip.dev_server.url' => 'http://localhost:5199']);
        $this->get('/dev-server-probe/tags?dev-server=on')
            ->assertSee('http://localhost:5199/@vite/client', escape: false);
    }
}
