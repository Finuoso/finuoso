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
 * Cover that meets the need today and stops meeting it later.
 *
 * The cliff the planner could not see. `summary['status']` was computed from the
 * current year alone, so a twenty-year term against a mortgage running thirty
 * reported as `covered` on every surface the app has — and the one place the
 * fact was visible, the coverage table's "through 2031" column, is a
 * `d-none d-sm-table-cell` four cards down the Overview. See the coverage-cliff
 * rule in docs/insurance-rules.md.
 *
 * It fires *before* the gap opens, which is the whole point and is what makes it
 * more valuable than InsuranceUnderinsuredRule rather than a softer version of
 * it. The two are disjoint by construction: `coverage_runs_out` requires the gap
 * to be zero today, `underinsured` requires it to be positive, so a scenario
 * never draws both.
 *
 * The ten-year horizon is not the ~5 years docs/guidance-catalog.md 6.2
 * proposed. A term policy is replaced years ahead of its expiry — premiums rise
 * with age and insurability can change in between — so five years out is already
 * late to be told. Ten is early enough that the answer is still a choice.
 */
class InsuranceCoverageRunsOutRule extends GuidanceRule
{
    use ProjectsInsuredScenarios;

    /**
     * How far ahead a cliff is still news. Beyond this it is a fact about a
     * distant projection rather than something to act on, and an annual nudge
     * about 2056 teaches a reader to skip the whole family.
     */
    private const HORIZON_YEARS = 10;

    public function __construct(private InsuranceNeedsProjector $projector) {}

    public function key(): string
    {
        return 'insurance-coverage-runs-out';
    }

    public function module(): ?string
    {
        return LifeInsuranceModule::KEY;
    }

    public function label(): string
    {
        return 'Your cover stops keeping up';
    }

    public function helpKey(): ?string
    {
        return 'insurance-needs-analysis';
    }

    public function description(): string
    {
        return 'Whether the cover you hold meets your need for the years ahead, not just this one.';
    }

    public function priority(): int
    {
        return 30;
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

        // The pre-gate that keeps the projector out of it. A scenario with no
        // insured counts no coverage at all, so its "cliff" is year one and is
        // InsuranceNoInsuredRule's to report.
        return InsuranceScenario::forUser()->whereNotNull('insured_id')->doesntExist()
            ? 'once a scenario says whose death it models'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $candidates = [];

        foreach ($this->projectInsuredScenarios($this->projector) as $projected) {
            $summary = $projected['summary'];

            if ($summary['status'] !== 'coverage_runs_out') {
                continue;
            }

            if ($summary['first_gap_year'] - $summary['current_year'] > self::HORIZON_YEARS) {
                continue;
            }

            $candidates[] = $projected;
        }

        if ($candidates === []) {
            return null;
        }

        // The soonest cliff leads: it is the one there is least time to answer.
        usort($candidates, fn ($a, $b) => $a['summary']['first_gap_year'] <=> $b['summary']['first_gap_year']);

        $scenario = $candidates[0]['scenario'];
        $summary = $candidates[0]['summary'];
        $others = count($candidates) - 1;

        $window = $summary['last_gap_year'] < $summary['end_year']
            ? ' through '.$summary['last_gap_year']
            : '';

        return new Nudge(
            key: $this->key(),
            title: 'Your cover falls short from '.$summary['first_gap_year'],
            body: 'You are covered today, but on '.$scenario->name.' the cover you hold stops '
                .'meeting your need in '.$summary['first_gap_year'].$window.' — short by as much as '
                .Number::currency((float) $summary['peak_gap'])
                // Only worth naming when it is not the year just named: level
                // cover against a flat need is widest immediately, and
                // "short in 2031 ... in 2031" reads as a stutter.
                .($summary['peak_gap_year'] === $summary['first_gap_year'] ? '' : ' in '.$summary['peak_gap_year']).'. '
                .($window === ''
                    ? 'A policy that ends before the need does leaves exactly this shape of gap.'
                    : 'It closes again after that, so what is missing is a term rather than a lifetime of cover.')
                .($others > 0 ? ' '.$others.' other '.($others === 1 ? 'scenario has' : 'scenarios have')
                    .' the same problem.' : ''),
            ctaLabel: 'See the years ahead',
            ctaUrl: route('life-insurance.index', $scenario),
            severity: Severity::Warning,
            context: [
                'scenario_id' => $scenario->id,
                'scenario' => $scenario->name,
                'first_gap_year' => $summary['first_gap_year'],
                'last_gap_year' => $summary['last_gap_year'],
                'peak_gap' => $summary['peak_gap'],
                'peak_gap_year' => $summary['peak_gap_year'],
                'scenarios_affected' => count($candidates),
            ],
        );
    }
}
