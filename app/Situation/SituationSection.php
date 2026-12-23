<?php

namespace App\Situation;

use App\Models\RetirementPlan;
use App\Models\Situation;
use App\Modules\GivingModule;
use App\Modules\HealthInsuranceModule;
use App\Modules\LifeInsuranceModule;
use App\Modules\ModuleRegistry;

/** The cards on /situation, in order, each saved on its own. */
enum SituationSection: string
{
    case Household = 'household';
    case Work = 'work';
    case Taxes = 'taxes';
    case Retirement = 'retirement';

    public function label(): string
    {
        return match ($this) {
            self::Household => 'You and your household',
            self::Work => 'Work and income',
            self::Taxes => 'Taxes',
            self::Retirement => 'Retirement',
        };
    }

    /**
     * The facts on this card. A projection cannot start without a birth date, so
     * the retirement card asks for it too for as long as nobody has given one.
     *
     * @return list<SituationFact>
     */
    public function facts(Situation $situation, ?RetirementPlan $plan): array
    {
        return match ($this) {
            self::Household => [SituationFact::BirthDate, SituationFact::Partner, SituationFact::Children],
            self::Work => [SituationFact::Employment, SituationFact::IncomePattern],
            self::Taxes => [SituationFact::FilingStatus, SituationFact::FederalRate, SituationFact::StateRate],
            self::Retirement => SituationFact::BirthDate->isAnswered($situation, $plan)
                ? SituationFact::retirement()
                : [SituationFact::BirthDate, ...SituationFact::retirement()],
        };
    }

    /**
     * What the answers change, one line each. A line about an optional tool is
     * left out where the operator does not offer that tool.
     *
     * @return list<string>
     */
    public function uses(): array
    {
        $uses = match ($this) {
            self::Household => [
                [null, 'Retirement counts the years you have left to save.'],
                [LifeInsuranceModule::KEY, 'Life insurance asks only about the people you have, and knows when your children are grown.'],
                [HealthInsuranceModule::KEY, 'Health insurance can fill in who a plan covers.'],
            ],
            self::Work => [
                [null, 'Suggestions about an employer match stop if you have no employer.'],
                [null, 'Your emergency fund is checked against how steady your pay is.'],
            ],
            self::Taxes => [
                [HealthInsuranceModule::KEY, 'A new health insurance comparison starts with your tax rates.'],
                [GivingModule::KEY, 'Giving shows the deduction limit that applies to you.'],
            ],
            self::Retirement => [[null, 'The retirement planner projects from these.']],
        };

        $modules = app(ModuleRegistry::class);

        return array_values(array_map(
            fn (array $use) => $use[1],
            array_filter($uses, fn (array $use) => $use[0] === null || $modules->isOffered($use[0])),
        ));
    }
}
