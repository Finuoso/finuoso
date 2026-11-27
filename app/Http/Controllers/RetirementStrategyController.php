<?php

namespace App\Http\Controllers;

use App\Enums\RiskProfile;
use App\Http\Controllers\Concerns\BuildsRetirementContext;
use App\Http\Controllers\Concerns\ValidatesAllocations;
use App\Models\EnactmentItem;
use App\Models\RetirementStrategy;
use App\Services\RetirementAxis;
use App\Services\RetirementProjector;
use App\Services\RetirementStrategyApplier;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Strategies tab: the library of proposals, and the one button that makes
 * one of them real.
 *
 * Every write redirects back here rather than to the Overview, matching the
 * debt advisor's Debts tab. A form on a tab should return to the tab it was
 * submitted from, or the user loses their place to a page they were not
 * looking at.
 */
class RetirementStrategyController extends Controller
{
    use BuildsRetirementContext, ValidatesAllocations;

    public function index(
        RetirementProjector $projector,
        RetirementAxis $axis,
        RetirementStrategyApplier $applier,
    ): View {
        $context = $this->retirementContext($projector, $axis);

        // One preview per strategy, built up front so each card's confirm modal
        // renders without a round trip — the same reason DebtPlanController
        // builds applyPreviews in its index.
        $previews = [];

        if ($context['plan'] !== null) {
            foreach ($context['strategies'] as $strategy) {
                $previews[$strategy->id] = $applier->preview(
                    $strategy,
                    $context['plan'],
                    $context['accounts'],
                );
            }
        }

        return view('retirement.strategies', $context + [
            'previews' => $previews,
            'profiles' => RiskProfile::cases(),
            // This feature's own open follow-ups — see the same field in
            // DebtPlanController for why it is scoped rather than the whole list.
            'followUps' => EnactmentItem::forUser()
                ->open()
                ->where('source_type', EnactmentItem::SOURCE_RETIREMENT_STRATEGY)
                ->orderBy('applied_at')->orderBy('sort_order')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        RetirementStrategy::create($this->validated($request));

        return redirect()->route('retirement.strategies.index')->with('status', 'Strategy saved.');
    }

    public function update(Request $request, RetirementStrategy $strategy): RedirectResponse
    {
        $this->ownedStrategy($strategy);
        $strategy->update($this->validated($request, $strategy));

        return redirect()->route('retirement.strategies.index')->with('status', 'Strategy saved.');
    }

    public function destroy(RetirementStrategy $strategy): RedirectResponse
    {
        $this->ownedStrategy($strategy);
        $strategy->delete();

        return redirect()->route('retirement.strategies.index')->with('status', 'Strategy removed.');
    }

    /**
     * Write the strategy onto the real accounts and situation.
     *
     * A plain POST, never a spoofed PUT — the same call the insurance active-plan
     * rule records. It is not an edit of the strategy; it is an action taken with
     * it, and the two read differently in a log and in a route list.
     */
    public function apply(
        RetirementStrategy $strategy,
        RetirementProjector $projector,
        RetirementAxis $axis,
        RetirementStrategyApplier $applier,
    ): RedirectResponse {
        $this->ownedStrategy($strategy);

        $context = $this->retirementContext($projector, $axis);

        if ($context['plan'] === null) {
            return redirect()->route('retirement.strategies.index')
                ->withErrors('Set up your retirement situation before applying a strategy.');
        }

        $applier->apply($strategy, $context['plan'], $context['accounts']);

        // Named at the moment it matters most — see the same block in
        // DebtPlanController::apply().
        $todo = EnactmentItem::forUser()
            ->open()
            ->where('source_type', EnactmentItem::SOURCE_RETIREMENT_STRATEGY)
            ->where('source_id', $strategy->id)
            ->count();

        return redirect()->route('retirement.strategies.index')->with('status', trim(sprintf(
            'Applied “%s” to your accounts. %s',
            $strategy->name,
            $todo === 0 ? '' : $todo.' thing'.($todo === 1 ? '' : 's').' to go do outside Finuoso.',
        )));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?RetirementStrategy $strategy = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['monthly_contribution']));

        $custom = $request->input('risk_profile') === RiskProfile::Custom->value;

        $validator = Validator::make($request->all(), [
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('retirement_strategies', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($strategy?->id),
            ],
            'risk_profile' => ['required', Rule::enum(RiskProfile::class)],
            // A Custom strategy must say *something* about how it invests, or it
            // would inherit null and silently fall back to the accounts' own
            // rates while claiming to be a strategy. Either answer will do — a
            // mix, or a rate — which is the same `required_without` pairing
            // RetirementAccountController uses on the same two fields, and the
            // reason the return field can now be left blank here at all.
            //
            // max:30 stays where it was, on the account rule's reasoning:
            // validation is a bound rather than an opinion, and the ceiling
            // argument is made by the inline check instead.
            'expected_return_pct' => array_merge(
                $custom ? ['nullable', 'required_without:allocation'] : ['nullable'],
                ['numeric', 'min:0', 'max:30'],
            ),
            'post_retirement_return_pct' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'retirement_age' => ['nullable', 'integer', 'min:30', 'max:100'],
            'monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'note' => ['nullable', 'string', 'max:2000'],
        ] + $this->allocationRules('allocation')
          + $this->allocationRules('post_retirement_allocation'));

        $validator->after(function ($validator) use ($request) {
            $this->checkAllocationSum(
                $validator,
                $request->input('allocation'),
                'allocation',
                'The stocks, bonds and cash shares must add up to 100%.',
            );

            $this->checkAllocationSum(
                $validator,
                $request->input('post_retirement_allocation'),
                'post_retirement_allocation',
                'The after-retirement stocks, bonds and cash shares must add up to 100%.',
            );
        });

        $validated = $validator->validate();

        // A preset owns its numbers, so anything typed into the custom fields is
        // discarded rather than stored where it would never be read — the same
        // reason the insurance line-item controller drops a withdrawal rate on a
        // link that is not a drawdown. **Both mixes are custom fields**: a
        // preset's own allocation lives in RiskProfile::allocation(), and
        // letting a row carry a second one would give the σ chain a branch that
        // outranks the preset's calibrated table.
        if (! $custom) {
            $validated['expected_return_pct'] = null;
            $validated['post_retirement_return_pct'] = null;
            $validated['allocation'] = null;
            $validated['post_retirement_allocation'] = null;

            return $validated;
        }

        if (($validated['expected_return_pct'] ?? null) === '') {
            $validated['expected_return_pct'] = null;
        }

        $validated = $this->normalizedAllocation($validated, 'allocation');

        return $this->normalizedAllocation($validated, 'post_retirement_allocation');
    }
}
