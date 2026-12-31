<?php

namespace App\Http\Controllers;

use App\Enums\CashFlow;
use App\Enums\GivingIncomeBase;
use App\Enums\GivingLineSource;
use App\Enums\GivingPoolSource;
use App\Giving\GivingPlanCalculator;
use App\Giving\GivingPoolAdvisor;
use App\Giving\GivingSummary;
use App\Giving\GivingYear;
use App\Models\Budget;
use App\Models\Category;
use App\Models\GivingAllocation;
use App\Models\GivingPlan;
use App\Models\GivingPlanLine;
use App\Models\Situation;
use App\Support\Data\GivingBenchmarks;
use App\Support\NumericInput;
use App\Support\TakeHomePay;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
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
    /** Budget lines one plan may hold. */
    private const MAX_LINES = 20;

    public function amount(GivingPoolAdvisor $advisor, int $year): View
    {
        $year = YearParam::clamp($year);
        $giving = GivingYear::load($year);
        $plan = $giving->plan;
        $categories = $this->linkableCategories();
        $rows = $this->rows($plan, $categories);

        // Last year is read over its own plan's lines as well, since a line added
        // now is one whose giving last year would otherwise go uncounted.
        $lastPlan = GivingPlan::forUser()->where('year', $year - 1)->with('lines')->first();
        $trackedIds = array_values(array_unique([...array_filter(array_column($rows, 'category_id')), ...($lastPlan?->lineIds() ?? [])]));

        return view('giving.amount', [
            'year' => $year,
            'years' => GivingYear::years($year),
            'plan' => $plan,
            'giving' => $giving,
            'categories' => $categories,
            'rows' => $rows,
            'budgetIncome' => $advisor->budgetIncome($year),
            // Null unless the budget marks what comes out of a paycheck, or this
            // plan already reads it.
            'takeHome' => TakeHomePay::budgeted($year) !== null || $plan?->incomeBase() === GivingIncomeBase::TakeHome
                ? $advisor->takeHome($year) : null,
            'budgetRemaining' => $advisor->budgetRemaining($year),
            // Each line's amount, so the live preview can answer for whichever lines are chosen.
            'budgets' => Budget::forUser()->where('year', $year)->pluck('amount', 'category_id')->map(fn ($a) => (float) $a),
            'lastYear' => $advisor->trackedYear($trackedIds, $year - 1),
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

    public function update(Request $request, GivingPoolAdvisor $advisor, GivingPlanCalculator $calculator, int $year): RedirectResponse
    {
        $year = $this->writableYear($year);
        $this->tidy($request);
        $incomeNeeded = Rule::excludeIf(fn () => ! $this->readsIncome($request));

        $data = $request->validate([
            'pool_source' => ['required', Rule::enum(GivingPoolSource::class)],
            'pct' => ['exclude_unless:pool_source,income_share', 'required', 'numeric', 'min:0', 'max:100'],
            'base' => [$incomeNeeded, 'required', Rule::enum(GivingIncomeBase::class)],
            'gross' => [$incomeNeeded, 'exclude_unless:base,gross', 'required', 'numeric', 'min:0', 'max:999999999'],
            'amount' => ['exclude_unless:pool_source,fixed', 'required', 'numeric', 'min:0', 'max:999999999'],
            'lines' => ['array', 'max:'.self::MAX_LINES],
            'lines.*.category_id' => ['required', 'integer', 'distinct'],
            // A plan read off the budget reads every line off it, so none has a share of its own to state.
            'lines.*.source' => ['exclude_if:pool_source,budget', 'required', Rule::enum(GivingLineSource::class)],
            'lines.*.value' => ['exclude_if:pool_source,budget', 'nullable', 'numeric', 'min:0', 'max:999999999'],
        ], [
            'pct.required' => 'Choose what share of income to give.',
            'gross.required' => 'Enter your gross income, or base the share on your budget instead.',
            'amount.required' => 'Enter how much you would like to give.',
            'lines.*.category_id.required' => 'Choose a budget line, or remove this one.',
            'lines.*.category_id.distinct' => 'Each budget line can be listed once.',
        ]);

        $source = GivingPoolSource::from($data['pool_source']);
        $lineIds = [];
        foreach ($data['lines'] ?? [] as $i => $line) {
            $lineIds[$i] = $this->ownedCategory((int) $line['category_id'], "lines.{$i}.category_id")->id;
        }

        if ($source === GivingPoolSource::Budget && $lineIds === []) {
            throw ValidationException::withMessages(['lines' => 'Choose the budget line that holds your giving.']);
        }

        $derivation = array_filter([
            'pct' => $source === GivingPoolSource::IncomeShare ? (float) $data['pct'] : null,
            'base' => $data['base'] ?? null,
            'gross' => isset($data['gross']) ? (float) $data['gross'] : null,
        ], fn ($v) => $v !== null) ?: null;

        $pool = $advisor->resolve($source, $derivation ?? [], $lineIds, $year, isset($data['amount']) ? (float) $data['amount'] : null);

        if ($pool === null) {
            throw ValidationException::withMessages([
                $source === GivingPoolSource::Budget ? 'lines' : 'base' => $source === GivingPoolSource::Budget
                    ? (count($lineIds) > 1 ? "Those budget lines have no amounts for {$year} yet." : "That budget line has no amount for {$year} yet.")
                    : "Your {$year} budget has no income yet. Add it in the planner, or base the share on your gross income.",
            ]);
        }

        $settings = [];
        foreach ($lineIds as $i => $id) {
            $settings[] = $source === GivingPoolSource::Budget
                ? ['category_id' => $id, 'source' => GivingLineSource::Budget, 'pct' => null, 'amount' => $advisor->budgeted([$id], $year) ?? 0.0]
                : $this->setting($advisor, GivingLineSource::from($data['lines'][$i]['source']), $data['lines'][$i]['value'] ?? null, $id, $derivation ?? [], $year, "lines.{$i}.");
        }
        if (count(array_filter($settings, fn (array $line) => $line['source'] === GivingLineSource::Rest)) > 1) {
            throw ValidationException::withMessages(['lines' => 'Only one budget line can take the rest of the plan.']);
        }
        $this->ensureLinesFit($calculator, $settings, $pool);

        $existed = GivingPlan::forUser()->where('year', $year)->exists();

        DB::transaction(function () use ($year, $pool, $source, $derivation, $settings) {
            $plan = GivingPlan::forUser()->updateOrCreate(['year' => $year], [
                'pool_amount' => $pool,
                'pool_source' => $source,
                'pool_derivation' => $derivation,
            ]);
            $before = $plan->lineIds();
            $now = array_column($settings, 'category_id');

            $plan->lines()->whereNotIn('category_id', $now)->delete();
            foreach ($settings as $setting) {
                $plan->lines()->updateOrCreate(['category_id' => $setting['category_id']], $setting);
            }

            // A removed line's causes go to the one line left, or to none when that
            // would be a guess. Causes on no line stay there, unless until now the
            // plan had no line for them to be on.
            $only = count($now) === 1 ? $now[0] : null;
            GivingAllocation::forUser()->where('year', $year)
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->whereNotNull('category_id')->whereNotIn('category_id', $now))
                    ->when($before === [], fn ($q) => $q->orWhereNull('category_id')))
                ->update(['category_id' => $only]);
        });

        return redirect()->route($existed ? 'giving.index' : 'giving.causes', $year)
            ->with('status', 'Giving plan saved.');
    }

    /**
     * Re-read the plan's own recipe — the Overview's "your budget moved" line —
     * or, given a `category_id`, one line's.
     */
    public function refresh(Request $request, GivingPoolAdvisor $advisor, GivingPlanCalculator $calculator, int $year): RedirectResponse
    {
        $plan = $this->ownedPlan($this->writableYear($year));
        $moved = $advisor->lineDrift($plan);

        if ($request->filled('category_id')) {
            $id = (int) $request->input('category_id');
            if (isset($moved[$id])) {
                $line = $plan->lines->firstWhere('category_id', $id)->fill(['amount' => $moved[$id]]);
                $this->ensureLinesFit($calculator, $plan->lines, (float) $plan->pool_amount);
                $line->save();
            }

            return redirect()->route('giving.index', $year)->with('status', 'Giving plan updated.');
        }

        $now = $advisor->drift($plan);
        if ($now !== null) {
            DB::transaction(function () use ($plan, $now, $moved) {
                $plan->update(['pool_amount' => $now]);
                // A plan read off the budget is the sum of its lines, so they move together.
                if ($plan->pool_source === GivingPoolSource::Budget) {
                    foreach ($plan->lines as $line) {
                        $line->update(['amount' => $moved[$line->category_id] ?? $line->amount]);
                    }
                }
            });
        }

        return redirect()->route('giving.index', $year)->with('status', 'Giving plan updated.');
    }

    /** "Raise the plan to the total": the pool becomes a fixed amount, as the confirm says. */
    public function raise(int $year): RedirectResponse
    {
        $year = $this->writableYear($year);
        $plan = $this->ownedPlan($year);
        // A line that is a share of income still needs to know which income.
        $derivation = $plan->lines->contains(fn (GivingPlanLine $line) => $line->source === GivingLineSource::IncomeShare)
            ? array_diff_key($plan->pool_derivation ?? [], ['pct' => true]) : null;
        $plan->update([
            'pool_amount' => GivingYear::load($year)->summary->allocated,
            'pool_source' => GivingPoolSource::Fixed,
            'pool_derivation' => $derivation ?: null,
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
        $from = GivingPlan::forUser()->where('year', $year - 1)->with('lines')->first();
        abort_if($from === null, 404);

        if (GivingPlan::forUser()->where('year', $year)->exists()
            || GivingAllocation::forUser()->where('year', $year)->exists()) {
            return redirect()->route('giving.index', $year)
                ->withErrors(['copy' => "{$year} already has giving in it, so nothing was copied."]);
        }

        DB::transaction(function () use ($advisor, $from, $year) {
            $pool = $advisor->resolve($from->pool_source, $from->pool_derivation ?? [], $from->lineIds(), $year, (float) $from->pool_amount);

            $plan = GivingPlan::query()->create([
                'year' => $year,
                // A recipe that cannot be read for the new year (no budget yet)
                // keeps last year's figure rather than inventing one.
                'pool_amount' => $pool ?? (float) $from->pool_amount,
                'pool_source' => $from->pool_source,
                'pool_derivation' => $from->pool_derivation,
            ]);

            // Each line's recipe is re-read too, unless the plan itself kept last
            // year's figure: its lines then keep theirs, so the two still agree.
            foreach ($from->lines as $line) {
                $amount = $pool === null ? null : $advisor->lineAmount($line->source,
                    $line->pct === null ? null : (float) $line->pct, $line->category_id, $from->pool_derivation ?? [], $year);
                $plan->lines()->create(['amount' => $amount ?? $line->amount] + $line->only(['category_id', 'source', 'pct']));
            }

            GivingAllocation::forUser()->where('year', $year - 1)
                ->whereHas('cause', fn ($q) => $q->whereNull('archived_at'))
                ->get()
                ->each(fn (GivingAllocation $a) => GivingAllocation::query()->create(
                    ['year' => $year] + $a->only(['giving_cause_id', 'mode', 'value', 'cadence', 'category_id'])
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
        return GivingPlan::forUser()->where('year', $year)->with('lines')->firstOrFail();
    }

    /** Pasted $, commas and % signs cleaned, and an untouched row dropped. */
    private function tidy(Request $request): void
    {
        $lines = collect($request->input('lines'))
            ->filter(fn ($line) => is_array($line) && (filled($line['category_id'] ?? null) || filled($line['value'] ?? null)))
            ->map(fn (array $line) => NumericInput::sanitizeFields($line, ['value']))
            ->values()->all();

        $request->merge(['lines' => $lines] + NumericInput::sanitizeFields($request->all(), ['amount', 'gross', 'pct']));
    }

    /** Whether the plan, or any line of a plan not read off the budget, is a share of income. */
    private function readsIncome(Request $request): bool
    {
        $share = GivingPoolSource::IncomeShare->value;

        return $request->input('pool_source') === $share
            || ($request->input('pool_source') === GivingPoolSource::Fixed->value
                && in_array($share, array_column($request->input('lines'), 'source'), true));
    }

    /**
     * One line's row as it will be stored, its amount worked out here from the
     * recipe the way the pool's is.
     *
     * @return array{category_id: int, source: GivingLineSource, pct: float|null, amount: float|null}
     */
    private function setting(GivingPoolAdvisor $advisor, GivingLineSource $source, mixed $value, int $categoryId, array $derivation, int $year, string $field): array
    {
        if ($source->takesFigure() && $value === null) {
            throw ValidationException::withMessages([$field.'value' => $source->isPercent() ? 'Enter a percentage for this line.' : 'Enter an amount for this line.']);
        }
        if ($source->isPercent() && $value > 100) {
            throw ValidationException::withMessages([$field.'value' => 'A share is at most 100%.']);
        }

        $pct = $source->isPercent() ? (float) $value : null;
        $amount = $source === GivingLineSource::Fixed ? (float) $value : $advisor->lineAmount($source, $pct, $categoryId, $derivation, $year);

        if ($amount === null && in_array($source, [GivingLineSource::IncomeShare, GivingLineSource::Budget], true)) {
            throw ValidationException::withMessages([$field.'source' => $source === GivingLineSource::Budget
                ? "That budget line has no amount for {$year} yet."
                : "Your {$year} budget has no income yet. Add it in the planner, or base the share on your gross income."]);
        }

        return ['category_id' => $categoryId, 'source' => $source, 'pct' => $pct, 'amount' => $amount];
    }

    /**
     * The lines split the plan, so together they cannot come to more than it.
     * Unlike the causes, which may run over (the over-plan rule).
     *
     * @param  iterable<GivingPlanLine|array<string, mixed>>  $settings
     */
    private function ensureLinesFit(GivingPlanCalculator $calculator, iterable $settings, float $pool): void
    {
        $total = 0.0;
        foreach ($settings as $setting) {
            $total += $calculator->lineAmount($setting instanceof GivingPlanLine ? $setting : new GivingPlanLine($setting), $pool);
        }

        $over = round($total - $pool, 2);
        if ($over >= GivingSummary::TOLERANCE) {
            throw ValidationException::withMessages(['lines' => sprintf(
                'Your budget lines come to %s, which is %s more than your plan of %s. Lower a line or raise the plan.',
                Number::currency($total), Number::currency($over), Number::currency($pool),
            )]);
        }
    }

    private function ownedCategory(int $id, string $field): Category
    {
        $category = $this->linkableCategories()->firstWhere('id', $id);
        if ($category === null) {
            throw ValidationException::withMessages([$field => 'Choose one of your own spending or transfer lines.']);
        }

        return $category;
    }

    /**
     * The How much step's table: the plan's lines, or one row offering the line
     * whose name says giving. A plan read off the budget stores every line as
     * its budget, so its first offers the rest, in case the reader sets it
     * another way.
     *
     * @return list<array{category_id: int|null, source: string, value: string}>
     */
    private function rows(?GivingPlan $plan, $categories): array
    {
        if ($plan === null || $plan->lines->isEmpty()) {
            return [['category_id' => $this->guessCategory($categories)?->id, 'source' => GivingLineSource::Rest->value, 'value' => '']];
        }

        $offBudget = $plan->pool_source === GivingPoolSource::Budget;

        return $plan->lines->values()->map(fn (GivingPlanLine $line, int $i) => [
            'category_id' => $line->category_id,
            'source' => ($offBudget && $i === 0 ? GivingLineSource::Rest : $line->source)->value,
            'value' => match (true) {
                $line->source->isPercent() => (string) (float) $line->pct,
                $line->source === GivingLineSource::Fixed => (string) (float) $line->amount,
                default => '',
            },
        ])->all();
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
