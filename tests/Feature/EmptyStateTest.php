<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A brand-new user (or one who deleted everything) must be able to open every
 * page without a server error. This is the state every account now starts in:
 * sign-up seeds nothing at all, so zero data is the first-run case, not an edge.
 */
class EmptyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_renders_for_a_user_with_no_data(): void
    {
        $this->signIn();

        foreach ([
            '/dashboard',
            '/budget',
            '/tracking',
            '/categories',
            '/reports/budget',
            '/savings-goals',
            '/retirement',
            '/debt-advisor',
            // It reads budgets, tracking entries and savings goals now, every
            // one of which can be absent — and that absence is the blind path,
            // not an edge case.
            '/debt-advisor/transfer-analyzer',
            '/life-insurance',
            '/life-insurance/scenarios',
            '/insurance-policy-plans',
            '/accounts',
            // Reached from the net worth widget; most accounts will never add one.
            '/assets',
            // Empty is this page's *ordinary* state, not its edge case: a user
            // who has never applied a plan has no follow-ups and most never will.
            '/follow-ups',
            '/settings/security',
            // The documentation surfaces. Bringing data in is the chapter whose
            // *whole content* is about a user who has nothing yet, so zero data
            // is its designed case rather than its edge one.
            '/help',
            '/help/chapter/bringing-data-in',
        ] as $path) {
            $this->get($path)->assertOk();
        }
    }
}
