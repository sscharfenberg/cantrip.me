<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Production is served over HTTPS only, so its session cookie is marked
 * `Secure` without an `.env` line for it; every other environment keeps the
 * cookie usable over plain http unless told otherwise.
 */
class SessionCookieConfigTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->setEnv($name, $value === false ? null : $value);
        }
        parent::tearDown();
    }

    #[Test]
    public function the_cookie_is_https_only_in_production(): void
    {
        $this->assertTrue($this->secureWith(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => null]));
    }

    #[Test]
    public function it_is_not_elsewhere(): void
    {
        $this->assertFalse($this->secureWith(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => null]));
    }

    #[Test]
    public function an_explicit_setting_wins(): void
    {
        $this->assertFalse($this->secureWith(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false']));
        $this->assertTrue($this->secureWith(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => 'true']));
    }

    /**
     * Evaluate `config/session.php` under the given environment variables.
     *
     * @param  array<string, string|null>  $env
     */
    private function secureWith(array $env): mixed
    {
        foreach ($env as $name => $value) {
            $this->saved[$name] ??= getenv($name);
            $this->setEnv($name, $value);
        }

        return (require config_path('session.php'))['secure'];
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
