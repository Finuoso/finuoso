<?php

namespace App\Http\Controllers;

use App\Enums\CashFlow;
use App\Enums\Employment;
use App\Enums\GoalTargetSource;
use App\Enums\PayrollPart;
use App\Guidance\Arrival;
use App\Guidance\FollowThrough;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Models\Situation;
use App\Services\GoalBudgetReconciler;
use App\Services\GoalTargetEstimator;
use App\Services\GuidanceEvaluator;
use App\Support\CloseoutPartners;
use App\Support\CurrentUser;
use App\Support\EmergencyFundFactors;
use App\Support\GoalTargetRecommendation;
use App\Support\NumericInput;
use App\Support\SavingsVersusDebt;
use App\Support\UserClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SavingsGoalController extends Controller
{
    public function __construct(private GoalTargetEstimator $estimator) {}

    public function index(Request $request, GuidanceEvaluator $evaluator, GoalBudgetReconciler $reconciler): View
    {
        // ordered(), not orderBy('target_date'), which sorts NULLs first in
        // both drivers and so floats every ongoing goal above the dated ones.
        $goals = SavingsGoal::forUser()->open()->with('accounts')->ordered()->get();

        // The Finished section. Ordered by when they were closed rather than by
        // ordered(), which sorts on a target date that has stopped meaning
        // anything: what a reader wants from this list is the most recent thing
        // they finished, not the one whose deadline happened to be soonest.
        // Accounts are not eager-loaded — closing detaches them, so a closed
        // goal never has any, and currentAmount() reads the stored column.
        $finished = SavingsGoal::forUser()->closed()->orderByDesc('closed_at')->get();

        // One refresh per goal, read twice. drift() re-runs the recipe
        // internally, so asking it and then asking for the caution separately
        // would run every recipe twice — including the insurance projection,
        // which is the expensive basis. Both readings come off this map.
        //
        // Deliberately not memoized inside the estimator: it would save two
        // queries per derived goal, and would make a read after a write in
        // the same request answer with the figure from before it.
        $fresh = $goals->mapWithKeys(
            fn (SavingsGoal $goal) => [$goal->id => $this->estimator->refresh($goal)],
        );

        // Two nudges carried here rather than left to the landing-page banner:
        // the expensive-debt one because this is where the money it talks about
        // is being set aside, and the stale-balance one because a dated goal's
        // saved-so-far is a figure only this page shows. carried() handles the
        // Showing state and the banner-duplicate check for both.
        return view('savings.index', [
            'debtNudge' => $evaluator->carried($request->user(), 'high-apr-vs-savings'),
            'staleNudge' => $evaluator->carried($request->user(), 'goal-balance-stale'),
            // finish: goal-reached and debt-goal-deadline open the close-out;
            // cushion: emergency-cushion opens the fund's edit modal on the
            // starter-cushion field; months: emergency-fund-variable-income, on
            // how many months it covers.
            'arrival' => Arrival::fromRequest($request, $evaluator, ['finish', 'cushion', 'months']),
            'goals' => $goals,
            // Each linked goal's budget line against what the goals on it need
            // a month, keyed by goal id. Read across every open goal at once, so
            // a line funding two goals is weighed against both.
            'funding' => $reconciler->forGoals($goals),
            'finished' => $finished,
            // Manual, open goals a leftover could be moved into. Linked goals are
            // absent on purpose — writing current_amount on one changes a column
            // currentAmount() does not read. See CloseoutPartners.
            'leftoverTargets' => CloseoutPartners::leftoverDestinations(),
            // The debts a finishing goal could have paid off. Asked of
            // CloseoutPartners rather than read here, so both sides of the
            // close-out learn about each other in one place.
            'closeoutDebts' => CloseoutPartners::openDebts(),
            // Keyed by goal id rather than hung on the model, so a goal that
            // is not derived simply has no entry and the card's if is the only
            // test, and filtered to the drifts worth acting on by the same test
            // GoalTargetDriftedRule applies — a nudge can never send the reader
            // to a card that offers nothing to press.
            'drift' => $goals->mapWithKeys(
                fn (SavingsGoal $goal) => [$goal->id => $this->estimator->driftFrom($goal, $fresh[$goal->id])],
            )->filter(fn (?array $drift) => $drift !== null && GoalTargetEstimator::meaningful($drift)),
            // The debt source's verdict on itself, carried onto the card as well
            // as the modal: a goal saving beside a 22% card is one the app should
            // still be clear about a year later, not only at the moment it was
            // created. Free here — the recommendation is already in hand.
            'cautions' => $fresh->map(fn (?GoalTargetRecommendation $r) => $r?->caution)
                ->filter(fn (?SavingsVersusDebt $caution) => $caution !== null),
            // Empty when the user has turned Accounts off; the view already hides
            // the whole link picker for anyone with no accounts to pick.
            'accounts' => $this->linkableAccounts(),
            // Resolved here rather than named in Blade, the convention every
            // other enum-backed picker in this app follows.
            'targetSources' => GoalTargetSource::available(),
            // Someone who sets tax aside from their own pay stops owing it when
            // the pay stops, so a new fund of theirs opens with it left out.
            // Leaving income tax out starts ticked for someone who sets their own
            // aside, and for someone who has said which lines come out of a paycheck.
            'skipTaxByDefault' => Situation::current()->employment === Employment::SelfEmployed
                || Category::forUser()->where('payroll_part', PayrollPart::Tax)->exists(),
            // The pickers a derived target needs. Money-out only for the budget
            // line, the same filter the debt and retirement funding links use:
            // an income line has an annual figure too, and saving up a year of
            // your salary is not what a sinking fund is.
            'budgetLines' => Category::forUser()->moneyOut()->ordered()->get(),
            'budgetGroups' => Category::forUser()->moneyOut()
                ->distinct()->orderBy('group_name')->pluck('group_name'),
            // Expense only for the emergency fund's optional narrowing, matching
            // the basis groupSpend() actually reads.
            'expenseGroups' => Category::forUser()
                ->where('cash_flow', CashFlow::Expense)
                ->distinct()
                ->orderBy('group_name')
                ->pluck('group_name'),
            // The cross-feature sources' own pickers. Both read the feature's
            // own table, so a user who keeps neither simply sees an empty list
            // and the source explains itself as unavailable.
            'bills' => $this->billsToSaveFor(),
            'debts' => $debts = DebtAccount::forUser()->open()->orderBy('name')->get(),
            // Sent here by the debt Overview to save for one card: the New Goal
            // button opens by itself, filled in from that debt. Nothing is saved.
            'saveFor' => $debts->first(fn (DebtAccount $debt) => $debt->id === (int) $request->query('save_for')
                && $debt->hasPromo() && ! $debt->promoExpired()),
            'insuranceScenarios' => GoalTargetSource::InsuranceGap->isAvailable()
                ? InsuranceScenario::forUser()->orderBy('name')->get()
                : collect(),
        ]);
    }

    /**
     * Re-run this goal's recipe and adopt what it now says.
     *
     * The commit half of recompute-don't-drive, and the only thing in the app
     * that moves a derived target: nothing recomputes on its own, so re-basing
     * is an explicit act the user takes — the charge-basis rule's shape. Its own
     * endpoint rather than a round trip through update(), because the goal's
     * name, dates and links are not in front of the user when they press it.
     */
    public function retarget(SavingsGoal $goal): RedirectResponse
    {
        $this->authorizeGoal($goal);

        $recommendation = $this->estimator->refresh($goal);

        abort_if($recommendation === null, 404);

        if (! $recommendation->available()) {
            return back()->with('status', $recommendation->reason);
        }

        $fresh = $recommendation->derivation();
        $goal->update([
            'target_amount' => $recommendation->amount,
            'target_derivation' => $fresh->toArray(),
        ] + $this->movedDates($goal, $fresh->dueOn()));

        return redirect()->route('savings-goals.index')->with('status', 'Target updated.');
    }

    /**
     * A bill's new due date, for a goal that has a date. Once the old one has gone
     * the goal is starting over, so its start moves too: measured from last year's
     * start, a goal just spent would read as far behind.
     *
     * @return array<string, Carbon>
     */
    private function movedDates(SavingsGoal $goal, ?Carbon $due): array
    {
        $was = $goal->targetDerivation()->dueOn();
        if ($due === null || $goal->isOngoing() || $was?->isSameDay($due)) {
            return [];
        }

        $today = UserClock::today();

        return ['target_date' => $due] + ($was?->lessThanOrEqualTo($today) ? ['started_on' => $today] : []);
    }

    /**
     * Bills big enough to save up for: the ones that come less often than monthly
     * and have a payment to come.
     *
     * @return Collection<int, Bill>
     */
    private function billsToSaveFor(): Collection
    {
        return Bill::forUser()->outgoing()->whereNull('paused_at')->with('dates')->orderBy('name')->get()
            ->filter(fn (Bill $bill) => $bill->frequency->isSeldom() && $bill->agenda()->next !== null)
            ->values();
    }

    /**
     * What the app would set this target to — the modal's live readout as the
     * source or its parameters change.
     *
     * **Seeds only, and no write of any kind**, the shape
     * `retirement.spend.estimate` and `debts.charge-observation` already have.
     * The figure is committed by saving the goal, which is what keeps one
     * recipe from being computed here and a different one stored there.
     */
    public function targetEstimate(Request $request): JsonResponse
    {
        $source = GoalTargetSource::tryFrom((string) $request->query('target_source', ''));

        // A source whose tool is off does not exist for this user (docs/module-rules.md).
        abort_if($source === null || ! $source->isAvailable(), 404);

        $params = (array) $request->query('target_params', []);
        $result = $this->estimator->recommend($source, $params);
        $tax = $source === GoalTargetSource::MonthsOfExpenses
            ? $this->estimator->incomeTax(array_map('strval', array_filter((array) ($params['groups'] ?? []), is_scalar(...))))
            : null;

        return response()->json([
            'available' => $result->available(),
            'amount' => $result->amount,
            'basis' => $result->basis,
            'basis_noun' => $result->basisNoun,
            'source_note' => $result->sourceNote,
            'reason' => $result->reason,
            // The day a bill is due, which the dialog takes as the goal's date.
            'due_on' => $result->available() ? $result->derivation()->dueOn()?->toDateString() : null,
            // Null for every source but the debt one, and null there too when
            // the selection is neither losing money nor racing a promotion —
            // the absence is the third outcome, so the modal simply draws
            // nothing. See App\Support\SavingsVersusDebt.
            'caution' => $result->caution === null ? null : [
                'level' => $result->caution->verdict->value,
                'text' => $result->caution->text,
                // The date the goal has to beat, offered to the target-date
                // field rather than written into it: filling a date the reader
                // did not ask for is the same overreach as overwriting a target
                // they rounded.
                'suggested_date' => $result->caution->promoEndsOn?->toDateString(),
                // The same rendering the sentence beside it uses — a button
                // reading 2027-03-15 under a sentence reading Mar 15, 2027 makes
                // the reader check whether they are the same date.
                'suggested_date_label' => $result->caution->promoEndsOnLabel(),
            ],
            // The emergency fund's Level 2 question: what a month of these
            // expenses is, and what in the reader's own figures argues for
            // holding one. Facts beside the checkbox, never a ticked box. See
            // App\Support\EmergencyFundFactors.
            'ladder' => $source === GoalTargetSource::MonthsOfExpenses && $result->available() ? [
                'month' => round($result->basis, 2),
                'factors' => EmergencyFundFactors::for($result->basis),
            ] : null,
            // Tax on income inside those expenses, offered as something to leave
            // out. Null when there is none, so the modal has nothing to ask.
            'income_tax' => ($tax['monthly'] ?? 0) > 0 ? $tax : null,
        ]);
    }

    public function store(Request $request, GuidanceEvaluator $guidance): RedirectResponse
    {
        $data = $this->validated($request);
        $accountIds = Arr::pull($data, 'account_ids') ?? [];

        DB::transaction(function () use ($data, $accountIds) {
            SavingsGoal::query()->create($data)->accounts()->sync($accountIds);
        });

        // Creating the goal is the answer to savings-without-goal, and an edit
        // below can be the answer to any of the goal rules: see the guidance
        // cache rule in docs/guidance-framework.md.
        $guidance->forget($request->user());

        return redirect()->route('savings-goals.index')->with('status', 'Goal created.');
    }

    public function update(
        Request $request,
        SavingsGoal $goal,
        FollowThrough $followThrough,
        GuidanceEvaluator $guidance,
    ): RedirectResponse {
        $this->authorizeGoal($goal);
        // The goal goes in so resolveStartedOn() can fall back to the stored
        // start date: an ongoing goal posts none, and must keep its anchor.
        $data = $this->validated($request, $goal);
        $accountIds = Arr::pull($data, 'account_ids') ?? [];

        DB::transaction(function () use ($goal, $data, $accountIds) {
            $goal->update($data);
            $goal->accounts()->sync($accountIds);

            // Pressing Save is a review even when nothing moved, and
            // RevisitSavingsGoalRule reads updated_at as "when did the user last
            // look at this target". Eloquent skips the write for a clean model
            // and sync() does not touch the parent, so ask explicitly — one
            // extra UPDATE on an action taken by hand.
            if (! $goal->wasChanged()) {
                $goal->touch();
            }
        });

        $guidance->forget($request->user());

        // Wrapped for the emergency-cushion arrival, which opens this modal on
        // the cushion field: the arrival rule's closing of the loop.
        return redirect()->route('savings-goals.index')
            ->with('status', $followThrough->status($request, 'Goal updated.'));
    }

    public function destroy(SavingsGoal $goal): RedirectResponse
    {
        // owns(), not authorizeGoal(): a finished goal must still be deletable.
        $this->owns($goal);
        $goal->delete();

        return redirect()->route('savings-goals.index')->with('status', 'Goal deleted.');
    }

    /**
     * The accounts a goal's saved amount may be read from: ones that can hold
     * money, so never a credit card, whose balance is what is owed. The picker
     * and the validation share this so they cannot disagree. An account some
     * goal already reads stays in, or editing a goal linked to a card before
     * this rule would quietly unlink it.
     *
     * @return Collection<int, Account>
     */
    private function linkableAccounts(): Collection
    {
        return Account::visible()->withExists('savingsGoals')->ordered()->get()
            ->filter(fn (Account $account) => $account->type->canBeAsset() || $account->savings_goals_exists)
            ->values();
    }

    private function validated(Request $request, ?SavingsGoal $goal = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['target_amount', 'current_amount']));

        // The starter cushion is a money field too, nested under the recipe.
        if (is_array($request->input('target_params'))) {
            $request->merge(['target_params' => NumericInput::sanitizeFields(
                $request->input('target_params'), ['cushion'],
            )]);
        }

        // Resolved *before* validation runs, so the comparison on target_date
        // below always has a real date on the other side. Laravel's date rules
        // read the other field's value at compare time and treat a null one as
        // timestamp 0, so the mirror-image rule — `before:target_date` on
        // started_on — rejects every start date on a goal that has no target
        // date, which is exactly the ongoing goals this release adds.
        $request->merge(['started_on' => $this->resolveStartedOn($request, $goal)]);

        $source = GoalTargetSource::tryFrom((string) $request->input('target_source', ''));

        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('savings_goals', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($goal?->id),
            ],
            // Still required and still gt:0 even when a source is chosen. The
            // recipe recommends; this column is what every reader of a goal
            // trusts, and the user may round the suggestion or type over it
            // entirely. See the derived-target rule in docs/savings-goal-rules.md.
            'target_amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            // Refused, not just hidden, when its tool is off — the accounts-off rule's
            // validation half, for a module (docs/module-rules.md).
            'target_source' => ['nullable', Rule::enum(GoalTargetSource::class)->only(GoalTargetSource::available())],
            'started_on' => ['required', 'date'],
            // Absent means an ongoing goal. The modal disables both date inputs
            // rather than posting a mode flag, so the payload says what the
            // column says: no target date, no time trend. after_or_equal rather
            // than after, matching InsurancePolicyController's gte:start_year —
            // a "save $500 by Friday" goal created on Friday is legitimate, and
            // expectedProgress() already handles the zero-length window.
            'target_date' => ['nullable', 'date', 'after_or_equal:started_on'],
            // Not just unavailable in the UI: with Accounts off a posted id must be
            // refused, or a goal could be re-linked to a ledger the user cannot see.
            'account_ids' => [CurrentUser::accountsEnabled() ? 'nullable' : 'prohibited', 'array'],
            'account_ids.*' => [Rule::in($this->linkableAccounts()->pluck('id'))],
            'current_amount' => ['required_without:account_ids', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            // The budget line that pays into the goal: the debt and retirement
            // funding links' rule verbatim, money-out lines only, from the same
            // scope the picker renders, so what is offered and what is accepted
            // cannot disagree.
            'category_id' => [
                'nullable', 'integer',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
                Rule::in(Category::forUser()->moneyOut()->pluck('id')),
            ],
        ] + $this->paramRules($source), [], [
            'category_id' => 'funding budget line',
            'started_on' => 'start date',
            'target_date' => 'target date',
            'target_params.category_id' => 'budget line',
            'target_params.group_name' => 'budget group',
            'target_params.months' => 'number of months',
            'target_params.cushion' => 'starter cushion',
            'target_params.bill_id' => 'bill',
            'target_params.scenario_id' => 'insurance scenario',
            'target_params.debt_ids' => 'debts',
        ]);

        // Written explicitly because validate() omits a key that was never
        // posted: without it a timed goal switched to ongoing would silently
        // keep the target date it used to have, and a goal switched back to a
        // typed target would keep a recipe it no longer has a source for.
        // category_id likewise: the picker is not rendered for someone with no
        // money-out lines, and an absent key must not leave an old link behind.
        return $this->withDerivation($data, $source) + ['target_date' => null, 'category_id' => null];
    }

    /**
     * Validation for the chosen source's parameters, or nothing when the target
     * is typed.
     *
     * The shape comes from the enum, which is the only place it is written; the
     * two ownership rules are composed here because they need CurrentUser, and
     * an enum method that throws for a console command or a guest is a worse
     * trade than this seam. The same division InsuranceLineItemController keeps
     * with InsuranceLineItemLink.
     *
     * @return array<string, list<mixed>>
     */
    private function paramRules(?GoalTargetSource $source): array
    {
        if ($source === null) {
            return [];
        }

        $rules = [];

        foreach ($source->params() as $key => $rule) {
            $rules['target_params.'.$key] = $rule;
        }

        if ($source === GoalTargetSource::AnnualBudget) {
            // Exactly one of the two: a category is one line, a group is every
            // line under a heading, and naming both would leave the estimator
            // silently preferring one.
            $rules['target_params.category_id'][] = 'required_without:target_params.group_name';
            $rules['target_params.category_id'][] = Rule::exists('categories', 'id')
                ->where('user_id', CurrentUser::id());
            $rules['target_params.group_name'][] = 'required_without:target_params.category_id';
        }

        if ($source === GoalTargetSource::NextBill) {
            $rules['target_params.bill_id'][] = Rule::in($this->billsToSaveFor()->pluck('id'));
        }

        if ($source === GoalTargetSource::DebtBalances) {
            $rules['target_params.debt_ids.*'][] = Rule::exists('debt_accounts', 'id')
                ->where('user_id', CurrentUser::id());
        }

        if ($source === GoalTargetSource::InsuranceGap) {
            $rules['target_params.scenario_id'][] = Rule::exists('insurance_scenarios', 'id')
                ->where('user_id', CurrentUser::id());
        }

        return $rules;
    }

    /**
     * Swap the posted parameters for the recipe that produced the figure.
     *
     * The derivation is built by the recommendation itself rather than assembled
     * here, so what was computed and what is stored cannot differ — which is
     * what makes a later drift comparison a statement about the world rather
     * than about a transcription.
     *
     * A source the app cannot currently answer for is **refused** rather than
     * stored: an unrunnable recipe would sit on the goal producing no
     * recommendation and no drift, looking derived while behaving typed. The
     * modal has already asked for the figure over the estimate endpoint, so
     * reaching this is a form left open while the underlying data went away.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withDerivation(array $data, ?GoalTargetSource $source): array
    {
        $params = Arr::pull($data, 'target_params') ?? [];

        if ($source === null) {
            $data['target_source'] = null;
            $data['target_derivation'] = null;

            return $data;
        }

        $recommendation = $this->estimator->recommend($source, $params);

        if (! $recommendation->available()) {
            throw ValidationException::withMessages(['target_source' => $recommendation->reason]);
        }

        // Assigned rather than unioned: validate() has already returned the
        // posted string under this key, and `+` would keep it.
        $data['target_source'] = $source;
        $data['target_derivation'] = $recommendation->derivation()->toArray();

        return $data;
    }

    /**
     * The goal's start date: what was posted, else what it already had, else today.
     *
     * The middle case is the ongoing one — the checkbox disables the field, so
     * an ongoing goal posts no start and must keep the anchor it was created
     * with, or flipping back to a dated goal would silently restart its window.
     */
    private function resolveStartedOn(Request $request, ?SavingsGoal $goal): string
    {
        $posted = $request->input('started_on');

        return filled($posted) && is_string($posted)
            ? $posted
            : ($goal?->started_on?->toDateString() ?? UserClock::today()->toDateString());
    }

    /**
     * A finished goal is not editable and cannot be re-targeted: its figures
     * stopped being live the moment it closed, and re-running a recipe against
     * one would be maintaining a number nobody is saving toward. Its Edit button
     * is Reopen instead.
     *
     * destroy() deliberately uses owns() rather than this — closing is "this is
     * finished" and deleting is "I do not want the record", and a reader doing
     * the second should not have to undo the first on the way.
     */
    private function authorizeGoal(SavingsGoal $goal): void
    {
        $this->owns($goal);
        abort_if($goal->isClosed(), 404);
    }

    private function owns(SavingsGoal $goal): void
    {
        abort_unless($goal->user_id === CurrentUser::id(), 404);
    }
}
