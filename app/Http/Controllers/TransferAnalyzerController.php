<?php

namespace App\Http\Controllers;

use App\DebtPlanning\OfferStep;
use App\DebtPlanning\OfferWizard;
use App\Enums\OfferKind;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Services\OfferAnalyzer;
use App\Services\PaymentCapacityService;
use App\Support\CurrentUser;
use App\Support\GoalSeeds;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "I have a 0% offer with a 5% fee — is it worth it?"
 *
 * The question the whole feature was built for, answered without making anybody
 * create a plan first. App\Services\OfferAnalyzer holds the arithmetic; this is
 * the request half — validation, the payment capacity the bands are drawn from,
 * and keeping the answer as a plan.
 *
 * Deliberately **not** using BuildsDebtContext. That trait projects every stored
 * plan through DebtPlanProjector::compare() to build a comparison this page has
 * never rendered, which cost more than the entire payment sweep that replaced
 * the old 2x2. All this page needs is the user's debts.
 */
class TransferAnalyzerController extends Controller
{
    /**
     * The front door. A fresh visit is the walk-through's intro; `?form=1` is
     * the single form for a reader who would rather see every field at once;
     * and a post the analysis refused comes back here as that same form,
     * holding what was sent, with each message beside its own field. A
     * walk-through that stepped back to the screen owning the field would
     * leave the reader to find which one that was.
     */
    public function show(Request $request, PaymentCapacityService $capacities): View
    {
        $debts = $this->debts();
        $old = (array) $request->old();

        if ($debts->isNotEmpty() && $old === [] && ! $request->boolean('form')) {
            return $this->renderStep($debts, OfferWizard::read([], $debts), 0);
        }

        return view('debts.analyzer', [
            'debts' => $debts,
            'capacity' => $capacities->for($debts),
            'goalSeeds' => GoalSeeds::forUser(),
            'analysis' => null,
            'input' => $old === [] ? null : OfferWizard::read($old, $debts),
        ]);
    }

    /**
     * One screen of the walk-through. Next and Back are this one action: the
     * posted `step` is where to go (docs/wizard-rules.md).
     *
     * Two clamps besides the engine's own. The review is the analysis, which
     * the last screen posts to directly, so asking this action for it lands on
     * the last screen instead. And nothing past the balances screen is drawn
     * while no balance is ticked: every later screen talks about "these
     * balances", and the refusal would otherwise wait three screens to be said.
     */
    public function step(Request $request): View|RedirectResponse
    {
        $debts = $this->debts();

        if ($debts->isEmpty()) {
            return redirect()->route('debt-advisor.analyzer');
        }

        $state = OfferWizard::read($request->all(), $debts);
        $step = OfferWizard::sequence(OfferWizard::kind($state))->fromRequest($request);
        $index = $step->isReview() ? $step->index - 1 : $step->index;
        $balances = OfferWizard::index(OfferStep::Balances);
        $unticked = $state['sources'] === [] && $index > $balances;

        return $this->renderStep($debts, $state, $unticked ? $balances : $index, $unticked);
    }

    /**
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $state
     */
    private function renderStep(Collection $debts, array $state, int $index, bool $unticked = false): View
    {
        $kind = OfferWizard::kind($state);
        $step = OfferWizard::sequence($kind)->at($index);
        $screen = $step->payload();
        $rendered = $step->isIntro() ? ['offer_kind'] : $screen->fields($kind);

        return view($step->isIntro() ? 'debts.analyzer.intro' : 'debts.analyzer.step', [
            'debts' => $debts,
            'step' => $step,
            'screen' => $screen,
            'kind' => $kind,
            'input' => $state,
            'carry' => OfferWizard::carry($state, $rendered, final: $screen === OfferStep::Cash),
            'goalSeeds' => $screen === OfferStep::Cash ? GoalSeeds::forUser() : [],
            'unticked' => $unticked,
        ]);
    }

    public function analyze(
        Request $request,
        OfferAnalyzer $analyzer,
        PaymentCapacityService $capacities,
    ): View {
        $debts = $this->debts();
        [$input, $selected] = $this->checked($request, $debts, $analyzer);

        // Every debt informs the budget reconciliation; only the ticked ones
        // set the floor. A narrowed scope must not narrow the netting, which is
        // why `for()` takes both.
        $capacity = $capacities->for($debts, $selected);

        $analysis = $analyzer->analyze($selected, $input, $capacity, $input['payment'] ?? null);
        $analysis['per_debt'] = $analyzer->againstEachDebt($debts, $selected, $input);

        return view('debts.analyzer', [
            'debts' => $debts,
            'capacity' => $capacity,
            'goalSeeds' => GoalSeeds::forUser(),
            'analysis' => $analysis,
            'input' => $input,
        ]);
    }

