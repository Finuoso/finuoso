<?php

namespace App\Http\Controllers;

use App\Enums\CashFlow;
use App\Enums\GivingIncomeBase;
use App\Enums\GivingPoolSource;
use App\Giving\GivingPlanCalculator;
use App\Giving\GivingPoolAdvisor;
use App\Giving\GivingYear;
use App\Models\Budget;
use App\Models\Category;
use App\Models\GivingAllocation;
use App\Models\GivingPlan;
use App\Models\Situation;
use App\Support\Data\GivingBenchmarks;
use App\Support\NumericInput;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The "how much" step and every write to a year's pool — docs/giving-rules.md.
 *
 * The pool figure is worked out **here, on save**, from the recipe the user
 * chose, and stored beside it. A posted pool figure is never trusted for a
 * recipe that can be re-read; only a fixed amount is taken as typed.
 */
class GivingPlanController extends Controller
{
    public function amount(GivingPoolAdvisor $advisor, int $year): View
    {
        $year = YearParam::clamp($year);
        $plan = GivingPlan::forUser()->where('year', $year)->with('category')->first();
        $categories = $this->linkableCategories();
        $category = $plan?->category ?? $this->guessCategory($categories);

        return view('giving.amount', [
            'year' => $year,
            'years' => GivingYear::years($year),
            'plan' => $plan,
            'giving' => GivingYear::load($year),
            'categories' => $categories,
            'category' => $category,
            'budgetIncome' => $advisor->budgetIncome($year),
            'budgetRemaining' => $advisor->budgetRemaining($year),
            'linkedBudget' => $category ? $advisor->budgetAmount($category, $year) : null,
            // Each line's amount, so the live preview can answer for whichever line is chosen.
            'budgets' => Budget::forUser()->where('year', $year)->pluck('amount', 'category_id')->map(fn ($a) => (float) $a),
            'lastYear' => $advisor->trackedYear($category, $year - 1),
            'benchmarks' => [
                'typical' => GivingBenchmarks::TYPICAL_SHARE_PCT,
                'typicalYear' => GivingBenchmarks::TYPICAL_SHARE_YEAR,
                'typicalSource' => GivingBenchmarks::TYPICAL_SHARE_SOURCE,
                'tithe' => GivingBenchmarks::TITHE_PCT,
            ],
            'tax' => GivingBenchmarks::taxYear($year),
            'filing' => Situation::current()->filing_status,
        ]);
    }

    public function update(Request $request, GivingPoolAdvisor $advisor, int $year): RedirectResponse
    {
        $year = $this->writableYear($year);
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount', 'gross', 'pct']));

        $data = $request->validate([
            'pool_source' => ['required', Rule::enum(GivingPoolSource::class)],
            'pct' => ['exclude_unless:pool_source,income_share', 'required', 'numeric', 'min:0', 'max:100'],
            'base' => ['exclude_unless:pool_source,income_share', 'required', Rule::enum(GivingIncomeBase::class)],
            'gross' => ['exclude_unless:pool_source,income_share', 'exclude_unless:base,gross', 'required', 'numeric', 'min:0', 'max:999999999'],
            'amount' => ['exclude_unless:pool_source,fixed', 'required', 'numeric', 'min:0', 'max:999999999'],
            'category_id' => ['nullable', 'integer'],
        ], [
            'pct.required' => 'Choose what share of income to give.',
            'gross.required' => 'Enter your gross income, or base the share on your budget instead.',
            'amount.required' => 'Enter how much you would like to give.',
        ]);

        $source = GivingPoolSource::from($data['pool_source']);
        $category = $this->ownedCategory($data['category_id'] ?? null);

        if ($source === GivingPoolSource::Budget && $category === null) {
            throw ValidationException::withMessages(['category_id' => 'Choose the budget line that holds your giving.']);
        }

        $derivation = $source === GivingPoolSource::IncomeShare
            ? array_filter(['pct' => (float) $data['pct'], 'base' => $data['base'], 'gross' => isset($data['gross']) ? (float) $data['gross'] : null], fn ($v) => $v !== null)
            : null;

        $pool = $advisor->resolve($source, $derivation ?? [], $category, $year, isset($data['amount']) ? (float) $data['amount'] : null);

        if ($pool === null) {
            throw ValidationException::withMessages([
                $source === GivingPoolSource::Budget ? 'category_id' : 'base' => $source === GivingPoolSource::Budget
                    ? "That budget line has no amount for {$year} yet."
                    : "Your {$year} budget has no income yet. Add it in the planner, or base the share on your gross income.",
            ]);
        }

        $existed = GivingPlan::forUser()->where('year', $year)->exists();

        GivingPlan::forUser()->updateOrCreate(['year' => $year], [
            'pool_amount' => $pool,
            'pool_source' => $source,
            'pool_derivation' => $derivation,
            'category_id' => $category?->id,
        ]);

        return redirect()->route($existed ? 'giving.index' : 'giving.causes', $year)
            ->with('status', 'Giving plan saved.');
    }

