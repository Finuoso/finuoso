<?php

namespace App\Http\Controllers;

use App\DebtPlanning\ActionRegistry;
use App\Enums\RolloverScope;
use App\Http\Controllers\Concerns\BuildsDebtContext;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Models\EnactmentItem;
use App\Services\DebtPlanApplier;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;
use App\Support\GoalSeeds;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DebtPlanController extends Controller
{
    use BuildsDebtContext;

    public function index(
        DebtPlanProjector $projector,
        ActionRegistry $registry,
        DebtPlanApplier $applier,
    ): View {
        $context = $this->debtContext($projector);
        $debts = $context['debts'];

        return view('debts.plans', $context + [
            'actionTypes' => $registry->available(),
            // A *seed*, deliberately, not a link — see App\Support\GoalSeeds,
            // which the offer analyzer's lump-sum field reads too.
            'goalSeeds' => GoalSeeds::forUser(),
            // Each action described against the balances the ones before it
            // left, rather than against the stored rows — see
            // DebtPlanProjector::narrate(). Rendering the summaries from the
            // untouched list is what made stacked actions look ignored.
            'narration' => $context['plans']->mapWithKeys(fn ($plan) => [
                $plan->id => $debts->isEmpty() ? [] : $projector->narrate($plan, $debts),
            ])->all(),
            // Rendered up front so the confirm modal costs no round trip —
            // the General settings tab's AccountLinkReleaser precedent. The
            // projector runs no queries, so this is float work per plan.
            'applyPreviews' => $context['plans']->mapWithKeys(fn ($plan) => [
                $plan->id => $debts->isEmpty()
                    ? null
                    : $applier->preview($plan, $debts, $context['settings']),
            ])->all(),
            // What applying left the reader to do out in the world. Scoped to
            // this feature's own applies rather than showing every open
            // follow-up: the page is about debt plans, and the retirement ones
            // belong on /follow-ups where the whole list lives.
            'followUps' => EnactmentItem::forUser()
                ->open()
                ->where('source_type', EnactmentItem::SOURCE_DEBT_PLAN)
                ->orderBy('applied_at')->orderBy('sort_order')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $plan = new DebtPlan($this->validated($request));
        $plan->user_id = CurrentUser::id();
        $plan->save();

        return redirect()->route('debt-plans.index')->with('status', 'Plan created.');
    }

    public function update(Request $request, DebtPlan $plan): RedirectResponse
    {
        $this->ownedPlan($plan);
        $plan->update($this->validated($request, $plan));

        return redirect()->route('debt-plans.index')->with('status', 'Plan updated.');
    }

    public function destroy(DebtPlan $plan): RedirectResponse
    {
        $this->ownedPlan($plan);
        $plan->delete();

        return redirect()->route('debt-plans.index')->with('status', 'Plan removed.');
    }

    /**
     * Make a plan real: its moves are written onto the debts and its payment
     * settings become the current course.
     *
     * This is what "Make active" became. That button set one pointer and
     * changed no figure, so the Overview highlighted a row whose numbers were
     * already in the table beside it. The work is all in
     * App\Services\DebtPlanApplier; what belongs here is the ownership check
     * and the fact that a plan the projector cannot see the debts for has
     * nothing to apply.
     */
    public function apply(DebtPlan $plan, DebtPlanApplier $applier, DebtPlanProjector $projector): RedirectResponse
    {
        $this->ownedPlan($plan);

        $context = $this->debtContext($projector);

        if ($context['debts']->isEmpty()) {
            return redirect()->route('debt-plans.index')
                ->with('status', 'There are no debts for this plan to change.');
        }

        $applier->apply($plan, $context['debts'], $context['settings']);

        // The count rides on the flash because this is the moment it matters
        // most — the reader has just agreed to a set of writes, and the honest
        // next sentence is that the writes are only half of it. The card on the
        // page they land on carries the list itself.
        $todo = EnactmentItem::forUser()
            ->open()
            ->where('source_type', EnactmentItem::SOURCE_DEBT_PLAN)
            ->where('source_id', $plan->id)
            ->count();

        return redirect()->route('debt-plans.index')->with('status', trim(sprintf(
            '%s is now your current course. %s',
            $plan->name,
            $todo === 0 ? '' : $todo.' thing'.($todo === 1 ? '' : 's').' to go do outside Finuoso.',
        )));
    }

    private function validated(Request $request, ?DebtPlan $plan = null): array
    {
        $request->merge(NumericInput::sanitizeFields(
            $request->all(),
            ['monthly_pool'],
        ));

        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('debt_plans', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($plan?->id),
            ],
            'monthly_pool' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'rollover_to' => ['required', Rule::enum(RolloverScope::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        // A plan makes the choice; the rate it is made at is the reader's own.
        return Arr::except($validated, 'rollover_to')
            + RolloverScope::from($validated['rollover_to'])->columns(DebtPlanSetting::highInterestRate());
    }
}
