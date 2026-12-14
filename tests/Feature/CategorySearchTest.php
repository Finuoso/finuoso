<?php

namespace Tests\Feature;

use App\Models\Account;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The searchable category picker (resources/js/category-search.js): the
 * operator's switch reaches the page, and every category select opts in.
 * The panel itself is pinned by category-search.test.js. The category search
 * rule in docs/frontend-rules.md.
 */
class CategorySearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_carries_the_switch_by_default(): void
    {
        $user = $this->signIn();
        $account = Account::factory()->for($user)->create();

        $this->get("/accounts/{$account->id}/ledger")
            ->assertOk()
            ->assertSee('data-category-search', false)
            ->assertSee('data-category-picker', false);
    }

    public function test_switching_it_off_leaves_the_browsers_own_dropdown(): void
    {
        config(['finuoso.category_search' => false]);
        $user = $this->signIn();
        $account = Account::factory()->for($user)->create();

        $content = $this->get("/accounts/{$account->id}/ledger")->assertOk()->getContent();

        $this->assertStringNotContainsString('data-category-search', $content);
    }

    public function test_every_category_select_in_a_template_opts_in(): void
    {
        // The sources are the roster, as in CspTest: a picker a fixture never
        // renders would otherwise keep the plain dropdown without anyone noticing.
        $root = resource_path('views');
        $offenders = [];
        $found = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            preg_match_all('/<select\b.*?<\/select>/is', file_get_contents($file->getPathname()), $matches);

            foreach ($matches[0] as $select) {
                if (! str_contains($select, '<x-category-options')) {
                    continue;
                }
                $found++;
                if (! str_contains($select, 'data-category-picker')) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1).': '.strtok($select, "\n");
                }
            }
        }

        $this->assertGreaterThan(10, $found, 'The scan found too few category selects to mean anything.');
        $this->assertSame([], $offenders);
    }
}
