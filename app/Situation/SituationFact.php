<?php

namespace App\Situation;

use App\Models\RetirementPlan;
use App\Models\Situation;

/**
 * Every fact the profile holds, and which row it lives on. The value is the
 * form field's name, and for all but Partner and Children the column's too.
 *
 * A page asks for the facts it needs by naming them (the situation-ask
 * component), so a new fact is a case here, a column, a field in
 * situation/_fields.blade.php and a rule in SituationController.
 * See docs/situation-rules.md.
 */
enum SituationFact: string
{
    case BirthDate = 'birth_date';
    case Partner = 'has_partner';
    case Children = 'has_children';
    case Employment = 'employment';
    case IncomePattern = 'income_pattern';
    case FilingStatus = 'filing_status';
    case FederalRate = 'federal_rate_pct';
    case StateRate = 'state_rate_pct';

    // Read by the retirement projection alone, so they live on retirement_plans.
    case RetirementAge = 'target_retirement_age';
    case LifeExpectancy = 'life_expectancy';
    case TargetAmount = 'target_amount';
    case Inflation = 'spend_growth_pct';
    case RetirementTax = 'retirement_tax_rate_pct';
    case DrawdownMix = 'post_retirement_allocation';

    public function onPlan(): bool
    {
        return in_array($this, self::retirement(), true);
    }

    /** @return list<self> */
    public static function retirement(): array
    {
        return [
            self::RetirementAge, self::LifeExpectancy, self::TargetAmount,
            self::Inflation, self::RetirementTax, self::DrawdownMix,
        ];
    }

    /** Whether the reader has said this. The retirement facts are all said once there is a plan. */
    public function isAnswered(Situation $situation, ?RetirementPlan $plan): bool
    {
        return match ($this) {
            self::BirthDate => $situation->birthDate($plan) !== null,
            self::Partner => $situation->hasPartner() !== null,
            self::Children => $situation->child_birth_years !== null,
            default => $this->onPlan() ? $plan !== null : $situation->{$this->value} !== null,
        };
    }

    public function isDeclined(Situation $situation): bool
    {
        return in_array($this->value, $situation->declined ?? [], true);
    }
}
