<?php

namespace App\Http\Controllers;

use App\Enums\RolloverScope;
use App\Guidance\Arrival;
use App\Http\Controllers\Concerns\BuildsDebtContext;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Services\CardChargeObserver;
use App\Services\DebtBudgetReconciler;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use App\Services\GuidanceEvaluator;
use App\Services\PaymentAxis;
use App\Services\PromoOutlook;
use App\Services\RolloverComparison;
use App\Support\CloseoutPartners;
use App\Support\CurrentUser;
use App\Support\DebtHistory;
use App\Support\DebtProgress;
use App\Support\NumericInput;
use App\Support\ViewPreference;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DebtAdvisorController extends Controller
{
    use BuildsDebtContext;

    /**
     * Overview: what the current course costs, how every plan compares against
     * it, and the schedule that follows. Read-only — debts are edited on their
     * own tab and plans on theirs.
     *
     * Nothing is singled out any more. There used to be a plan "in force" and
     * these three figures were asked of it; a plan is a proposal until it is
     * applied, at which point its moves are in the debts and the current
     * course *is* it. Passing null is that change, spelled once.
     */
    public function index(
        DebtPlanProjector $projector,
        PaymentAxis $axis,
        DebtBudgetReconciler $reconciler,
        CardChargeObserver $observer,
        RolloverComparison $rollover,
        PromoOutlook $promos,
    ): View {
        $context = $this->debtContext($projector);

        $debts = $context['debts'];

        return view('debts.index', $context + [
            'curve' => $this->paymentCurve($axis, $context),
            'choices' => $rollover->of($debts, $context['settings']),
            'promos' => $debts->isEmpty() ? [] : $promos->of($debts, $context['comparison']['baseline']),
            // Whether the budget specifically allocated to these debts even
            // covers their interest — a fact only the reconciler's
            // category-linked scoping can answer, surfaced as an alert here
            // rather than only on the Debts tab's own informational card.
            'reconciliation' => $debts->isEmpty() ? null : $reconciler->forUser($debts),
            // What is owed today, beside what the course does about it. The
            // dashboard's debt widget has always led with this figure; the
            // advisor's own Overview carried every consequence of the balance
            // (the date, the interest) and never the balance itself.
            'owed' => [
                'total' => round((float) $debts->sum(fn ($d) => (float) $d->balance), 2),
                'count' => $debts->count(),
            ],
            'history' => $debts->isEmpty() ? null : $this->history($debts, $observer),
        ]);
    }

    /**
     * "How you've been doing": every balance reading the user has, closed
     * debts' included, so a finished debt's last stretch is still on the line.
     * Two queries; the ledger is read only while accounts are on.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    private function history($debts, CardChargeObserver $observer): ?DebtHistory
    {
        $readings = DebtBalanceReading::forUser()->get(['id', 'debt_account_id', 'balance', 'read_on', 'kind']);

        if ($readings->isEmpty()) {
            return null;
        }

        $accountsOn = CurrentUser::accountsEnabled();

        return DebtHistory::of(
            $readings,
            DebtAccount::forUser()->closed()->get(['id', 'name', 'closed_at']),
            $accountsOn ? $debts->pluck('account')->filter()->values() : collect(),
            $accountsOn ? $observer : null,
        );
    }

    /**
     * The current course along the whole payment axis — the third answer to
     * "what should I pay?", and the only one that is not a property of a single
     * debt. A balance target and a pay-by date constrain one debt; how much to
     * put toward the debts at all is a budget-level question, and until now it
     * was a bare number field with nothing showing what the number bought.
     *
     * Plan series are opt-in behind `debt.axis_plans`. The sweep is
     * MAX_POINTS × courses whole-portfolio simulations, and while simulate()
     * issues no queries, a default page load should not spend eight of those
     * sweeps on plans the reader may not be comparing today. `data-view-pref-reload`
     * is what makes a toggle work for data the server either computed or did
     * not.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function paymentCurve(PaymentAxis $axis, array $context): ?array
    {
        $debts = $context['debts'];

        // No amount to choose while every debt is on its regular payment.
        if ($debts->every(fn (DebtAccount $d) => $d->regular_payment_only) || $context['capacity'] === null) {
            return null;
        }

        $courses = [[
            'key' => 'course',
            'label' => 'Current course',
            'slot' => 1,
            'actions' => [],
            // The reader's own switches, because this line has to agree with
            // the current-course card above it — the impact row carries that
            // card's stats in that card's order precisely so the two can be
            // read against each other, and the card projects through the
            // settings row. Forcing the axis's own defaults here made them
            // quote different month counts for one payment.
            'settings' => $this->courseSettings($context['settings'], $context['settings']),
        ]];

        // Each plan's own committed payment — the comparison table's "Monthly"
        // column — pinned on the axis as a marker in that plan's own color, so
        // "what does this plan actually mean to pay" reads off the chart rather
        // than only off the table below it. Skipped past the palette's 8-series
        // limit, the same degrade-quietly a colourless series already gets.
        // Also fed into `reach`, the analyzer's own `'reach' => [$clearingPayment]`
        // precedent — a marker the caller needs to point at has to say so, or the
        // axis has no reason to stretch past what today's payment and the funded
        // ceiling already ask for, and the marker falls off the edge.
        $markers = [];
        $reach = [];

        if (ViewPreference::get('debt.axis_plans')) {
            foreach ($context['comparison']['plans'] ?? [] as $row) {
                $plan = $context['plans']->firstWhere('id', $row['plan_id']);
                if ($plan === null) {
                    continue;
                }

                $courses[] = [
                    'key' => 'plan-'.$plan->id,
                    'label' => $plan->name,
                    // The comparison table's own slot, so a plan keeps one
                    // color across both surfaces.
                    'slot' => $row['slot'],
                    'actions' => $plan->actions
                        ->map(fn ($action) => ['type' => $action->type, 'params' => $action->params])
                        ->all(),
                    // The plan's own behaviour, for the same reason: its line
                    // and its row in the comparison table below are answers to
                    // the same question and must move together. Its *pool* is
                    // deliberately absent — the axis is the pool, and the
                    // plan's own figure is the marker below instead. See the
                    // plan-payment inheritance rule.
                    'settings' => $this->courseSettings($plan, $context['settings']),
                ];

                // Only a plan that named its own monthly amount gets a marker.
                // One that inherits is, by construction, paid exactly what the
                // course is paid, so its line would land on the course's own
                // payment — and with several inheriting plans on screen the
                // axis carried N identical dashed lines stacked on one x, each
                // labeled with a different plan name. The marker exists to say
                // "this plan intends a different payment"; there is nothing to
                // say when it intends the same one.
                if ($row['slot'] !== null && ! $row['pool_inherited']) {
                    $markers[] = [
                        'key' => 'plan-'.$plan->id,
                        'payment' => $row['monthly_total'],
                        'label' => $plan->name,
                        'slot' => $row['slot'],
                    ];
                    $reach[] = $row['monthly_total'];
                }
            }
        }

        $curve = $axis->build(
            $debts,
            $courses,
            $context['capacity'],
            // Nothing above clearing every balance this month is worth plotting.
            round((float) $debts->reject(fn ($d) => $d->regular_payment_only)->sum(fn ($d) => (float) $d->balance), 2),
            [
                'current_payment' => $context['comparison']['baseline']['monthly_total'] ?? null,
                'markers' => $markers,
                'reach' => $reach,
                // The bands describe the course the reader is on, never the
                // plan lines drawn beside it. Include my plans is a display
                // toggle, and a display toggle that repaints the funding bands
                // reads as one that changes what you can afford.
                'band_series' => [0],
                'copy' => ['clears' => 'your debts clear', 'never_clears' => 'your debts never clear'],
            ],
        );

        // Open on what they pay today rather than on the axis floor, which is
        // where the impact figures read as a difference of nothing — the card
        // then answers "what would paying *more* buy" from the point the reader
        // is actually standing on. The two coincide whenever the monthly amount
        // is only the minimums, which is the common case and why the difference
        // went unnoticed.
        $curve['selected'] = $curve['current_index'];

        return $curve;
    }

    /**
     * The behavioural half of a course, read off whichever row defines it — a
     * stored plan, or the settings row that is the current course. Both spell
     * these two the same way, which is what lets one method serve both and is
     * why `DebtPlanProjector` can take either.
     *
     * `strategy` and `extra_payment` are absent on purpose; see
     * PaymentAxis::project(), which explains why neither could be honoured.
     *
     * The rate is the reader's whichever row is asked, so it comes from the
     * settings row both times.
     *
     * @return array{rollover: bool, min_cascade_apr: float, high_interest_apr: float}
     */
    private function courseSettings(DebtPlan|DebtPlanSetting $of, DebtPlanSetting $settings): array
    {
        return [
            'rollover' => (bool) $of->rollover,
            'min_cascade_apr' => (float) $of->min_cascade_apr,
            'high_interest_apr' => $settings->highInterestApr(),
        ];
    }

    /**
     * The inputs: one row per debt, what the budget says about them, and the
     * closing avalanche-vs-snowball advice — see the strategy rule in
     * docs/debt-rules.md.
     */
    public function debts(
        DebtPlanProjector $projector,
        DebtPayoffCalculator $calculator,
        DebtBudgetReconciler $reconciler,
        CardChargeObserver $observer,
        Request $request,
        GuidanceEvaluator $evaluator,
    ): View {
        $context = $this->debtContext($projector);

        $debts = $context['debts'];

        // The reader's last two reported balances per debt, against what the
        // minimums alone would have done — or, for a linked card, against what
        // its ledger shows was paid in. Two readings each is all DebtProgress
        // reads, so the eager load is limited to them. See the progress rule.
        $debts->load(['balanceReadings' => fn ($query) => $query->limit(2), 'asset']);

        return view('debts.debts', $context + [
            // A reader sent here by a nudge's button: which row's modal to open,
            // and which section of it. See the arrival rule.
            'arrival' => Arrival::fromRequest($request, $evaluator, ['charges', 'closeout', 'asset']),
            'progress' => $debts->mapWithKeys(fn (DebtAccount $debt) => [
                $debt->id => DebtProgress::of($debt, $debt->balanceReadings, $calculator, $observer),
            ])->filter(),
            'reconciliation' => $reconciler->forUser($debts),
            // The Paid off section. By when they were closed, not by APR — a
            // rate is a fact about a debt you still owe, and ordering finished
            // ones by it would put a card cleared two years ago above one
            // cleared last week.
            'finished' => DebtAccount::forUser()->closed()->orderByDesc('closed_at')->get(),
            // Goals a close-out could name as the source of the payment. Asked
            // of CloseoutPartners rather than read here: no debt page may read
            // SavingsGoal directly — see the debt-savings contact rule.
            'closeoutGoals' => CloseoutPartners::openGoals(),
            // Expense lines only: a debt payment is spending, and an income or
            // transfer line here is only something to scroll past.
            'categories' => Category::forUser()->paysDebt()->ordered()->get(),
            // Only accounts a debt's balance can meaningfully come from — the
            // same canBeOwed() filter the insurance liability link uses, since
            // a checking or savings balance would read as "owed" as a flat
            // zero. Eager-loaded so the picker can gray out ones already
            // linked to a different debt.
            'accounts' => Account::visible()->with('debtAccount')->ordered()->get()
                ->filter(fn ($account) => $account->type->canBeOwed())->values(),
            // What a loan may say it paid for. Every asset, including one another
            // debt already names: a mortgage and a home-equity line share a
            // house. See the asset rule in docs/asset-rules.md.
            'assets' => Asset::forUser()->orderBy('name')->get(),
            'strategies' => $debts->isEmpty()
                ? null
                : $projector->strategies(null, $debts, $context['settings']),
            'promoRelief' => $debts->isEmpty()
                ? []
                : $calculator->promoPayByRelief($debts),
        ]);
    }

    public function updateSettings(Request $request, GuidanceEvaluator $evaluator): RedirectResponse
    {
        $request->merge(NumericInput::sanitizeFields(
            $request->all(),
            ['monthly_pool', 'high_interest_apr'],
        ));

        $validated = $request->validate([
            'monthly_pool' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'rollover_to' => ['sometimes', Rule::enum(RolloverScope::class)],
            'high_interest_apr' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:100'],
        ]);

        $settings = DebtPlanSetting::query()->firstOrNew(['user_id' => CurrentUser::id()]);
        // Each is assigned only when its field was posted: a form that does
        // not render a control must not wipe what it does not know about. `strategy` is
        // one of those — nothing offers it, since every projection runs
        // avalanche — and `extra_payment` joined it 2026-08-20: no form here
        // sets it above 0 any more (see the ROADMAP entry on stacking it with
        // the monthly amount instead of being overridden by it), and the
        // column keeps whatever it holds.
        if ($request->has('monthly_pool')) {
            $settings->monthly_pool = ($validated['monthly_pool'] ?? null) === null
                ? null
                : (float) $validated['monthly_pool'];
        }
        if ($request->hasAny(['rollover_to', 'high_interest_apr'])) {
            $was = $settings->highInterestApr();
            $rate = (float) ($validated['high_interest_apr'] ?? $was);

            $settings->choose(
                isset($validated['rollover_to']) ? RolloverScope::from($validated['rollover_to']) : $settings->scope(),
                $rate,
            );

            // A plan on "High-interest debts only" was following the old rate,
            // and the rate is the reader's rather than the plan's. One holding
            // a different limit, saved before there was a rate, keeps it.
            if (abs($rate - $was) > 0.00005) {
                DebtPlan::forUser()->where('min_cascade_apr', round($was, 4))
                    ->where('min_cascade_apr', '>', 0)
                    ->update(['min_cascade_apr' => $rate]);

                // The savings suggestions read this rate.
                $evaluator->forget($request->user());
            }
        }
        $settings->save();

        return redirect()->route('debt-advisor');
    }
}
