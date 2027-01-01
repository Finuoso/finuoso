<?php

namespace App\Services;

use App\Enums\PromoStatus;
use App\Models\DebtAccount;
use App\Support\PromoGoal;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Each card on a promotional rate, and whether it is clear by the date: the
 * Overview's card about deadlines. What happens is read off the course's own
 * projection, never worked out again; what it would take is the calculator's
 * pay-by answer for the promo's end date.
 */
class PromoOutlook
{
    public function __construct(private DebtPayoffCalculator $calculator) {}

    /**
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $course  DebtPlanProjector::project() for the same debts
     * @return list<array{
     *     debt: DebtAccount, status: PromoStatus, ends_on: Carbon, goal: PromoGoal|null, left: float,
     *     pay: float, save: float, charged: float, monthly_interest: float
     * }>
     */
    public function of(Collection $debts, array $course, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        return $debts
            ->filter(fn (DebtAccount $d) => $d->hasPromo() && ! $d->promoExpired($today->copy())
                && (float) $d->apr_pct > (float) $d->promo_apr_pct
                && (float) $d->balance > (float) ($d->balance_target ?? 0))
            ->sortBy('promo_ends_on')
            ->map(fn (DebtAccount $d) => $this->row($d, $course, $today))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $course
     * @return array<string, mixed>
     */
    private function row(DebtAccount $debt, array $course, Carbon $today): array
    {
        $months = max(1, $this->calculator->payByRequirement($debt, $today)['promo_months']);
        $target = (float) ($debt->balance_target ?? 0);

        $due = clone $debt;
        $due->pay_by_date = $debt->promo_ends_on;

        // What the required payment alone leaves for savings to cover, spread
        // over the months there are. Rounded up, so the last one is not short.
        $atDeadline = max(0.0, $this->calculator->balanceAfterMonths($debt, $today, $months) - $target);
        $save = ceil(round(max(0.0, $atDeadline - ($debt->promoGoal->held ?? 0.0)) / $months * 100, 4)) / 100;

        // A course that never converges may stop before the date comes.
        $left = $course['promo_left'][$debt->id] ?? match (true) {
            ! $course['never_pays_off'], (bool) $debt->promoGoal?->covers => 0.0,
            default => round(max(0.0, $atDeadline - ($debt->promoGoal->amount ?? 0.0)), 2),
        };

        return [
            'debt' => $debt,
            'status' => match (true) {
                $debt->promoGoal !== null => $left > 0.005 ? PromoStatus::GoalShort : PromoStatus::GoalCovers,
                default => $left > 0.005 ? PromoStatus::Misses : PromoStatus::Clears,
            },
            'ends_on' => $debt->promo_ends_on,
            'goal' => $debt->promoGoal,
            'left' => $left,
            'pay' => $this->calculator->payByRequirement($due, $today)['committed'],
            'save' => $save,
            'charged' => $course['deferred_risks'][$debt->id] ?? 0.0,
            'monthly_interest' => round($left * (float) $debt->apr_pct / 1200, 2),
        ];
    }
}
