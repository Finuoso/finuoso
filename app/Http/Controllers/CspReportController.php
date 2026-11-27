<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Where the browser says the policy was violated.
 *
 * The Content-Security-Policy has been enforced since 2026-09-20 with nothing
 * reporting, which means a violation in the field is *silent*: a blocked script
 * does not throw, it simply never runs, so the symptom is a control that quietly
 * does nothing. Twenty-four pages were walked in a real browser before
 * enforcement, but a beta is the first time the policy meets real extensions,
 * real translation tools and browsers nobody here has.
 *
 * Deliberately **outside** the auth group, because the browser posts these
 * without credentials and a report from the sign-in page is one of the more
 * interesting ones. That makes it an unauthenticated write endpoint, so it is
 * throttled hard and it writes *nothing* it was handed: the report is summarized
 * to a handful of known fields, each bounded, and dropped into the log. The
 * whole body is never persisted — a report is attacker-controlled input whose
 * only job is to be counted.
 */
class CspReportController extends Controller
{
    /**
     * The only fields taken, and the only ones worth acting on.
     *
     * Browsers disagree about the envelope — Chrome's legacy `report-uri` posts
     * `{"csp-report": {...}}` with hyphenated keys, the Reporting API posts an
     * array of `{"body": {...}}` with camelCase. Both are read, and anything
     * else is dropped rather than guessed at.
     */
    private const FIELDS = [
        'blocked-uri' => 'blockedURL',
        'violated-directive' => 'effectiveDirective',
        'document-uri' => 'documentURL',
        // The three that say *which* script was blocked. An inline violation
        // otherwise reads only `blocked-uri: inline`, which cannot tell an app
        // script missing its nonce from a browser extension injecting one, and
        // the first is a bug while the second is the policy working. The sample
        // arrives only because script-src carries 'report-sample', and browsers
        // cap it at 40 characters before it is bounded again here.
        'source-file' => 'sourceFile',
        'line-number' => 'lineNumber',
        'script-sample' => 'sample',
    ];

    /**
     * Where a script that is not this app's comes from.
     *
     * A password manager or other extension that injects an inline script into
     * every page produces one report per page view, so on a site with few
     * readers it can be nearly every line this endpoint writes and bury the one
     * violation that matters. A report naming one of these schemes is still
     * logged, at info rather than warning, so the two can be counted apart.
     */
    private const EXTENSION_SCHEMES = [
        'moz-extension:',
        'chrome-extension:',
        'safari-extension:',
        'safari-web-extension:',
    ];

    public function store(Request $request): Response
    {
        foreach ($this->reports($request) as $report) {
            $fields = [];

            foreach (self::FIELDS as $legacy => $modern) {
                $value = $report[$legacy] ?? $report[$modern] ?? null;

                if (is_int($value)) {
                    $value = (string) $value;
                }

                if (is_string($value) && $value !== '') {
                    // Bounded and stripped of control characters, the same
                    // treatment LogAuthEvent::scrub() gives a submitted email
                    // and for the same reason: this file is read by people and
                    // by tools, and a newline in it writes invented entries.
                    $fields[$legacy] = Str::limit(preg_replace('/[\x00-\x1F\x7F]/u', '', $value), 200);
                }
            }

            if ($fields === []) {
                continue;
            }

            if ($this->fromExtension($fields)) {
                Log::info('CSP violation (browser extension)', $fields);
            } else {
                Log::warning('CSP violation', $fields);
            }
        }

        // 204 whatever happened. The browser is not waiting on an answer and a
        // failure here must never be something a caller can learn from.
        return response()->noContent();
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function fromExtension(array $fields): bool
    {
        foreach (['source-file', 'blocked-uri'] as $field) {
            if (Str::startsWith(strtolower($fields[$field] ?? ''), self::EXTENSION_SCHEMES)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reports(Request $request): array
    {
        $payload = $request->json()->all();

        if (isset($payload['csp-report']) && is_array($payload['csp-report'])) {
            return [$payload['csp-report']];
        }

        // Reporting API: a list of envelopes, only some of which are ours.
        return collect(is_array($payload) ? $payload : [])
            ->filter(fn ($entry) => is_array($entry) && is_array($entry['body'] ?? null))
            ->filter(fn ($entry) => ($entry['type'] ?? 'csp-violation') === 'csp-violation')
            ->map(fn ($entry) => $entry['body'])
            // A bound on how much one post can write, since this is reachable
            // without signing in.
            ->take(10)
            ->values()
            ->all();
    }
}
