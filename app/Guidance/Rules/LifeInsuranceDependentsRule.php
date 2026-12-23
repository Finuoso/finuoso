<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\InsurancePolicy;
use App\Models\InsuranceScenario;
use App\Models\Situation;
use App\Models\User;
use App\Modules\LifeInsuranceModule;
use App\Support\CurrentUser;

/**
 * Children under 18, and nothing in the life insurance planner.
 *
 * An adoption rule (docs/guidance-framework.md) whose evidence is something the
 * reader said, on /situation or where a tool asked. A partner alone is not
 * enough: plenty of couples each earn their own living, and the rule may only
 * speak where somebody plainly depends on them.
 *
 * Disjoint from the insurance family by absence: those three speak about a
 * scenario, this only while there is none, nor any policy. It may point at the
 * tool while it is off, so it declares suggestsModule() and never module().
 */
class LifeInsuranceDependentsRule extends GuidanceRule
{
    public function key(): string
    {
        return 'life-insurance-dependents';
    }

    public function label(): string
    {
        return 'Life insurance while children depend on you';
    }

    public function description(): string
    {
        return 'Children under 18 in your situation, with no life insurance need worked out.';
    }

    public function helpKey(): ?string
    {
        return 'life-insurance';
    }

    public function suggestsModule(): ?string
    {
        return LifeInsuranceModule::KEY;
    }

    public function priority(): int
    {
        return 45;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return Situation::current()->childrenUnder(18) === []
            ? 'once your situation says you have a child under 18'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (InsuranceScenario::forUser()->exists() || InsurancePolicy::forUser()->exists()) {
            return null;
        }

        $children = Situation::current()->childrenUnder(18);

        if ($children === []) {
            return null;
        }

        $youngest = max($children);
        $on = CurrentUser::moduleEnabled(LifeInsuranceModule::KEY);

        return new Nudge(
            key: $this->key(),
            title: 'Would life insurance cover your children?',
            body: (count($children) === 1 ? 'Your child depends' : 'Your '.count($children).' children depend')
                .' on what you earn, and the youngest turns 18 in '.($youngest + 18).'. The life insurance planner '
                .'works out what they would need in each year until then, and how much of it you already have.'
                .($on ? '' : ' It is an optional tool, and you can turn it on in Settings.'),
            ctaLabel: $on ? 'Work out what they would need' : 'See the tool',
            ctaUrl: $on ? route('life-insurance.index') : route('settings.tools'),
            context: ['children' => count($children), 'youngest' => $youngest],
        );
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if you add a younger child to your situation.';
    }

    /** Back for a new child, the one change that makes a "no" worth asking again. */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        return isset($answered['youngest']) && $nudge->context['youngest'] > $answered['youngest'];
    }
}
