<?php

namespace App\Services;

use App\Http\Controllers\CspReportController;

/**
 * Turns the body of a browser's Content-Security-Policy report into the few
 * fields worth logging ({@see CspReportController}).
 *
 * Browsers send one of two formats: the `report-uri` one
 * (`application/csp-report`, one `{"csp-report": {...}}` object with
 * kebab-case keys) and the Reporting API's (`application/reports+json`, a
 * list of `{"type": "csp-violation", "body": {...}}` with camelCase keys).
 *
 * What is kept identifies the violation and nobody: the directive, the
 * blocked source and the script that tripped it (scheme, host and path; no
 * query), the page's path with ids masked, the disposition and the
 * browser's sample of an inline script (at most 40 characters, as browsers
 * send it). Dropped entirely are reports about a page on another host and
 * reports caused by browser extensions, which inject scripts and styles
 * into every page they touch and which the site can neither fix nor allow.
 */
final class CspReportService
{
    /** Reports kept from one request; a page view rarely causes more. */
    public const MAX_REPORTS = 20;

    private const EXTENSION_SCHEMES = [
        'chrome-extension',
        'moz-extension',
        'safari-extension',
        'safari-web-extension',
        'ms-browser-extension',
        'webkit-masked-url',
    ];

    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    /**
     * The violations a report body describes, about pages on `$host`.
     *
     * @return list<array{directive: string, blocked: string, document: string, source: ?string, disposition: string, sample: ?string}>
     */
    public static function reports(string $body, string $host): array
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return [];
        }

        $raw = isset($decoded['csp-report']) && is_array($decoded['csp-report'])
            ? [self::fromReportUri($decoded['csp-report'])]
            : array_map(self::fromReportingApi(...), array_slice(array_filter($decoded, 'is_array'), 0, self::MAX_REPORTS));

        return array_values(array_filter(array_map(
            fn (?array $report): ?array => $report === null ? null : self::normalize($report, $host),
            $raw,
        )));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private static function fromReportUri(array $report): array
    {
        return [
            'directive' => $report['effective-directive'] ?? $report['violated-directive'] ?? null,
            'blocked' => $report['blocked-uri'] ?? null,
            'document' => $report['document-uri'] ?? null,
            'source' => $report['source-file'] ?? null,
            'line' => $report['line-number'] ?? null,
            'column' => $report['column-number'] ?? null,
            'disposition' => $report['disposition'] ?? null,
            'sample' => $report['script-sample'] ?? null,
        ];
    }

    /**
     * @param  array<mixed>  $report
     * @return array<string, mixed>|null
     */
    private static function fromReportingApi(array $report): ?array
    {
        if (($report['type'] ?? null) !== 'csp-violation' || ! is_array($report['body'] ?? null)) {
            return null;
        }
        $body = $report['body'];

        return [
            'directive' => $body['effectiveDirective'] ?? null,
            'blocked' => $body['blockedURL'] ?? null,
            'document' => $body['documentURL'] ?? $report['url'] ?? null,
            'source' => $body['sourceFile'] ?? null,
            'line' => $body['lineNumber'] ?? null,
            'column' => $body['columnNumber'] ?? null,
            'disposition' => $body['disposition'] ?? null,
            'sample' => $body['sample'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{directive: string, blocked: string, document: string, source: ?string, disposition: string, sample: ?string}|null
     */
    private static function normalize(array $report, string $host): ?array
    {
        $directive = is_string($report['directive']) ? strtok(trim($report['directive']), ' ') : false;
        $document = is_string($report['document']) ? parse_url($report['document']) : false;
        if (! is_string($directive) || preg_match('/^[a-z-]{1,40}$/', $directive) !== 1
            || ! is_array($document) || strcasecmp($document['host'] ?? '', $host) !== 0) {
            return null;
        }

        $blocked = is_string($report['blocked']) ? $report['blocked'] : '';
        $source = is_string($report['source']) ? $report['source'] : null;
        if (self::isExtension($blocked) || ($source !== null && self::isExtension($source))) {
            return null;
        }

        if ($source !== null && $source !== '') {
            $source = self::location($source);
            if (is_int($report['line'])) {
                $source .= ':'.$report['line'].(is_int($report['column']) ? ':'.$report['column'] : '');
            }
        }

        return [
            'directive' => $directive,
            'blocked' => self::location($blocked),
            'document' => self::maskIds($document['path'] ?? '/'),
            'source' => $source === '' ? null : $source,
            'disposition' => $report['disposition'] === 'report' ? 'report' : 'enforce',
            'sample' => is_string($report['sample']) && $report['sample'] !== '' ? mb_substr($report['sample'], 0, 40) : null,
        ];
    }

    private static function isExtension(string $url): bool
    {
        $scheme = strtolower((string) strtok($url, ':'));

        return in_array($scheme, self::EXTENSION_SCHEMES, true);
    }

    /**
     * A URL as scheme, host and path, without query or fragment; a keyword
     * (`inline`, `eval`) or a bare scheme (`data`, `blob`) as it came.
     */
    private static function location(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return mb_substr(strtok($url, ':?#') ?: '', 0, 40);
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return mb_substr(strtolower($parts['scheme']).'://'.strtolower($parts['host']).$port.self::maskIds($parts['path'] ?? ''), 0, 200);
    }

    private static function maskIds(string $path): string
    {
        return mb_substr(preg_replace([self::UUID, '#/\d+(?=/|$)#'], ['{id}', '/{n}'], $path) ?? $path, 0, 200);
    }
}