    /**
     * Keep the answer: the same offer, stored as a plan.
     *
     * The actions come from the analyzer itself rather than being built a
     * second time here. A transfer is one action carrying every ticked source;
     * a loan is two, because a consolidation loan *is* a new debt plus the lump
     * sum that spends its proceeds across those same sources. The chosen
     * payment rides on the plan's monthly pool, which is how the analysis
     * expressed it too — a saved plan that was paid at a different level from
     * the analysis that produced it would be worse than no plan at all.
     */
    public function save(Request $request, OfferAnalyzer $analyzer): RedirectResponse
    {
        $debts = $this->debts();
        [$input, $selected] = $this->checked($request, $debts, $analyzer);

        $kind = OfferKind::from($input['offer_kind']);
        $payment = $input['payment'] ?? $this->committed($selected);

        $plan = DebtPlan::create([
            'name' => $request->input('plan_name') ?: $kind->label(),
            'strategy' => 'avalanche',
            'monthly_pool' => round($payment, 2),
            'extra_payment' => 0,
            'rollover' => true,
            'min_cascade_apr' => 0,
        ]);

        foreach ($analyzer->actionsFor($selected, $input) as $order => $params) {
            DebtPlanAction::create([
                'plan_id' => $plan->id,
                'type' => $params['type'],
                'sort_order' => $order + 1,
                'params' => $params['params'],
            ]);
        }

        return redirect()->route('debt-plans.index')->with('status', 'Saved as a plan.');
    }

    /**
     * The strict reading, for the analysis and the save alike. A refusal goes
     * to the analyzer's own address, where show() draws the single form with
     * what was sent, rather than back by the Referer: from the walk-through's
     * last screen that is the step action, which answers only a post.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array{0: array<string, mixed>, 1: Collection<int, DebtAccount>}
     */
    private function checked(Request $request, Collection $debts, OfferAnalyzer $analyzer): array
    {
        try {
            $input = $this->validated($request);
            $selected = $this->selected($debts, $input);
            $this->checkAgainstTheDebts($input, $selected, $analyzer);
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('debt-advisor.analyzer'));
        }

