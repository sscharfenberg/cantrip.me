<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ContentSecurityPolicy;
use App\Services\CspReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Collects the Content-Security-Policy violations browsers report
 * ({@see ContentSecurityPolicy} names this endpoint in `report-uri` and
 * `report-to`) into the `csp` log (`ct logs --csp`).
 *
 * Browsers send reports without cookies and expect no answer, so every
 * request gets a 204: an unreadable body, an oversized one and a report
 * that is filtered out alike. The route is stateless and throttled per IP;
 * the log holds no IP ({@see CspReportService} for what it keeps).
 */
class CspReportController extends Controller
{
    /** Bytes read at most; a real report body is a few hundred to a few thousand. */
    public const MAX_BODY_BYTES = 65536;

    public function __invoke(Request $request): Response
    {
        $body = $request->getContent();
        if (strlen($body) <= self::MAX_BODY_BYTES) {
            foreach (CspReportService::reports($body, $request->getHost()) as $report) {
                Log::channel('csp')->warning('CSP violation', $report);
            }
        }

        return response()->noContent();
    }
}
