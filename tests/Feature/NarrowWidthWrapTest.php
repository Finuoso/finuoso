<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The narrow-width wrapping rule (docs/frontend-rules.md): on a phone a command
 * moves, it never breaks. This had been fixed by hand in one place (the Next
 * Steps widget) and kept coming back everywhere else, so the parts that make it
 * hold are pinned here, read off the sources as TableStackTest does: most of
 * these rows draw only with a feature's data behind them, and the CSS is what a
 * rendered page cannot show a test anyway.
 */
class NarrowWidthWrapTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: int}> [view, rows]
     */
    public static function headedRows(): array
    {
        return [
            'payoff plans' => ['debts/plans.blade.php', 2],
            'debts tab' => ['debts/debts.blade.php', 2],
            'offer analyzer' => ['debts/analyzer.blade.php', 1],
            'savings goals' => ['savings/index.blade.php', 1],
            'retirement outlook and milestones' => ['retirement/index.blade.php', 2],
            'retirement strategies' => ['retirement/strategies.blade.php', 3],
            'needs analysis' => ['insurance/needs.blade.php', 1],
            'health care estimate' => ['health-insurance/care.blade.php', 1],
            'retirement accounts' => ['retirement/accounts.blade.php', 1],
            'accounts' => ['accounts/index.blade.php', 1],
            'bank connections' => ['accounts/partials/bank-connections.blade.php', 1],
            'follow-ups' => ['enactment/index.blade.php', 1],
            'budget report' => ['reports/budget.blade.php', 1],
            'category detail' => ['reports/category.blade.php', 1],
            'import memory' => ['settings/import-mappings.blade.php', 1],
            'assets' => ['assets/index.blade.php', 1],
            'giving causes' => ['giving/index.blade.php', 1],
            'connect an assistant' => ['settings/security.blade.php', 1],
        ];
    }

    #[DataProvider('headedRows')]
    public function test_a_heading_with_actions_is_a_section_head(string $view, int $rows): void
    {
        $source = file_get_contents(resource_path('views/'.$view));

        // The whole class, not the substring: the budget report already had a
        // `report-section-heading`.
        $this->assertSame($rows, preg_match_all('/(?<![\w-])section-head(?![\w-])/', $source), "$view lost a wrapping heading row");
    }

    public function test_a_button_label_does_not_break_and_its_exceptions_are_named(): void
    {
        $scss = file_get_contents(resource_path('css/app.scss'));

        $this->assertMatchesRegularExpression('/^\.btn \{\s+white-space: nowrap;/m', $scss);
        $this->assertStringContainsString(".btn-wrap {\n    white-space: normal;", $scss);
        $this->assertStringContainsString('.btn-link.p-0,', $scss);
    }

    /**
     * Each is wider than its card at 320px, so with nowrap it would run off it.
     *
     * @return array<string, array{0: string, 1: string}> [view, the button's opening]
     */
    public static function longLabels(): array
    {
        return [
            'set as my monthly amount' => ['debts/index.blade.php', 'btn btn-primary btn-wrap" data-curve-commit'],
            'raise it to your budget' => ['debts/debts.blade.php', 'btn btn-sm btn-primary btn-wrap">Raise it to your'],
            'enable two-factor' => ['settings/security.blade.php', 'btn btn-primary btn-wrap" id="enableTwoFactor"'],
        ];
    }

    #[DataProvider('longLabels')]
    public function test_a_sentence_length_label_may_wrap(string $view, string $button): void
    {
        $this->assertStringContainsString($button, file_get_contents(resource_path('views/'.$view)));
    }

    public function test_the_year_nav_keeps_its_arrows_beside_the_title(): void
    {
        $source = file_get_contents(resource_path('views/components/year-nav.blade.php'));

        $this->assertStringContainsString('row flex-nowrap align-items-center', $source);
        $this->assertStringContainsString('col-auto flex-shrink-1', $source);
    }

    public function test_a_nudges_actions_wrap_rather_than_run_off_it(): void
    {
        foreach (['components/guidance-nudge.blade.php', 'components/guidance-banner.blade.php'] as $view) {
            $source = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('d-flex flex-wrap align-items-center gap-2 flex-shrink-0', $source, $view);
        }
    }
}
