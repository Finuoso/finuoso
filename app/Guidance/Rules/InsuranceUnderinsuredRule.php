<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Concerns\ProjectsInsuredScenarios;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\InsuranceScenario;
use App\Models\User;
use App\Modules\LifeInsuranceModule;
use App\Services\InsuranceNeedsProjector;
use Illuminate\Support\Number;

/**
 * The cover you hold is already short of what the analysis says you need.
 *
 * The headline structural gap, in the number the projector has always computed
 * and only the planner page has ever shown. Disjoint from
 * InsuranceCoverageRunsOutRule by construction — that one requires a zero gap
 * today, this one a positive gap — so a scenario draws at most one of the two,
 * and neither speaks for a scenario with no insured (InsuranceNoInsuredRule's).
 *
 * It quotes the peak shortfall alongside today's, because the two are usually
 * different numbers and the larger is the one to buy against: a need that grows
 * with inflation against level cover is short by more every year.
 *
 * Sitting on the no-coverage baseline is a legitimate answer ("I hold nothing")
 * and this rule will fire for it, correctly — a real need with nothing against
 * it is the plainest case of being underinsured there is. What it must not do is
 * *assume* a plan: the copy names the shortfall rather than a policy, so it
 * reads the same whether the user holds one plan, several, or none.
 */
class InsuranceUnderinsuredRule extends GuidanceRule
{
    use ProjectsInsuredScenarios;

    public function __construct(private InsuranceNeedsProjector $projector) {}

    public function key(): string
    {
        return 'insurance-underinsured';
    }

    public function module(): ?string
    {
        return LifeInsuranceModule::KEY;
    }

    public function label(): string
    {
        return 'Life insurance short of your need';
    }

    public function helpKey(): ?string
    {
        return 'insurance-needs-analysis';
    }

    public function description(): string
    {
        return 'Whether the life cover in force today meets what your needs analysis asks for.';
    }

    public function priority(): int
    {
        return 35;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        if (InsuranceScenario::forUser()->doesntExist()) {
            return 'once you set up a needs analysis';
        }

        return InsuranceScenario::forUser()->whereNotNull('insured_id')->doesntExist()
            ? 'once a scenario says whose death it models'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $candidates = [];

        foreach ($this->projectInsuredScenarios($this->projector) as $projected) {
            if ($projected['summary']['status'] === 'underinsured') {
                $candidates[] = $projected;
            }
        }

        if ($candidates === []) {
            return null;
        }

        // The largest gap leads. Unlike the cliff rule there is no deadline to
        // rank on — every one of these is short right now — so size is what is
        // left to sort by.
        usort($candidates, fn ($a, $b) => $b['summary']['current_gap'] <=> $a['summary']['current_gap']);

        $scenario = $candidates[0]['scenario'];
        $summary = $candidates[0]['summary'];
        $others = count($candidates) - 1;

        $gap = (float) $summary['current_gap'];
        $peak = (float) $summary['peak_gap'];

        return new Nudge(
            key: $this->key(),
            title: 'Your life insurance is '.Number::currency($gap).' short',
            body: $scenario->name.' asks for '.Number::currency((float) $summary['current_need'])
                .' of cover this year and '.Number::currency((float) $summary['current_coverage'])
                .' is in force, leaving '.Number::currency($gap).'. '
                // Only the growing case names a second figure. When today's gap
                // is already the widest — level cover against a flat need, and
                // the whole no-coverage baseline — quoting the same number
                // twice with a year attached reads as a stutter.
                .($peak > $gap
                    ? 'The shortfall grows to '.Number::currency($peak).' by '.$summary['peak_gap_year']
                        .', which is the figure worth buying against.'
                    : 'That is the widest it gets, so it is the figure to buy against.')
                .($others > 0 ? ' '.$others.' other '.($others === 1 ? 'scenario is' : 'scenarios are')
                    .' short too.' : ''),
            ctaLabel: 'Review your cover',
            ctaUrl: route('life-insurance.index', $scenario),
            severity: Severity::Warning,
            context: [
                'scenario_id' => $scenario->id,
                'scenario' => $scenario->name,
                'current_gap' => $summary['current_gap'],
                'peak_gap' => $summary['peak_gap'],
                'peak_gap_year' => $summary['peak_gap_year'],
                'scenarios_affected' => count($candidates),
            ],
        );
    }
}
