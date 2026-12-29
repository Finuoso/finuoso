<?php

namespace App\Http\Controllers;

use App\BudgetPlanning\NextYearPlan;
use App\BudgetPlanning\PlanChoice;
use App\Models\Budget;
use App\Models\Category;
use App\Services\BudgetPlannerReportService;
use App\Support\YearParam;
use App\Wizards\Carry;
use App\Wizards\WizardStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The guided way to add a budget year: plan {year} line by line from {year−1},
 * with the Next-Year Planner's suggestion beside each line.
 *
 * It is the Manage Budgets "Add Budget" modal's fourth option made into a flow,
 * which is how the Manage Budgets rule still holds — a year is created from
 * /budget/manage and its guided planner, nowhere else — and why it refuses a
 * year that already exists rather than offering to overwrite one. Rewriting a
 * year stays Reset Budget, on the planner. The one exception is a year made only
 * of the first-run setup's untouched placeholders, which it replaces (the
 * placeholder rule in docs/budget-planner-rules.md).
 *
 * The needs wizard's shape (docs/wizard-rules.md): outside every tab strip,
 * state in posted hidden fields, Back and Next one action, nothing written
 * until the review's Create.
 */
class BudgetPlanWizardController extends Controller
{
    public function __construct(private readonly BudgetPlannerReportService $planner) {}

    public function start(int $year): View|RedirectResponse
    {
        if ($refused = $this->guard($year)) {
            return $refused;
        }

        $plan = $this->plan($year);

        return $this->render($plan, $plan->steps->first(), $this->defaults($plan));
    }

    /** One action for Next and Back alike — the posted step is where to go. */
    public function step(Request $request, int $year): View|RedirectResponse
    {
        if ($refused = $this->guard($year)) {
            return $refused;
        }

        $plan = $this->plan($year);

        return $this->render($plan, $plan->steps->fromRequest($request), $plan->choices($request));
    }

    public function save(Request $request, int $year): RedirectResponse
    {
        if ($refused = $this->guard($year)) {
            return $refused;
        }

        $plan = $this->plan($year);

        if (! $plan->write($plan->choices($request))) {
            return $this->alreadyExists($year);
        }

        // Into the new year, the way Manage Budgets' own Add opens it.
        return redirect()->route('budget.index', $year)
            ->with('status', $plan->replacing ? "{$year} budget saved from your plan." : "{$year} budget created from your plan.");
    }

    /** Why this year cannot be planned here, as the response to send, or null. */
    private function guard(int $year): ?RedirectResponse
    {
        // The year before has to be a real year too, since that is what is read.
        abort_if($year <= YearParam::MIN || $year > YearParam::max(), 404);

        if (Category::forUser()->doesntExist()) {
            // A new account's first step is categories, and the planner is
            // where the setup modal lives.
            return redirect()->route('budget.index');
        }

        // A year of the first-run setup's untouched placeholders is planned
        // as if it had none (the placeholder rule).
        return Budget::canBePlanned($year) ? null : $this->alreadyExists($year);
    }

    private function alreadyExists(int $year): RedirectResponse
    {
        return redirect()->route('budget.index', $year)
            ->with('status', "{$year} already has a budget. Reset Budget on this page is how to start it again.");
    }

    private function plan(int $year): NextYearPlan
    {
        return new NextYearPlan($this->planner, $year);
    }

    /** @return array<int, array{choice: PlanChoice, amount: ?float}> */
    private function defaults(NextYearPlan $plan): array
    {
        return array_map(fn (array $line) => ['choice' => $plan->defaultChoice($line), 'amount' => null], $plan->lines);
    }

    /**
     * @param  array<int, array{choice: PlanChoice, amount: ?float}>  $choices
     */
    private function render(NextYearPlan $plan, WizardStep $step, array $choices): View
    {
        $flow = $step->payload();
        $onScreen = $flow === null ? [] : $plan->linesFor($flow);

        return view(match (true) {
            $step->isIntro() => 'budget.plan.intro',
            $step->isReview() => 'budget.plan.review',
            default => 'budget.plan.section',
        }, [
            'plan' => $plan,
            'step' => $step,
            'flow' => $flow,
            'lines' => $onScreen,
            'choices' => $choices,
            'summary' => $step->isReview() ? $plan->summary($choices) : null,
            // Every line not on this screen rides along, so the review has the
            // lot and Back has whatever the reader chose.
            'carry' => Carry::fields('rows', array_map(
                fn (array $choice) => ['choice' => $choice['choice']->value, 'amount' => $choice['amount']],
                array_diff_key($choices, $onScreen),
            )),
        ]);
    }
}
