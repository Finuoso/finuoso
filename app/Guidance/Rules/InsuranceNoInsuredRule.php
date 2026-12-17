<?php

namespace App\Guidance\Rules;

use App\Guidance\Arrival;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\InsuranceScenario;
use App\Models\User;
use App\Modules\LifeInsuranceModule;

/**
 * A needs analysis that does not say whose death it models.
 *
 * Per the insured rule in docs/insurance-rules.md, a scenario counts only the
 * policies written on its own insured — so with `insured_id` null, coverage is
 * **zero** and the scenario reports its entire need as a gap. It is a data
 * deficit that looks exactly like a catastrophe, and it is the reason this rule
 * exists rather than being folded into InsuranceUnderinsuredRule: without it,
 * that rule would tell every half-configured user they are a million dollars
 * short, which is the "cry wolf" failure a nudge cannot come back from.
 *
 * The three insurance rules are disjoint by construction, which is what keeps
 * this family from growing the Next Steps list by three: this one speaks only
 * for scenarios with a null insured, and the other two skip exactly those.
 *
 * Cheap enough to need no projector at all — it is one column on one table.
 * The Outlook card already carries this sentence for someone who opens the tab;
 * this is for someone who does not.
 */
class InsuranceNoInsuredRule extends GuidanceRule
{
    public function key(): string
    {
        return 'insurance-no-insured';
    }

    public function module(): ?string
    {
        return LifeInsuranceModule::KEY;
    }

    public function label(): string
    {
        return 'A life insurance scenario with no insured';
    }

    public function helpKey(): ?string
    {
        return 'life-insurance';
    }

    public function description(): string
    {
        return 'Whether each life-insurance scenario says whose death it models.';
    }

    public function priority(): int
    {
        return 20;
    }

    public function dormantReason(User $user): ?string
    {
        return InsuranceScenario::forUser()->whereHas('lineItems')->doesntExist()
            ? 'once a needs analysis has something in it'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $scenarios = InsuranceScenario::forUser()
            ->whereNull('insured_id')
            ->whereHas('lineItems')
            ->orderBy('name')
            ->get();

        $scenario = $scenarios->first();

        if ($scenario === null) {
            return null;
        }

        $others = $scenarios->count() - 1;

        return new Nudge(
            key: $this->key(),
            title: $scenario->name.' does not say who is insured',
            body: 'A scenario models one person\'s death, and only the policies written on that '
                .'person count as coverage. Until '.$scenario->name.' names someone, it counts '
                .'none of yours and reports your whole need as a gap.'
                .($others > 0 ? ' '.$others.' other '.($others === 1 ? 'scenario is' : 'scenarios are')
                    .' missing one too.' : ''),
            ctaLabel: 'Set an insured',
            ctaUrl: Arrival::url(route('insurance.scenarios.index'), $this->key(), $scenario->id, 'insured'),
            severity: Severity::Warning,
            context: [
                'scenario_id' => $scenario->id,
                'scenario' => $scenario->name,
                'without_insured' => $scenarios->count(),
            ],
        );
    }
}
