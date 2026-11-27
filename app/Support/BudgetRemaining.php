<?php

namespace App\Support;

use App\Enums\CashFlow;

/**
 * The budget planner's headline figure — cash in − cash out − transfers — and
 * which of three colors it earns.
 *
 * Transfers are subtracted, not added, for the reason already written down in
 * tracking/partials/_grid.blade.php: CashFlow::unfavorableWhenOver() is true for
 * Expense alone, i.e. moving *less* than planned into savings is the bad
 * direction, so a transfer is cash leaving the budget exactly as an expense is.
 *
 * One class because three Blade sites read it — the planner's Summary row, its
 * sticky-band chip, and each card on /budget/manage. The browser holds a fourth
 * copy in budget/index.blade.php's own module, which repaints both planner
 * readouts after every autosave; that duplication is deliberate and the two must
 * move together, the same arrangement theme.js has with theme-boot.blade.php.
 * The threshold reaches it as a data attribute rather than being restated.
 *
 * Note the tint is decided on the *annual* figure, never the displayed one: the
 * Amounts unit is a way of looking at the year, and flipping it must not repaint
 * a budget from green to amber.
 */
class BudgetRemaining
{
    /** Nothing budgeted at all — an em dash, not a confident $0.00. */
    public const NONE = 'text-muted';

    public const OVER = 'text-danger';

    /**
     * -emphasis, not plain .text-warning: that token is #ffc107, which is
     * unreadable as text on a light surface. The emphasis variant is Bootstrap
     * 5.3's own and flips with the theme. Its two neighbors stay on the plain
     * tokens, matching tracking-totals.js.
     */
    public const NEAR = 'text-warning-emphasis';

    public const CLEAR = 'text-success';

    /** @param  array<int, float>  $cashFlows */
    public static function of(array $cashFlows): float
    {
        return round(
            (float) ($cashFlows[CashFlow::Income->value] ?? 0)
            - (float) ($cashFlows[CashFlow::Expense->value] ?? 0)
            - (float) ($cashFlows[CashFlow::Transfer->value] ?? 0),
            2,
        );
    }

    /**
     * Whether the year holds any budget at all. A year with none totals zero
     * everywhere, and without this the headline figure would read a confident
     * amber $0.00 on an empty planner — the "not tracked yet" em dash the
     * worksheet's Over/Under rows already use, for the same reason.
     *
     * @param  array<int, float>  $cashFlows
     */
    public static function budgeted(array $cashFlows): bool
    {
        foreach (CashFlow::cases() as $flow) {
            if (round((float) ($cashFlows[$flow->value] ?? 0), 2) !== 0.0) {
                return true;
            }
        }

        return false;
    }

    public static function tint(float $remaining, bool $budgeted): string
    {
        if (! $budgeted) {
            return self::NONE;
        }

        if ($remaining < 0) {
            return self::OVER;
        }

        return $remaining <= self::warnWithin() ? self::NEAR : self::CLEAR;
    }

    public static function warnWithin(): float
    {
        return (float) config('finuoso.budget_remaining.warn_within');
    }
}
