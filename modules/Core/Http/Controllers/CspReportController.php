<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Modules\Core\Security\SecurityConfig;

/**
 * Where browsers post what the content security policy would have blocked (#234), by `report-uri`
 * (application/csp-report) or `report-to` (application/reports+json). Each report becomes one error in the
 * log (a server logs at LOG_LEVEL=error, so a warning would be dropped, #440), so the step to enforce the policy rests on the log. The route sits outside the `web` group: no
 * session, no cookie, no CSRF token, and a per-address limit (bms.csp_reports_per_minute).
 *
 * Only the page's path (with any long token in it replaced), the directive, the blocked source's origin or
 * keyword and the script's path and line are logged: never a query string, which can carry an email address.
 */
class CspReportController
{
    /** At most this many reports of one post are logged. */
    private const MAX_REPORTS = 10;

    public function __invoke(Request $request): Response
    {
        $body = (string) $request->getContent();
        if ($body !== '' && strlen($body) <= SecurityConfig::int('csp_report_max_bytes')) {
            foreach (array_slice($this->reports(json_decode($body, true)), 0, self::MAX_REPORTS) as $report) {
                Log::error('Content security policy report', $report);
            }
        }

        return response()->noContent();
    }

    /** @return list<array{page: string, directive: string, blocked: string, source: string, line: int|null}> */
    private function reports(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }
        // report-uri: one object under "csp-report", with hyphenated names.
        if (isset($data['csp-report']) && is_array($data['csp-report'])) {
            $r = $data['csp-report'];

            return [$this->clean($r['document-uri'] ?? null, $r['effective-directive'] ?? $r['violated-directive'] ?? null, $r['blocked-uri'] ?? null, $r['source-file'] ?? null, $r['line-number'] ?? null)];
        }
        // report-to: a list of reports, each with its type and a camel-case body.
        $out = [];
        foreach ($data as $report) {
            if (is_array($report) && ($report['type'] ?? null) === 'csp-violation' && is_array($report['body'] ?? null)) {
                $b = $report['body'];
                $out[] = $this->clean($b['documentURL'] ?? null, $b['effectiveDirective'] ?? null, $b['blockedURL'] ?? null, $b['sourceFile'] ?? null, $b['lineNumber'] ?? null);
            }
        }

        return $out;
    }

    /** @return array{page: string, directive: string, blocked: string, source: string, line: int|null} */
    private function clean(mixed $page, mixed $directive, mixed $blocked, mixed $source, mixed $line): array
    {
        return [
            'page' => $this->path($page),
            'directive' => is_string($directive) && preg_match('/^[a-z-]{1,40}$/', $directive) === 1 ? $directive : '?',
            'blocked' => $this->source($blocked),
            'source' => $this->path($source),
            'line' => is_int($line) ? $line : null,
        ];
    }

    /** The path of an address, without query or fragment, its long segments (tokens) replaced. */
    private function path(mixed $url): string
    {
        $path = is_string($url) ? parse_url($url, PHP_URL_PATH) : null;
        if (! is_string($path) || $path === '') {
            return '';
        }
        $segments = array_map(fn (string $s) => strlen($s) >= 20 ? '{token}' : $s, explode('/', $path));

        return mb_substr(implode('/', $segments), 0, 200);
    }

    /** A blocked address as its origin only, or the browser's keyword (inline, eval, data, ...). */
    private function source(mixed $blocked): string
    {
        if (! is_string($blocked) || $blocked === '') {
            return '';
        }
        $scheme = parse_url($blocked, PHP_URL_SCHEME);
        $host = parse_url($blocked, PHP_URL_HOST);
        if (is_string($scheme) && is_string($host)) {
            $port = parse_url($blocked, PHP_URL_PORT);

            return mb_substr($scheme.'://'.$host.(is_int($port) ? ':'.$port : ''), 0, 200);
        }

        return preg_match('/^[a-z-]{1,20}$/', $blocked) === 1 ? $blocked : '?';
    }
}
