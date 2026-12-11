<?php

namespace Tests\Feature;

use App\Models\Category;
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

    public function test_an_empty_worksheet_shows_only_the_categories_banner_and_its_modal(): void
    {
        $this->signIn();

        $html = $this->get('/tracking/2026')->assertOk()
            // Neither of the no-budget banners, only the categories one.
            ->assertDontSee('No budget data exists')
            ->assertDontSee('has no budget, so there is nothing here to compare')
            ->assertSee('data-bs-toggle="modal" data-bs-target="#categorySetupModal">Set up categories</button>', false)
            ->assertSee('id="categorySetupModal"', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'No categories exist yet'));
    }

    public function test_the_no_budget_banner_returns_once_categories_exist(): void
    {
        $user = $this->signIn();
        Category::factory()->for($user)->create();

        $this->get('/tracking/2026')->assertOk()
            ->assertSee('No budget data exists for 2026')
            ->assertDontSee('No categories exist yet');
    }
}
