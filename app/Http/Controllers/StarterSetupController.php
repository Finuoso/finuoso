<?php

namespace App\Http\Controllers;

use App\BudgetPlanning\StarterSetup;
use App\BudgetPlanning\StarterStep;
use App\Enums\AccountType;
use App\Models\Category;
use App\Modules\ModuleRegistry;
use App\Services\CategorySetInstaller;
use App\Services\GuidanceEvaluator;
use App\Services\PromptInbox;
use App\Support\UserClock;
use App\Wizards\Carry;
use App\Wizards\WizardStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The first-run setup: categories, accounts and a first budget, step by step,
 * for an account that has no categories yet. The Set up categories modal's
 * first option, and where a new account lands: the intro is the app's welcome.
 *
 * The wizard engine's posted-state shape (docs/wizard-rules.md): Back and Next
 * one action, nothing written until the review's Create. Refused once any
 * category exists — from then on the planner is where categories and budgets
 * are changed, and a second pass here could only duplicate them.
 *
 * From November it budgets next year as well (StarterSetup::years()). In
 * December it lands on next year's planner (StarterSetup::$planYear), the year
 * the newcomer is planning; in November it still lands on this one.
 */
class StarterSetupController extends Controller
{
    /** The flash key the planner reads as "just set up": B1's sentence is its value. */
    public const ARRIVAL = 'setup_arrival';

    public function __construct(
        private readonly CategorySetInstaller $installer,
        private readonly ModuleRegistry $modules,
    ) {}

    public function start(): View|RedirectResponse
    {
        if ($refused = $this->guard()) {
            return $refused;
        }

        $setup = $this->setup();

        return $this->render($setup, $setup->steps->first(), $setup->state());
    }

    public function step(Request $request): View|RedirectResponse
    {
        if ($refused = $this->guard()) {
            return $refused;
        }

        $setup = $this->setup();

        return $this->render($setup, $setup->steps->fromRequest($request), $setup->state($request));
    }

    public function save(Request $request, GuidanceEvaluator $guidance, PromptInbox $prompts): RedirectResponse
    {
        if ($refused = $this->guard()) {
            return $refused;
        }

        $setup = $this->setup();
        $state = $setup->state($request);

        if (! $setup->write($request->user(), $state)) {
            return redirect()->route('budget.setup.start')
                ->with('status', 'Choose at least one category to start with.');
        }

        // The snapshot was built before the tools were on, and every registry
        // filters on them (the ModuleController write does the same).
        $guidance->forget($request->user());

        // The arrival banner says what comes next, so the welcome card has
        // nothing left to add at the next sign-in.
        if (PromptInbox::enabled()) {
            $prompts->answer($request->user(), 'welcome', 'acted');
        }

        $status = "You're set up. These are your categories and your {$setup->planYear} budget; change anything here.";
        if ($setup->startsOnNextYear()) {
            $status .= " The rest of {$setup->year} has the same figures.";
        } elseif ($next = $setup->nextYear()) {
            $status .= " Your {$next} budget is ready too, with the same figures.";
        }

        // An arrival, not a toast: the planner reads it once to open every group
        // and to show a banner that stays until dismissed (the first-run setup
        // rule). Flashed, so a later visit is an ordinary one.
        return redirect()->route('budget.index', $setup->planYear)->with(self::ARRIVAL, $status);
    }

    private function guard(): ?RedirectResponse
    {
        return Category::forUser()->exists()
            ? redirect()->route('budget.index')->with('status', 'You already have categories, so there is nothing to set up. Change them here.')
            : null;
    }

    private function setup(): StarterSetup
    {
        return new StarterSetup($this->installer, $this->modules, UserClock::today());
    }

    /**
     * @param  array{keep: array<int, bool>, accounts: list<array{name: string, type: AccountType, balance: ?float}>, amounts: array<int, ?float>, tools: array<string, bool>}  $state
     */
    private function render(StarterSetup $setup, WizardStep $step, array $state): View
    {
        $on = $step->payload();

        // Every field not drawn as a real input on this screen rides along,
        // with each checkbox's state as an explicit 0/1.
        $carry = [];
        if ($on !== StarterStep::Categories) {
            $carry += Carry::fields('keep', array_map(fn (bool $keep) => $keep ? '1' : '0', $state['keep']));
        }
        if ($on !== StarterStep::Accounts) {
            $carry += Carry::fields('accounts', array_map(fn (array $row) => [
                'name' => $row['name'], 'type' => (string) $row['type']->value, 'balance' => $row['balance'],
            ], $state['accounts']));
        }
        if ($on !== StarterStep::Budget) {
            $carry += Carry::fields('amounts', $state['amounts']);
        }
        if ($on !== StarterStep::Tools) {
            $carry += Carry::fields('tools', array_map(fn (bool $on) => $on ? '1' : '0', $state['tools']));
        }

        return view(match (true) {
            $step->isIntro() => 'budget.setup.intro',
            $step->isReview() => 'budget.setup.review',
            default => 'budget.setup.'.$on->value,
        }, [
            'setup' => $setup,
            'step' => $step,
            'state' => $state,
            'kept' => $setup->kept($state),
            'accounts' => $step->isReview() ? $setup->accounts($state) : [],
            'tools' => $setup->tools($state),
            'summary' => $step->isReview() || $on === StarterStep::Budget ? $setup->summary($state) : null,
            'carry' => $carry,
        ]);
    }
}
