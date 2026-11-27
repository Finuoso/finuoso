<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The table-stack rule (docs/frontend-rules.md): these tables overflowed a phone
 * and squeezed their prose to a word per line until their rows stacked below md
 * (below lg for the nine-column retirement account list). The roster is read off
 * the Blade sources rather than rendered pages, because most of these tables
 * only draw with a feature's data behind them — the CspTest reasoning.
 */
class TableStackTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: int}> [view, class, count]
     */
    public static function roster(): array
    {
        return [
            'retirement accounts' => ['retirement/accounts.blade.php', 'table-stack-lg retirement-accounts-table', 1],
            'retirement course comparison' => ['retirement/index.blade.php', 'align-middle table-stack"', 1],
            'invitations' => ['settings/invitations.blade.php', 'mb-0 table-stack"', 1],
            'accounts' => ['accounts/index.blade.php', 'align-middle table-stack"', 1],
            'coverage plans' => ['insurance/plans.blade.php', 'mb-0 table-stack"', 1],
            'debt plan comparison' => ['debts/index.blade.php', 'mb-0 table-stack"', 1],
            'health results' => ['health-insurance/partials/_results-table.blade.php', 'health-results table-stack"', 1],
        ];
    }

    #[DataProvider('roster')]
    public function test_the_table_stacks_on_a_phone(string $view, string $class, int $count): void
    {
        $source = file_get_contents(resource_path('views/'.$view));

        $this->assertSame($count, substr_count($source, $class), "$view lost its stacking class");
    }

    /**
     * Each curve card's header carries its controls beside the title; the
     * retirement one (a select and a button) scrolled the whole page sideways
     * until it was allowed to wrap.
     */
    public function test_the_retirement_and_debt_curve_headers_wrap(): void
    {
        foreach (['retirement/index.blade.php', 'debts/index.blade.php'] as $view) {
            $source = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('card-header d-flex flex-wrap justify-content-between align-items-center gap-2', $source, $view);
        }
    }
}