    /** Re-read the plan's own recipe — the Overview's "your budget moved" line. */
    public function refresh(GivingPoolAdvisor $advisor, int $year): RedirectResponse
    {
        $plan = $this->ownedPlan($this->writableYear($year));
        $now = $advisor->drift($plan);

        if ($now !== null) {
            $plan->update(['pool_amount' => $now]);
        }

        return redirect()->route('giving.index', $year)->with('status', 'Giving plan updated.');
    }

    /** "Raise the plan to the total": the pool becomes a fixed amount, as the confirm says. */
    public function raise(int $year): RedirectResponse
    {
        $year = $this->writableYear($year);
        $plan = $this->ownedPlan($year);
        $plan->update([
            'pool_amount' => GivingYear::load($year)->summary->allocated,
            'pool_source' => GivingPoolSource::Fixed,
            'pool_derivation' => null,
        ]);

        return redirect()->back()->with('status', 'Giving plan raised to match what you have allocated.');
    }

    /** "Scale every cause to fit": the calculator's one factor, applied in one transaction. */
    public function fit(GivingPlanCalculator $calculator, int $year): RedirectResponse
    {
        $year = $this->writableYear($year);
        $plan = $this->ownedPlan($year);
        $giving = GivingYear::load($year);

        DB::transaction(function () use ($calculator, $plan, $giving) {
            foreach ($calculator->scaledToFit((float) $plan->pool_amount, $giving->allocations->values()) as $id => $value) {
                GivingAllocation::forUser()->whereKey($id)->update(['value' => $value]);
            }
        });

        return redirect()->back()->with('status', 'Every cause scaled to fit your plan.');
    }

    /**
     * Start a year from the one before: its recipe (re-read for this year) and
     * every allocation of a cause that is still live. Refused once the year has
     * a plan or any allocation, so it can never overwrite work.
     */
    public function copy(GivingPoolAdvisor $advisor, int $year): RedirectResponse
    {
        $year = $this->writableYear($year);
        $from = GivingPlan::forUser()->where('year', $year - 1)->with('category')->first();
        abort_if($from === null, 404);

        if (GivingPlan::forUser()->where('year', $year)->exists()
            || GivingAllocation::forUser()->where('year', $year)->exists()) {
            return redirect()->route('giving.index', $year)
                ->withErrors(['copy' => "{$year} already has giving in it, so nothing was copied."]);
        }

        DB::transaction(function () use ($advisor, $from, $year) {
            $pool = $advisor->resolve($from->pool_source, $from->pool_derivation ?? [], $from->category, $year, (float) $from->pool_amount);

            GivingPlan::query()->create([
                'year' => $year,
                // A recipe that cannot be read for the new year (no budget yet)
                // keeps last year's figure rather than inventing one.
                'pool_amount' => $pool ?? (float) $from->pool_amount,
                'pool_source' => $from->pool_source,
                'pool_derivation' => $from->pool_derivation,
                'category_id' => $from->category_id,
            ]);

            GivingAllocation::forUser()->where('year', $year - 1)
                ->whereHas('cause', fn ($q) => $q->whereNull('archived_at'))
                ->get()
                ->each(fn (GivingAllocation $a) => GivingAllocation::query()->create(
                    ['year' => $year] + $a->only(['giving_cause_id', 'mode', 'value', 'cadence'])
                ));
        });

        return redirect()->route('giving.index', $year)->with('status', 'Started '.$year.' from '.($year - 1).'.');
    }

    private function writableYear(int $year): int
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        return $year;
    }

    private function ownedPlan(int $year): GivingPlan
    {
        return GivingPlan::forUser()->where('year', $year)->with('category')->firstOrFail();
    }

    private function ownedCategory(?int $id): ?Category
    {
        if ($id === null) {
            return null;
        }

        $category = $this->linkableCategories()->firstWhere('id', $id);
        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => 'Choose one of your own spending or transfer lines.']);
        }

        return $category;
    }

    /** Giving leaves the budget as spending or a transfer; an income line is never one. */
    private function linkableCategories()
    {
        return Category::forUser()
            ->whereIn('cash_flow', [CashFlow::Expense->value, CashFlow::Transfer->value])
            ->orderBy('group_name')->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    /** A first visit offers the line whose name says giving, never picks one silently on save. */
    private function guessCategory($categories): ?Category
    {
        return $categories->first(fn (Category $c) => preg_match('/giv|charit|donat|tith|offering/i', $c->name) === 1);
    }
}
