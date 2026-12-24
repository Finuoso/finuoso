<?php

namespace App\Http\Controllers;

use App\InvestmentPerformance\PerformanceBook;
use App\InvestmentPerformance\PerformanceCalculator;
use App\Models\PerformanceAccount;
use App\Support\CurrentUser;
use App\Support\UserClock;
use App\Support\YearParam;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The investment performance tool's three read pages
 * (docs/investment-performance-rules.md): the Overview, the monthly figures of
 * one account, and the list of accounts.
 *
 * The year is the tool's own and is never written to the budget's remembered
 * year: a portfolio's year has nothing to do with the budget the planner opens on.
 */
class InvestmentPerformanceController extends Controller
{
    public function index(PerformanceCalculator $calculator, ?int $year = null): View
    {
        $year = YearParam::clamp($year);
        $book = PerformanceBook::load($year, $calculator);

        return view('investment-performance.index', [
            'book' => $book,
            'year' => $year,
            'years' => $book->navYears((int) UserClock::today()->year),
        ]);
    }

    public function months(Request $request, PerformanceCalculator $calculator, int $year): View
    {
        $year = YearParam::clamp($year);
        $book = PerformanceBook::load($year, $calculator);
        $choices = $book->accounts->concat($book->benchmarks)->reject->isArchived()->values();

        $account = null;
        if ($request->filled('account')) {
            $account = PerformanceAccount::forUser()->find((int) $request->query('account'));
            abort_if($account === null, 404);
        }
        $account ??= $choices->first();

        return view('investment-performance.months', [
            'book' => $book,
            'year' => $year,
            'years' => $book->navYears((int) UserClock::today()->year),
            'choices' => $choices,
            'account' => $account,
            'result' => $account ? $calculator->year($this->resolvedFor($book, $account, $calculator), $year) : null,
            'carried' => $account ? $this->carriedInto($book, $account, $calculator, $year) : 0.0,
        ]);
    }

    public function accounts(PerformanceCalculator $calculator, int $year): View
    {
        $year = YearParam::clamp($year);
        $book = PerformanceBook::load($year, $calculator);

        return view('investment-performance.accounts', [
            'book' => $book,
            'year' => $year,
            'years' => $book->navYears((int) UserClock::today()->year),
            'all' => PerformanceAccount::forUser()->withCount('months')
                ->orderBy('is_benchmark')->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    /** An archived account opened by its link is not in the book, so it is resolved here. */
    private function resolvedFor(PerformanceBook $book, PerformanceAccount $account, PerformanceCalculator $calculator): array
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        return $book->resolved[$account->id]
            ?? $calculator->resolve($account->months()->get()->map(fn ($m) => PerformanceBook::row($m)));
    }

    /** What January starts at when it has no typed starting balance: the last ending balance before this year. */
    private function carriedInto(PerformanceBook $book, PerformanceAccount $account, PerformanceCalculator $calculator, int $year): float
    {
        $carried = 0.0;
        foreach ($this->resolvedFor($book, $account, $calculator) as $month) {
            if ($month->year >= $year) {
                break;
            }
            if ($month->end !== null) {
                $carried = $month->end;
            }
        }

        return $carried;
    }
}
