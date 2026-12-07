<?php

namespace Tests\Unit;

use App\Support\ContentSecurityPolicy;
use App\Support\CspAllowances;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The one way a page widens the policy — for a provider widget — and the
 * guard that keeps it from undoing the policy: https origins only, on a fixed
 * set of directives.
 */
class CspAllowancesTest extends TestCase
{
    public function test_allowed_origins_join_their_directive_and_an_unstated_one_keeps_self(): void
    {
        $allow = new CspAllowances;
        $allow->allow(['script-src' => ['https://cdn.widget.example'], 'frame-src' => ['https://*.widget.example']]);
        $allow->allow(['script-src' => ['https://cdn.widget.example']]);

        $policy = ContentSecurityPolicy::for('abc', $allow->pull());

        // Membership, not adjacency: in dev the Vite server's origin sits in script-src too.
        $directives = collect(explode(';', $policy))->mapWithKeys(fn ($d) => [strtok(trim($d), ' ') => explode(' ', trim($d))]);
        $this->assertContains('https://cdn.widget.example', $directives['script-src']);
        $this->assertContains("'nonce-abc'", $directives['script-src']);
        $this->assertSame(['frame-src', "'self'", 'https://*.widget.example'], $directives['frame-src']);
        $this->assertSame(1, substr_count($policy, 'https://cdn.widget.example'), 'a repeated allowance is admitted once');
    }

    public function test_reading_the_allowances_spends_them(): void
    {
        $allow = new CspAllowances;
        $allow->allow(['script-src' => ['https://cdn.widget.example']]);

        $this->assertNotSame([], $allow->pull());
        $this->assertSame([], $allow->pull(), 'the next response in the same process is not widened');
    }

    public function test_nothing_but_an_https_origin_on_a_listed_directive_is_accepted(): void
    {
        $refused = [
            ['script-src' => ["'unsafe-inline'"]],
            ['script-src' => ["'unsafe-eval'"]],
            ['script-src' => ['*']],
            ['script-src' => ['https://*']],
            ['script-src' => ['http://cdn.example.com']],
            ['img-src' => ['data:']],
            ['script-src' => ['https://cdn.example.com; object-src *']],
            ['script-src' => ['https://cdn.example.com https://evil.example']],
            ['form-action' => ['https://cdn.example.com']],
            ['frame-ancestors' => ['https://cdn.example.com']],
        ];

        foreach ($refused as $sources) {
            try {
                (new CspAllowances)->allow($sources);
                $this->fail('Accepted '.json_encode($sources));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_form_redirect_admits_loopback_http_and_no_other(): void
    {
        $allow = new CspAllowances;
        $allow->allowFormRedirects(['http://localhost:53117/callback', 'http://127.0.0.1:8080/cb', 'finuoso://auth']);

        $this->assertSame(
            ['http://localhost:53117', 'http://127.0.0.1:8080', 'finuoso:'],
            $allow->pull()['form-action'],
        );

        foreach (['http://example.com/cb', 'http://localhost.evil.example/cb', 'http://user@localhost:1/cb', 'javascript:alert(1)'] as $uri) {
            try {
                (new CspAllowances)->allowFormRedirects([$uri]);
                $this->fail("Accepted {$uri}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
