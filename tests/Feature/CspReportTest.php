<?php

namespace Tests\Feature;

use App\Http\Controllers\CspReportController;
use App\Services\CspReportService;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The endpoint browsers report Content-Security-Policy violations to: both
 * report formats, what of a report reaches the `csp` log and what never does.
 */
class CspReportTest extends TestCase
{
    private const DECK = '0f8c2a4e-7d1b-4c3a-9e5f-2b6d8a1c3e7f';

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        config(['logging.channels.csp' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        $this->log = Log::channel('csp')->getLogger()->getHandlers()[0];
    }

    #[Test]
    public function a_report_uri_report_is_logged_without_query_or_ids(): void
    {
        $this->report('application/csp-report', ['csp-report' => [
            'document-uri' => 'http://localhost/decks/'.self::DECK.'/cards/12?tab=stats#top',
            'referrer' => 'http://localhost/decks?q=secret',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src-elem',
            'original-policy' => "default-src 'self'",
            'disposition' => 'enforce',
            'blocked-uri' => 'https://evil.example/x.js?token=abc',
            'source-file' => 'http://localhost/build/assets/app-1a2b.js?v=1',
            'line-number' => 12,
            'column-number' => 34,
            'status-code' => 200,
            'script-sample' => '',
        ]])->assertNoContent();

        $this->assertSame([[
            'directive' => 'script-src-elem',
            'blocked' => 'https://evil.example/x.js',
            'document' => '/decks/{id}/cards/{n}',
            'source' => 'http://localhost/build/assets/app-1a2b.js:12:34',
            'disposition' => 'enforce',
            'sample' => null,
        ]], $this->logged());
    }

    #[Test]
    public function a_reporting_api_batch_logs_its_csp_violations(): void
    {
        $this->report('application/reports+json', [
            [
                'type' => 'csp-violation',
                'age' => 10,
                'url' => 'http://localhost/collection',
                'user_agent' => 'Mozilla/5.0',
                'body' => [
                    'documentURL' => 'http://localhost/collection',
                    'effectiveDirective' => 'style-src-attr',
                    'blockedURL' => 'inline',
                    'disposition' => 'report',
                    'sample' => str_repeat('color:red;', 10),
                    'statusCode' => 200,
                ],
            ],
            // Another report type, even one shaped like a violation, is not one.
            ['type' => 'intervention', 'url' => 'http://localhost/', 'body' => ['documentURL' => 'http://localhost/', 'effectiveDirective' => 'img-src', 'blockedURL' => 'data']],
        ])->assertNoContent();

        $this->assertSame([[
            'directive' => 'style-src-attr',
            'blocked' => 'inline',
            'document' => '/collection',
            'source' => null,
            'disposition' => 'report',
            'sample' => mb_substr(str_repeat('color:red;', 10), 0, 40),
        ]], $this->logged());
    }

    #[Test]
    public function a_batch_is_read_up_to_its_limit(): void
    {
        $violation = ['type' => 'csp-violation', 'body' => ['documentURL' => 'http://localhost/', 'effectiveDirective' => 'img-src', 'blockedURL' => 'data']];

        $this->report('application/reports+json', array_fill(0, CspReportService::MAX_REPORTS + 5, $violation))->assertNoContent();

        $this->assertCount(CspReportService::MAX_REPORTS, $this->logged());
    }

    #[Test]
    public function extensions_and_other_sites_are_not_logged(): void
    {
        $violation = fn (array $fields): array => ['csp-report' => [
            'document-uri' => 'http://localhost/dashboard',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'inline',
            ...$fields,
        ]];

        $this->report('application/csp-report', $violation(['blocked-uri' => 'chrome-extension://abcdef/inject.js']));
        $this->report('application/csp-report', $violation(['source-file' => 'moz-extension://1234/content.js']));
        $this->report('application/csp-report', $violation(['source-file' => 'safari-web-extension://1234/content.js']));
        $this->report('application/csp-report', $violation(['document-uri' => 'https://other.example/dashboard']));
        $this->assertSame([], $this->logged());

        $this->report('application/csp-report', $violation([]));
        $this->assertCount(1, $this->logged());
    }

    #[Test]
    public function an_unreadable_or_oversized_body_is_answered_and_ignored(): void
    {
        $this->call('POST', 'http://localhost/api/csp-report', server: ['CONTENT_TYPE' => 'application/csp-report'], content: 'not json')
            ->assertNoContent();
        $this->report('application/csp-report', ['csp-report' => 'not an object'])->assertNoContent();
        $this->report('application/csp-report', ['csp-report' => ['document-uri' => 'http://localhost/', 'effective-directive' => "img-src'; DROP"]])
            ->assertNoContent();
        $this->report('application/csp-report', ['csp-report' => [
            'document-uri' => 'http://localhost/',
            'effective-directive' => 'img-src',
            'blocked-uri' => str_repeat('x', CspReportController::MAX_BODY_BYTES),
        ]])->assertNoContent();

        $this->assertSame([], $this->logged());
    }

    #[Test]
    public function the_endpoint_is_stateless_and_throttled(): void
    {
        $body = ['csp-report' => ['document-uri' => 'http://localhost/', 'effective-directive' => 'img-src', 'blocked-uri' => 'data']];

        $this->report('application/csp-report', $body)
            ->assertNoContent()
            ->assertCookieMissing(config('session.cookie'))
            ->assertCookieMissing('XSRF-TOKEN');

        for ($i = 1; $i < 30; $i++) {
            $this->report('application/csp-report', $body)->assertNoContent();
        }
        $this->report('application/csp-report', $body)->assertTooManyRequests();
        $this->assertCount(30, $this->logged());
    }

    /**
     * @param  array<mixed>  $body
     */
    private function report(string $contentType, array $body): TestResponse
    {
        return $this->call('POST', 'http://localhost/api/csp-report', server: ['CONTENT_TYPE' => $contentType], content: json_encode($body));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function logged(): array
    {
        return array_map(fn (LogRecord $record): array => $record->context, $this->log->getRecords());
    }
}
