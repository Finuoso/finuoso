<?php

namespace Tests\Feature;

use App\Support\ContentSecurityPolicy;
use App\Support\CspNonce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * A cross-cutting invariant rather than a page: every inline <script> the app
 * renders has to carry the nonce the policy header names, or it will simply stop
 * running the day the report-only policy is enforced — and it will do so
 * silently, on whichever page nobody reloaded during the change.
 *
 * The pages below are chosen to reach every *kind* of inline script: both
 * layouts, the pre-paint theme boot, a page-level module block, a component that
 * carries its own script (grid-zoom, feedback-modal) and the toast block in the
 * app layout's footer.
 */
class CspTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<array{0: string, 1: bool}> [path, needs a signed-in user]
     */
    public static function pages(): array
    {
        return [
            'sign in (guest layout)' => ['/login', false],
            'dashboard' => ['/dashboard', true],
            'budget planner' => ['/budget', true],
            'tracking worksheet' => ['/tracking', true],
            'savings goals' => ['/savings-goals', true],
            'settings: general' => ['/settings/general', true],
            'settings: appearance' => ['/settings/appearance', true],
            'settings: security' => ['/settings/security', true],
            'accounts' => ['/accounts', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_every_inline_script_on_the_page_carries_a_nonce(string $path, bool $auth): void
    {
        if ($auth) {
            $this->signIn();
        }

        $html = $this->get($path)->assertOk()->getContent();

        preg_match_all('/<script\b[^>]*>/i', $html, $matches);

        $this->assertNotEmpty($matches[0], "{$path} rendered no script tags at all — the assertion below would pass vacuously.");

        foreach ($matches[0] as $tag) {
            $this->assertTrue(
                str_contains($tag, 'nonce=') || str_contains($tag, 'src='),
                "A script tag on {$path} carries neither a nonce nor a src, so the enforced policy will drop it: {$tag}"
            );
        }
    }

    public function test_the_nonce_in_the_markup_is_the_one_the_header_names(): void
    {
        // The failure this exists for is quiet: two halves that each look right
        // on their own and never match. It is also why App\Support\CspNonce owns
        // the value rather than reading it back off Vite, which the test suite
        // replaces with a fake.
        $this->signIn();

        $response = $this->get('/dashboard')->assertOk();

        preg_match('/nonce="([^"]+)"/', $response->getContent(), $markup);

        $this->assertNotEmpty($markup, 'No nonce was rendered into the page at all.');
        $this->assertStringContainsString(
            "'nonce-{$markup[1]}'",
            $response->headers->get('Content-Security-Policy')
        );
    }

    public function test_the_nonce_is_unpredictable(): void
    {
        // A nonce that an attacker can guess, or that is constant across pages,
        // admits nothing a static allowlist would not — so it is no nonce at all.
        //
        // What is asserted is *this* half: the value is freshly drawn per
        // instance. That it is drawn once per **request** is the container's
        // doing (`scoped` in AppServiceProvider, one container per PHP-FPM
        // request) and cannot be shown from inside a test, because the test
        // harness deliberately reuses one application across several calls. The
        // test above already pins the half that would actually break a page:
        // that the markup and the header agree within one response.
        $this->assertNotSame((new CspNonce)->value(), (new CspNonce)->value());

        // And stable while that instance lives, or the page's own script tags
        // would disagree with each other.
        $nonce = new CspNonce;
        $this->assertSame($nonce->value(), $nonce->value());
    }

    public function test_the_whole_policy_is_enforced(): void
    {
        $this->signIn();

        $policy = $this->get('/dashboard')->headers->get('Content-Security-Policy');

        foreach ([
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            "object-src 'none'",
            'script-src',
        ] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }

        // There is no report-only header any more. It carried the full policy
        // while the inline handlers and Alpine's evaluator were being dealt
        // with, and leaving it behind would only invite reading it as the real
        // one.
        $this->assertNull($this->get('/dashboard')->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_script_src_admits_neither_unsafe_keyword(): void
    {
        // This is the property the whole exercise was for. 'unsafe-inline' would
        // readmit an injected <script> or `onerror=` outright — the account
        // takeover the policy exists to stop — and 'unsafe-eval' hands back the
        // string-to-code path. A change that appears to need either is a change
        // to think about rather than to make.
        $this->signIn();

        $policy = $this->get('/dashboard')->headers->get('Content-Security-Policy');

        preg_match('/script-src ([^;]+)/', $policy, $scriptSrc);

        $this->assertNotEmpty($scriptSrc);
        $this->assertStringNotContainsString("'unsafe-inline'", $scriptSrc[1]);
        $this->assertStringNotContainsString("'unsafe-eval'", $scriptSrc[1]);

        // style-src keeps 'unsafe-inline' deliberately — a nonce cannot admit a
        // style *attribute*, and there are ~38 of those. Asserted so that its
        // presence reads as a decision rather than as the same oversight.
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $policy);
    }

    public function test_no_blade_template_carries_an_inline_event_handler_attribute(): void
    {
        // An `onsubmit`/`onclick` attribute is inline script, and unlike a
        // <script> block it cannot carry a nonce — so one of these anywhere is
        // the difference between a policy that needs 'unsafe-inline' in
        // script-src and one that does not, which is most of the policy's value.
        // The thirteen that existed are now one delegated listener
        // (resources/js/confirm-submit.js); this is what stops a fourteenth.
        //
        // Scanned over the *sources* rather than over rendered pages on purpose.
        // A rendered page only exercises the markup its fixtures reach, and every
        // one of those thirteen sat on a delete button that an empty account
        // never draws — so a render-based check would have passed vacuously on
        // exactly the templates it was meant to cover.
        $offenders = [];

        foreach (self::templates() as $path => $source) {
            if (preg_match('/\son(?:submit|click|change|input|load|error|focus|blur)\s*=\s*["\']/i', $source)) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_every_inline_script_in_a_blade_template_carries_the_nonce_directive(): void
    {
        // Same reasoning as above: the sources are the roster, not whatever a
        // fixture happened to render. A tag missing the directive would keep
        // working right up until the report-only policy is enforced, and then
        // fail silently on one page.
        $offenders = [];

        foreach (self::templates() as $path => $source) {
            preg_match_all('/<script\b[^>]*>/i', $source, $matches);

            foreach ($matches[0] as $tag) {
                if (! str_contains($tag, '@cspNonce') && ! str_contains($tag, 'src=')) {
                    $offenders[] = "{$path}: {$tag}";
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    /**
     * Every Blade template in the app, keyed by a path short enough to read in a
     * failure message.
     *
     * @return array<string, string>
     */
    private static function templates(): array
    {
        $root = resource_path('views');
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $found[substr($file->getPathname(), strlen($root) + 1)] = file_get_contents($file->getPathname());
        }

        ksort($found);

        return $found;
    }

    public function test_the_policy_names_a_report_endpoint(): void
    {
        // Enforced *and* reported. Without this a violation in the field is
        // silent — a blocked script does not throw, it simply never runs — and
        // beta is the first time the policy meets extensions and browsers
        // nobody here has.
        $this->signIn();

        $policy = $this->get('/dashboard')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('report-uri '.route('csp.report'), $policy);
    }

    public function test_a_violation_report_is_logged_without_credentials(): void
    {
        // The browser posts these unauthenticated, and a report from the
        // sign-in page is one of the more interesting ones.
        Log::shouldReceive('warning')->once()->with('CSP violation', \Mockery::on(
            fn (array $fields) => $fields['blocked-uri'] === 'https://evil.test/x.js'
                && $fields['violated-directive'] === 'script-src',
        ));

        $this->postJson('/csp-report', [
            'csp-report' => [
                'blocked-uri' => 'https://evil.test/x.js',
                'violated-directive' => 'script-src',
                'document-uri' => 'https://finuoso.test/dashboard',
            ],
        ])->assertNoContent();
    }

    public function test_a_report_cannot_forge_log_lines(): void
    {
        // Attacker-controlled input reaching a file that people and tools read.
        // Same treatment LogAuthEvent::scrub() gives a submitted email.
        Log::shouldReceive('warning')->once()->with('CSP violation', \Mockery::on(
            fn (array $fields) => ! str_contains($fields['blocked-uri'], "\n"),
        ));

        $this->postJson('/csp-report', [
            'csp-report' => ['blocked-uri' => "https://evil.test\nINFO: invented line"],
        ])->assertNoContent();
    }

    public function test_script_src_asks_for_a_sample_of_what_it_blocks(): void
    {
        // 'report-sample' admits nothing. Without it a blocked inline script
        // reports only `blocked-uri: inline`, which cannot tell an app script
        // missing its nonce from an extension injecting one.
        $this->signIn();

        $policy = $this->get('/dashboard')->headers->get('Content-Security-Policy');

        preg_match('/script-src ([^;]+)/', $policy, $scriptSrc);

        $this->assertStringContainsString("'report-sample'", $scriptSrc[1]);
    }

    public function test_a_report_keeps_what_names_the_blocked_script(): void
    {
        Log::shouldReceive('warning')->once()->with('CSP violation', \Mockery::on(
            fn (array $fields) => $fields['source-file'] === 'https://finuoso.test/dashboard'
                && $fields['line-number'] === '42'
                && $fields['script-sample'] === 'window.thing = 1',
        ));

        // Chrome's legacy envelope sends the line as a number.
        $this->postJson('/csp-report', [
            'csp-report' => [
                'blocked-uri' => 'inline',
                'violated-directive' => 'script-src-elem',
                'document-uri' => 'https://finuoso.test/dashboard',
                'source-file' => 'https://finuoso.test/dashboard',
                'line-number' => 42,
                'script-sample' => 'window.thing = 1',
            ],
        ])->assertNoContent();
    }

    public function test_the_reporting_api_envelope_is_read_with_the_same_fields(): void
    {
        Log::shouldReceive('warning')->once()->with('CSP violation', \Mockery::on(
            fn (array $fields) => $fields['blocked-uri'] === 'inline'
                && $fields['line-number'] === '7'
                && $fields['script-sample'] === 'alert(1)',
        ));

        $this->postJson('/csp-report', [[
            'type' => 'csp-violation',
            'body' => [
                'blockedURL' => 'inline',
                'effectiveDirective' => 'script-src-elem',
                'documentURL' => 'https://finuoso.test/login',
                'lineNumber' => 7,
                'sample' => 'alert(1)',
            ],
        ]])->assertNoContent();
    }

    public function test_a_report_caused_by_a_browser_extension_is_logged_apart(): void
    {
        // A password manager injecting an inline script into every page writes
        // one report per page view. That is the policy working, and at warning
        // level it buries the violation that is not.
        Log::shouldReceive('warning')->never();
        Log::shouldReceive('info')->twice()->with('CSP violation (browser extension)', \Mockery::type('array'));

        $this->postJson('/csp-report', [
            'csp-report' => [
                'blocked-uri' => 'inline',
                'violated-directive' => 'script-src-elem',
                'source-file' => 'moz-extension://3f1c-uuid/content/inject.js',
            ],
        ])->assertNoContent();

        $this->postJson('/csp-report', [
            'csp-report' => [
                'blocked-uri' => 'Chrome-Extension://abcdef/page.js',
                'violated-directive' => 'script-src-elem',
            ],
        ])->assertNoContent();
    }

    public function test_a_junk_report_writes_nothing(): void
    {
        Log::shouldReceive('warning')->never();

        $this->postJson('/csp-report', ['not' => 'a report'])->assertNoContent();
        $this->postJson('/csp-report', [])->assertNoContent();
    }
}
