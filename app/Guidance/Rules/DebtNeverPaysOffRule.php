<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;
use App\Support\PromoGoals;
use Illuminate\Support\Number;

/**
 * The current course does not converge: payments do not cover interest, so the
 * balance grows forever rather than shrinking.
 *
 * `DebtPlanProjector::project(null, ...)` is the same current-course baseline
 * the Overview tab and DebtPlanProjector::compare() already build, so this
 * needs no simulation of its own — it reads a fact `DebtPayoffCalculator`
 * already computes and states it plainly, rather than leaving it visible only
 * to someone who opens the advisor and reads the numbers closely.
 */
class DebtNeverPaysOffRule extends GuidanceRule
{
    public function __construct(private DebtPlanProjector $projector) {}

    public function key(): string
    {
        return 'debt-never-pays-off';
    }

    public function label(): string
    {
        return 'Your debts never pay off at this rate';
    }

    public function helpKey(): ?string
    {
        return 'debt-advisor';
    }

    public function description(): string
    {
        return 'Whether your current payments cover interest, so the balance actually shrinks.';
    }

    public function priority(): int
    {
        return 15;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        return DebtAccount::forUser()->open()->doesntExist()
            ? 'once you have debts to plan around'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $debts = PromoGoals::onto(DebtAccount::forUser()->open()->get());

        if ($debts->isEmpty()) {
            return null;
        }

        $settings = DebtPlanSetting::forUser()->first()
            ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]);

        $result = $this->projector->project(null, $debts, $settings);

        if (! $result['never_pays_off']) {
            return null;
        }

        $increase = round((float) $result['monthly_increase_needed'], 2);

        return new Nudge(
            key: $this->key(),
            title: 'Your current course never pays off your debts',
            body: 'At today\'s payments, interest is growing your balance faster than you are paying '
                .'it down — the balance never reaches zero. '.Number::currency($increase).' more a month '
                .'would be enough to turn that around.',
            ctaLabel: 'Review your payment',
            ctaUrl: route('debt-advisor'),
            severity: Severity::Warning,
            context: [
                'monthly_increase_needed' => $increase,
                'debt_total' => round((float) $debts->sum('balance'), 2),
            ],
        );
    }
}