        return [$input, $selected];
    }

    /** @return Collection<int, DebtAccount> */
    private function debts(): Collection
    {
        return DebtAccount::forUser()->open()->with('category')->orderByDesc('apr_pct')->get();
    }

    /**
     * The ticked balances as models. Ownership is already settled by the
     * `exists` rule on each row, so this only has to find them.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $input
     * @return Collection<int, DebtAccount>
     */
    private function selected(Collection $debts, array $input): Collection
    {
        $ids = array_map(fn (array $row) => (int) $row['debt_id'], $input['sources']);

        $selected = $debts->filter(fn (DebtAccount $d) => in_array($d->id, $ids, true))->values();

        abort_if($selected->isEmpty(), 404);

        return $selected;
    }

    /** @param  Collection<int, DebtAccount>  $selected */
    private function committed(Collection $selected): float
    {
        return round((float) $selected->sum(fn (DebtAccount $d) => (float) $d->minimum_payment), 2);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        // Normalized first, so the conditional rules below can read it.
        $request->merge([
            'offer_kind' => $request->input('offer_kind') ?: OfferKind::BalanceTransfer->value,
        ]);
        $request->merge(NumericInput::sanitizeFields($request->all(), [
            'fee_pct', 'fee_min', 'fee_max', 'promo_apr_pct', 'goto_apr_pct',
            'lump_sum', 'payment', 'credit_limit',
        ]));
        $request->merge(['sources' => $this->sanitizedSources($request)]);

        $isLoan = $request->input('offer_kind') === OfferKind::ConsolidationLoan->value;

        $validated = $request->validate([
            // One offer, several balances — the shape BalanceTransfer's own
            // `sources` takes, and the reason it takes it: one fee charged once
            // on the aggregate, onto one new card.
            'sources' => ['required', 'array', 'min:1', 'max:'.OfferAnalyzer::MAX_SOURCES],
            'sources.*.debt_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('debt_accounts', 'id')->where('user_id', CurrentUser::id()),
            ],
            'sources.*.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'offer_kind' => ['required', Rule::enum(OfferKind::class)],
            'name' => ['nullable', 'string', 'max:60'],
            'lump_sum' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'fee_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'fee_min' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'fee_max' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            // A promo window belongs to a transfer; a term belongs to a loan.
            // Each is required for its own kind and ignored for the other.
            'promo_months' => [$isLoan ? 'nullable' : 'required', 'integer', 'min:1', 'max:60'],
            'promo_apr_pct' => [$isLoan ? 'nullable' : 'required', 'numeric', 'min:0', 'max:100'],
            'term_months' => [$isLoan ? 'required' : 'nullable', 'integer', 'min:1', 'max:480'],
            // The go-to rate for a transfer, the loan's own rate for a loan.
            // The field no offer advertises, and it swings the answer further
            // than the fee does — required either way.
            'goto_apr_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'deferred_interest' => ['nullable', 'boolean'],
            // Optional, and a transfer's alone: a card caps balance plus fee,
            // so the analyzer moves only what fits and says what stays behind.
            'credit_limit' => [$isLoan ? 'exclude' : 'nullable', 'numeric', 'gt:0', 'max:99999999'],
            'payment' => ['nullable', 'numeric', 'min:0.01', 'max:999999'],
        ], [
            // The raw rules would name a field the reader cannot see — the
            // checkbox rows carry the ids themselves. BalanceTransfer::messages()
            // says the same thing for the same reason.
            'sources.required' => 'Tick at least one balance to move.',
            'sources.min' => 'Tick at least one balance to move.',
            'sources.*.debt_id.distinct' => 'That balance is ticked more than once.',
        ]);

        $validated += [
            'name' => null, 'lump_sum' => 0, 'fee_min' => null, 'fee_max' => null,
            'promo_months' => 1, 'promo_apr_pct' => 0, 'term_months' => null,
            'deferred_interest' => false, 'payment' => null, 'credit_limit' => null,
        ];

        return $validated;
    }

    /**
     * The per-row money field is a level down, so it needs its own pass.
     *
     * Rows arrive keyed by their markup index and are deliberately **not**
     * re-indexed: an unticked row submits nothing at all, so a gap is the
     * ordinary state, and renumbering would only invite the two sides to
     * disagree. This is DebtPlanActionController's NUMERIC_LISTS pass, applied
     * to the one list this form posts.
     *
     * @return array<mixed>
     */
    private function sanitizedSources(Request $request): array
    {
        $sources = (array) $request->input('sources', []);

        foreach ($sources as $key => $row) {
            if (is_array($row)) {
                $sources[$key] = NumericInput::sanitizeFields($row, ['amount']);
            }
        }

        return $sources;
    }

    /**
     * Bounds that depend on the balances or the fee, so they cannot be
     * expressed as rules on the fields alone. The first two are asked of the
     * whole selection: a lump sum is one pot spread across it, and the payment
     * has to cover every ticked minimum rather than the largest of them.
     *
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, DebtAccount>  $selected
     */
    private function checkAgainstTheDebts(array $validated, Collection $selected, OfferAnalyzer $analyzer): void
    {
        $errors = [];
        $balance = round((float) $selected->sum(fn (DebtAccount $d) => (float) $d->balance), 2);

        // A lump sum that clears the ticked balances outright leaves no offer to
        // compare, which is a real answer but not one this page can draw.
        if ((float) ($validated['lump_sum'] ?? 0) >= $balance) {
            $errors['lump_sum'] = $selected->count() === 1
                ? 'That would clear this debt outright — there would be no offer left to compare.'
                : 'That would clear these balances outright — there would be no offer left to compare.';
        }

        // Below the minimums is not a payment level, it is a missed payment, and
        // nothing here models the consequences of one.
        if ($validated['payment'] !== null
            && (float) $validated['payment'] < $this->committed($selected) - 0.005) {
            $errors['payment'] = $selected->count() === 1
                ? 'That is below this debt\'s minimum payment.'
                : 'That is below what these balances already require each month.';
        }

        // A limit the fee alone fills moves nothing, so there is no offer left
        // to compare: the lump sum's refusal, for the same reason.
        if (($validated['credit_limit'] ?? null) !== null
            && $analyzer->roomUnder((float) $validated['credit_limit'], $validated) <= 0) {
            $errors['credit_limit'] = 'That limit would not even cover the fee, so nothing could move.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
