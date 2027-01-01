<?php

namespace App\Services;

use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use Illuminate\Support\Number;

/**
 * Keeps a typed monthly amount for debt meaning the same money when a loan is
 * taken out of it or put back in. Left alone, ticking "keep to its regular
 * payment" on a $1,450 mortgage would leave its $1,450 in the amount, and the
 * projection would send it to the cards. The regular-payment rule in
 * docs/debt-rules.md.
 */
class DebtMonthlyAmount
{
    public function __construct(private DebtPayoffCalculator $calculator) {}

    /** What to tell the reader, or null when nothing they typed has moved. */
    public function moveFor(DebtAccount $before, DebtAccount $after): ?string
    {
        if ($before->regular_payment_only === $after->regular_payment_only) {
            return null;
        }

        // Out at the payment it held in there, in at the payment it has now.
        $by = $after->regular_payment_only
            ? -$this->calculator->committedPayment($before)
            : $this->calculator->committedPayment($after);

        foreach (DebtPlan::forUser()->whereNotNull('monthly_pool')->get() as $plan) {
            $plan->update(['monthly_pool' => $this->moved($plan->pool(), $by)]);
        }

        $settings = DebtPlanSetting::forUser()->whereNotNull('monthly_pool')->first();

        if ($settings === null) {
            return null;
        }

        $settings->update(['monthly_pool' => $this->moved($settings->pool(), $by)]);

        return sprintf(
            'Your monthly amount for debt is now %s: %s\'s %s payment is %s.',
            Number::currency($settings->pool()),
            $after->name,
            Number::currency(abs($by)),
            $after->regular_payment_only ? 'paid on top of it' : 'part of it again',
        );
    }

    private function moved(float $pool, float $by): float
    {
        return round(max(0.0, $pool + $by), 2);
    }
}
