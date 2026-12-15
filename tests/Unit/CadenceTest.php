<?php

namespace Tests\Unit;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Rules\BackfillHistoryRule;
use App\Guidance\Rules\DebtBudgetSurplusRule;
use App\Guidance\Rules\DebtChargesUnmodelledRule;
use App\Guidance\Rules\DebtNeverPaysOffRule;
use App\Guidance\Rules\DebtPaymentUnderbudgetedRule;
use App\Guidance\Rules\DeferredInterestDeadlineRule;
use App\Guidance\Rules\HighAprVersusSavingsRule;
use App\Guidance\Rules\OverBudgetRule;
use App\Guidance\Rules\PromoRateEndingRule;
use App\Guidance\Rules\RevisitSavingsGoalRule;
use App\Guidance\Rules\TrackLastMonthRule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Cadence::defaultSnoozeDays() is what GuidanceRule::snoozeDays() falls back
 * to, so every Monthly rule without its own override inherits 7 days instead
 * of the flat 30 — the fix for "Later" outlasting "Dismiss" near a month
 * boundary. See the comment on defaultSnoozeDays() itself.
 */
class CadenceTest extends TestCase
{
    public function test_default_snooze_days_per_cadence(): void
    {
        $this->assertSame(7, Cadence::Monthly->defaultSnoozeDays());
        $this->assertSame(30, Cadence::Once->defaultSnoozeDays());
        $this->assertSame(30, Cadence::Annually->defaultSnoozeDays());
        $this->assertSame(30, Cadence::Always->defaultSnoozeDays());
    }

    /** @return list<class-string<GuidanceRule>> */
    public static function monthlyRulesWithoutOverrideProvider(): array
    {
        return [
            [DebtNeverPaysOffRule::class],
            [DebtChargesUnmodelledRule::class],
            [PromoRateEndingRule::class],
            [DebtBudgetSurplusRule::class],
            [DebtPaymentUnderbudgetedRule::class],
            [OverBudgetRule::class],
            [TrackLastMonthRule::class],
        ];
    }

    #[DataProvider('monthlyRulesWithoutOverrideProvider')]
    public function test_monthly_rules_inherit_seven_day_snooze(string $ruleClass): void
    {
        $rule = app($ruleClass);

        $this->assertSame(Cadence::Monthly, $rule->cadence());
        $this->assertSame(7, $rule->snoozeDays());
    }

    public function test_explicit_overrides_are_unaffected(): void
    {
        $this->assertSame(14, app(DeferredInterestDeadlineRule::class)->snoozeDays());
        $this->assertSame(90, app(BackfillHistoryRule::class)->snoozeDays());
        $this->assertSame(90, app(HighAprVersusSavingsRule::class)->snoozeDays());
        $this->assertSame(90, app(RevisitSavingsGoalRule::class)->snoozeDays());
    }
}
